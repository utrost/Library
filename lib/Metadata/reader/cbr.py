"""Read one member from an authorized archive descriptor. Never unpack to the shelf."""
import os
import re
import resource
import shutil
import stat
import sys
from pathlib import PurePosixPath

try:
    import rarfile
except ImportError:
    sys.exit(4)


class ArchiveLimit(Exception):
    pass


def read_member(source, purpose, max_source, max_entries, max_names, max_output, ratio, max_expanded):
    size = os.fstat(source.fileno()).st_size
    if size > max_source:
        raise ArchiveLimit
    count = names_size = expanded = 0
    expansion_limit = min(max_expanded, max(1, size) * ratio)

    def check_header(info):
        nonlocal count, names_size, expanded
        count += 1
        names_size += len((info.filename or "").encode("utf-8", "replace"))
        expanded += info.file_size or 0
        if count > max_entries or names_size > max_names:
            raise ArchiveLimit
        if purpose == "metadata" and expanded > expansion_limit:
            raise ArchiveLimit

    with rarfile.RarFile(source, errors="strict", part_only=True, info_callback=check_header) as archive:
        if archive.needs_password():
            raise ValueError("encrypted archive")
        choices = []
        for info in archive.infolist():
            if not info.is_file() or info.is_symlink() or info.file_redir:
                continue
            path = PurePosixPath(info.filename)
            if path.is_absolute() or ".." in path.parts or any(ord(c) < 32 for c in info.filename):
                continue
            if purpose == "metadata" and path.name.casefold() == "comicinfo.xml":
                choices.append((len(path.parts), info.filename, info))
            elif purpose == "cover" and path.suffix.casefold() in {".jpg", ".jpeg", ".png", ".webp"}:
                key = tuple((1, int(part)) if part.isdecimal() and len(part) < 20 else (0, part)
                            for part in re.split(r"([0-9]+)", info.filename.casefold()))
                choices.append((key, info.filename, info))
        if not choices:
            return b""
        info = min(choices, key=lambda row: row[:2])[2]
        # A solid member can require decoding earlier data in its block.
        if (archive.is_solid() or info.flags & rarfile.RAR_FILE_SOLID) and expanded > expansion_limit:
            raise ArchiveLimit
        if info.file_size > min(max_output, max(1, info.compress_size) * ratio):
            raise ArchiveLimit
        if info.flags & (rarfile.RAR_FILE_SPLIT_BEFORE | rarfile.RAR_FILE_SPLIT_AFTER):
            raise ValueError("split archive")
        with archive.open(info) as member:
            data = member.read(max_output + 1)
        if len(data) != info.file_size or len(data) > max_output:
            raise ArchiveLimit
        return data


if __name__ == "__main__":
    resource.setrlimit(resource.RLIMIT_AS, (256 << 20, 256 << 20))
    resource.setrlimit(resource.RLIMIT_FSIZE, (256 << 20, 256 << 20))
    resource.setrlimit(resource.RLIMIT_CPU, (7, 7))
    if not shutil.which("unrar"):
        sys.exit(4)
    try:
        with os.fdopen(3, "rb") as source:
            if not stat.S_ISREG(os.fstat(3).st_mode):
                raise ValueError("nonregular input")
            data = read_member(source, sys.argv[1], *map(int, sys.argv[2:]))
        sys.stdout.buffer.write(data)
    except (ArchiveLimit, MemoryError):
        sys.exit(3)
    except (rarfile.Error, OSError, ValueError, EOFError):
        sys.exit(2)
