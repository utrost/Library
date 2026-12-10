"""Run one explicitly requested page recognition or export a separate annotated PDF."""
import json
import os
from pathlib import Path
import resource
import subprocess
import sys
import tempfile
import time

MIB = 1024 * 1024


def recognize(source, language):
    if language not in {"eng", "deu", "eng+deu"}:
        raise ValueError("language")
    start = time.monotonic()
    with tempfile.TemporaryFile() as output:
        subprocess.run(["tesseract", "stdin", "stdout", "-l", language, "--psm", "3"],
                       stdin=source, stdout=output, stderr=subprocess.DEVNULL, check=True,
                       timeout=7, env={**os.environ, "OMP_THREAD_LIMIT": "1"})
        output.seek(0)
        data = output.read(131073)
        if len(data) > 131072:
            raise ValueError("text limit")
    print(json.dumps({"text": data.decode("utf-8").strip(), "language": language,
                      "ms": round((time.monotonic() - start) * 1000),
                      "peakKiB": resource.getrusage(resource.RUSAGE_CHILDREN).ru_maxrss}))


def annotate(source, marks_path, destination):
    sys.path.insert(0, str(Path(__file__).with_name("pypdf-7.2.0-py3-none-any.whl")))
    from pypdf import PdfReader, PdfWriter
    from pypdf.annotations import Highlight, Text
    from pypdf.generic import ArrayObject, FloatObject, NameObject, TextStringObject
    reader = PdfReader(source, strict=True)
    if reader.is_encrypted or len(reader.pages) > 12000:
        raise ValueError("unsupported PDF")
    writer = PdfWriter(reader, incremental=True)
    changes = 0
    for m in json.loads(Path(marks_path).read_text()):
        page = m["section"]
        if not 0 <= page < len(reader.pages):
            raise ValueError("page changed")
        rects = m.get("rects") or []
        note = m["note"] or m["quote"]
        for rect in rects:
            x1, y1, x2, y2 = rect
            left, right = sorted((x1, x2))
            bottom, top = sorted((y1, y2))
            if left == right or top == bottom:
                continue
            quad = ArrayObject([FloatObject(v) for v in (left, top, right, top, left, bottom, right, bottom)])
            annotation = Highlight(rect=(left, bottom, right, top), quad_points=quad)
            annotation[NameObject("/Contents")] = TextStringObject(note)
            writer.add_annotation(page, annotation)
            changes += 1
        if not rects and note:
            box = reader.pages[page].cropbox
            left, top = float(box.left) + 8, float(box.top) - 8
            writer.add_annotation(page, Text(rect=(left, top-20, left+20, top), text=note))
            changes += 1
    if not changes:
        raise ValueError("no saved notes or highlights")
    writer.write(destination)
    check = PdfReader(destination, strict=True)
    if len(check.pages) != len(reader.pages):
        raise ValueError("export validation")
    print(json.dumps({"annotations": changes}))


if __name__ == "__main__":
    resource.setrlimit(resource.RLIMIT_AS, (512*MIB, 512*MIB))
    resource.setrlimit(resource.RLIMIT_CPU, (7, 8))
    resource.setrlimit(resource.RLIMIT_FSIZE, (72*MIB, 72*MIB))
    with os.fdopen(3, "rb") as source:
        if sys.argv[1] == "ocr":
            recognize(source, sys.argv[2])
        elif sys.argv[1] == "annotate":
            annotate(source, sys.argv[2], sys.argv[3])
        else:
            raise ValueError("unknown operation")
