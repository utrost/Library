"""Copy bounded RAR members into a private, ordered ZIP and verify their uncompressed digests."""
import hashlib
import os
import resource
import signal
import sys
import zipfile

from comic_pages import MAX_COUNT, MAX_LIST, safe


def convert(source, target, limit):
    import rarfile

    signal.alarm(120)
    resource.setrlimit(resource.RLIMIT_FSIZE, (limit, limit))
    total = names_size = count = 0

    def check(info):
        nonlocal total, names_size, count
        count += 1
        total += info.file_size or 0
        names_size += len((info.filename or "").encode())
        if count > MAX_COUNT or names_size > MAX_LIST or total > min(limit, os.path.getsize(source) * 200):
            raise ValueError("archive limit")

    expected = {}
    seen = set()
    with rarfile.RarFile(source, errors="strict", part_only=True, info_callback=check) as rar:
        if rar.needs_password() or len(rar.volumelist()) != 1:
            raise ValueError("protected or split archive")
        with zipfile.ZipFile(target, "w") as archive:
            for info in rar.infolist():
                name = info.filename.rstrip("/") if info.is_dir() else info.filename
                if not safe(name) or name.casefold() in seen or info.is_symlink() or info.file_redir or info.flags & (rarfile.RAR_FILE_SPLIT_BEFORE | rarfile.RAR_FILE_SPLIT_AFTER):
                    raise ValueError("unsupported member")
                seen.add(name.casefold())
                if info.is_dir():
                    archive.writestr(name + "/", b"")
                    expected[name + "/"] = hashlib.sha256(b"").digest()
                    continue
                if not info.is_file():
                    raise ValueError("unsupported member")
                digest = hashlib.sha256()
                size = 0
                with rar.open(info) as inp, archive.open(name, "w") as out:
                    while chunk := inp.read(65536):
                        size += len(chunk)
                        if size > info.file_size:
                            raise ValueError("member size")
                        out.write(chunk)
                        digest.update(chunk)
                if size != info.file_size:
                    raise ValueError("member size")
                expected[name] = digest.digest()
    with zipfile.ZipFile(target) as archive:
        if not expected or archive.namelist() != list(expected):
            raise ValueError("archive member order")
        for name, digest in expected.items():
            with archive.open(name) as member:
                h = hashlib.sha256()
                while chunk := member.read(65536):
                    h.update(chunk)
                if h.digest() != digest:
                    raise ValueError("member changed")


if __name__ == "__main__":
    convert(sys.argv[1], sys.argv[2], int(sys.argv[3]))
