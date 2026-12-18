"""Replace only a ComicInfo member; copy existing compressed file records verbatim.

RAR5 layout: https://www.rarlab.com/technote.htm . No RAR encoder is required.
The input and output are private staging files supplied by the file-sync worker.
"""
import hashlib
import os
import resource
import shutil
import signal
import struct
import sys
from pathlib import Path
from zlib import crc32

from comic_pages import MAX_COUNT, MAX_LIST, safe

XML_LIMIT = 2 << 20


def vint(value):
    out = bytearray()
    while value >= 128:
        out.append(128 | (value & 127))
        value >>= 7
    out.append(value)
    return bytes(out)


def block5(header):
    data = vint(len(header)) + header
    return struct.pack("<I", crc32(data)) + data


def xml_record(name, data, version5):
    raw = name.encode("utf-8" if version5 else "ascii")
    size = len(data)
    if version5:
        header = (b"\x02\x02" + vint(size) + b"\x04" + vint(size) + vint(0o100644)
                  + struct.pack("<I", crc32(data)) + b"\x00\x01" + vint(len(raw)) + raw)
        return block5(header) + data
    raw = raw.replace(b"/", b"\\")
    header = struct.pack("<BHHIIBIIBBHI", 0x74, 0x8000, 32 + len(raw), size, size, 3,
                         crc32(data), 0x00210000, 20, 0x30, len(raw), 0o100644) + raw
    return struct.pack("<H", crc32(header) & 0xffff) + header + data


def rar_layout(path, limit):
    import rarfile as r

    blocks = []
    source_size = path.stat().st_size
    if not 0 < source_size <= limit:
        raise ValueError("archive limit")
    total = names = 0

    def remember(info):
        nonlocal total, names
        total += info.file_size or 0
        names += len((info.filename or "").encode())
        if len(blocks) >= MAX_COUNT or names > MAX_LIST or total > min(limit, source_size * 200):
            raise ValueError("archive limit")
        blocks.append(info)

    with path.open("rb") as stream:
        signature = stream.read(8)
    version5 = signature == r.RAR5_ID
    signature = r.RAR5_ID if version5 else r.RAR_ID
    with r.RarFile(path, errors="strict", part_only=True, info_callback=remember) as archive:
        if archive.needs_password() or archive.is_solid() or len(archive.volumelist()) != 1:
            raise ValueError("protected, solid or split archive")
        if len(blocks) < 3 or blocks[0].type != r.RAR_BLOCK_MAIN or blocks[-1].type != r.RAR_BLOCK_ENDARC:
            raise ValueError("incomplete archive")
        main, end = blocks[0], blocks[-1]
        if version5:
            if main.main_flags or end.endarc_flags:
                raise ValueError("unsupported archive flags")
            # A locator can point at an obsolete quick-open cache. Rebuild the main header
            # only for this known extra type; refuse archives with other archive metadata.
            if main.block_extra_size:
                with path.open("rb") as source:
                    source.seek(main.data_offset - main.block_extra_size)
                    extra = source.read(main.block_extra_size)
                length, pos = r.load_vint(extra, 0)
                kind, start = r.load_vint(extra, pos)
                if kind != 1 or length != len(extra) - pos or start >= len(extra):
                    raise ValueError("unsupported main record")
        elif main.flags & ~r.RAR_MAIN_NEWNUMBERING or end.flags & ~r.RAR_SKIP_IF_UNKNOWN:
            raise ValueError("unsupported archive flags")
        seen = set()
        member = None
        offset = len(signature)
        for block in blocks:
            if block.header_offset != offset:
                raise ValueError("unexpected archive data")
            offset = block.data_offset + (block.add_size or 0)
            if block is main or block is end:
                continue
            if version5 and isinstance(block, r.Rar5ServiceInfo) and block.filename == "QO":
                continue
            if block.type != r.RAR_BLOCK_FILE or block.is_symlink() or block.file_redir or block.flags & (
                    r.RAR_FILE_PASSWORD | r.RAR_FILE_SPLIT_BEFORE | r.RAR_FILE_SPLIT_AFTER | r.RAR_FILE_SOLID):
                raise ValueError("unsupported file record")
            name = block.filename.rstrip("/") if block.is_dir() else block.filename
            if not safe(name) or name.casefold() in seen:
                raise ValueError("ambiguous member")
            seen.add(name.casefold())
            if name.rsplit("/", 1)[-1].casefold() == "comicinfo.xml":
                if member or not block.is_file() or block.file_size > XML_LIMIT or not (version5 or name.isascii()):
                    raise ValueError("ambiguous ComicInfo")
                member = block
        if offset != source_size or not seen:
            raise ValueError("unexpected trailing data")
    return blocks, member, version5


def copy_record(source, output, start, end):
    source.seek(start)
    remaining = end - start
    while remaining:
        data = source.read(min(remaining, 1 << 20))
        if not data:
            raise ValueError("incomplete record")
        output.write(data)
        remaining -= len(data)


def update(path, target, xml, layout):
    import rarfile as r

    blocks, member, version5 = layout
    name = member.filename if member else "ComicInfo.xml"
    record = xml_record(name, xml, version5)
    with path.open("rb") as source, target.open("wb") as output:
        copy_record(source, output, 0, blocks[0].header_offset)
        for block in blocks:
            if version5 and block is blocks[0]:
                output.write(block5(b"\x01\x00\x00"))
            elif version5 and isinstance(block, r.Rar5ServiceInfo):
                continue  # optional QO cache, invalidated by the modified member
            elif block is member:
                output.write(record)
            else:
                if block is blocks[-1] and member is None:
                    output.write(record)
                copy_record(source, output, block.header_offset, block.data_offset + (block.add_size or 0))

    with r.RarFile(path, errors="strict") as before, r.RarFile(target, errors="strict") as after:
        expected = before.namelist() + ([] if member else [name])
        if after.namelist() != expected or after.read(name) != xml:
            raise ValueError("metadata or member order changed")
        for info in before.infolist():
            if info.is_dir() or info.filename == name:
                continue
            with before.open(info) as a, after.open(info.filename) as b:
                if hashlib.file_digest(a, "sha256").digest() != hashlib.file_digest(b, "sha256").digest():
                    raise ValueError("member changed")


def main():
    try:
        import rarfile as r
        if sys.version_info < (3, 11) or not hasattr(r.RarFile, "is_solid") or not shutil.which("unrar"):
            return 3
    except ImportError:
        return 3
    action, source, xml_file, target, maximum = sys.argv[1:]
    path, xml_path, limit = Path(source), Path(xml_file), int(maximum)
    signal.alarm(120)
    resource.setrlimit(resource.RLIMIT_FSIZE, (limit, limit))
    resource.setrlimit(resource.RLIMIT_AS, (512 << 20, 512 << 20))
    layout = rar_layout(path, limit)
    if action == "inspect":
        with r.RarFile(path, errors="strict") as archive:
            xml_path.write_bytes(archive.read(layout[1]) if layout[1] else b"<ComicInfo/>")
    elif action == "write":
        if not 0 < xml_path.stat().st_size <= XML_LIMIT:
            raise ValueError("metadata limit")
        update(path, Path(target), xml_path.read_bytes(), layout)
    else:
        raise ValueError("unknown operation")
    return 0


if __name__ == "__main__":
    sys.exit(main())
