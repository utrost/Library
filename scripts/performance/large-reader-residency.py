"""Count resident pages of a synthetic fixture on Linux, optionally evicting only that file."""
import argparse
import ctypes
import mmap
import os
import re
from pathlib import Path


def resident_bytes(source, size):
    page_count = (size + mmap.PAGESIZE - 1) // mmap.PAGESIZE
    pages = (ctypes.c_ubyte * page_count)()
    # A private mapping supplies an address without faulting in or modifying the source.
    with mmap.mmap(source.fileno(), 0, access=mmap.ACCESS_COPY) as mapping:
        buffer = ctypes.c_char.from_buffer(mapping)
        address = ctypes.c_void_p(ctypes.addressof(buffer))
        del buffer
        libc = ctypes.CDLL(None, use_errno=True)
        if libc.mincore(address, ctypes.c_size_t(size), pages) != 0:
            raise OSError(ctypes.get_errno(), "mincore")
    return sum(value & 1 for value in pages) * mmap.PAGESIZE


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("fixture", type=Path)
    parser.add_argument("--evict", action="store_true", help="Discard clean cached pages before counting")
    args = parser.parse_args()
    fixture = re.fullmatch(r"(Atlas|Text)-(200|512|1024|2048)\.(epub|pdf)", args.fixture.name)
    if not fixture or (fixture[1] == "Atlas") != (fixture[3] == "epub"):
        parser.error("Use an Atlas EPUB or Text PDF from large-reader-fixtures.py")
    with args.fixture.open("rb") as source:
        size = os.fstat(source.fileno()).st_size
        if size != int(fixture[2]) * 1024**2:
            parser.error("Fixture size does not match the requested benchmark")
        if args.evict:
            os.posix_fadvise(source.fileno(), 0, 0, os.POSIX_FADV_DONTNEED)
        count = resident_bytes(source, size)
    print(count)
    if args.evict and count:
        raise SystemExit("Some pages remained resident. Exclude this sample from disk-cold results.")
