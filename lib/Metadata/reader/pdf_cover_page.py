"""Write a bounded, single-page rendering input from an authorized local PDF descriptor."""
import os
from pathlib import Path
import resource
import signal
import stat
import sys

MAX_SOURCE = 2 << 30
MAX_READ = 48 << 20
MAX_PAGE = 16 << 20


class LimitedReader:
    def __init__(self, stream):
        self.stream = stream
        self.remaining = MAX_READ

    def seek(self, offset, whence=0):
        return self.stream.seek(offset, whence)

    def tell(self):
        return self.stream.tell()

    def _read(self, method, size):
        if self.remaining <= 0 or size > self.remaining:
            raise ValueError("page read budget")
        data = method(self.remaining if size < 0 else size)
        self.remaining -= len(data)
        return data

    def read(self, size=-1):
        return self._read(self.stream.read, size)

    def readline(self, size=-1):
        return self._read(self.stream.readline, size)


def main():
    resource.setrlimit(resource.RLIMIT_AS, (256 << 20, 256 << 20))
    resource.setrlimit(resource.RLIMIT_CPU, (6, 7))
    resource.setrlimit(resource.RLIMIT_FSIZE, (MAX_PAGE, MAX_PAGE))
    signal.alarm(12)
    sys.path.insert(0, str(Path(__file__).with_name("pypdf-7.2.0-py3-none-any.whl")))
    from pypdf import PdfReader, PdfWriter

    with os.fdopen(3, "rb") as source:
        info = os.fstat(source.fileno())
        if not stat.S_ISREG(info.st_mode) or not 0 < info.st_size <= MAX_SOURCE:
            return 1
        reader = PdfReader(LimitedReader(source), strict=False)
        if reader.is_encrypted:
            return 1
        writer = PdfWriter()
        writer.add_page(reader.pages[0], excluded_keys=("/Annots", "/B", "/AA", "/Metadata", "/PieceInfo", "/PresSteps"))
        writer.write(sys.stdout.buffer)
        sys.stdout.buffer.flush()
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except Exception:
        sys.exit(1)
