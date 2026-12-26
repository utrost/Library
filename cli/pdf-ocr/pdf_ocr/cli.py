"""Local Tesseract TSV extraction and invisible PDF text insertion, adapted from the Library prototype."""
import argparse
import csv
import io
import json
import os
import shutil
import stat
import subprocess
import sys
import tempfile
import time
from itertools import groupby
from pathlib import Path

import pymupdf as pdf
from dotenv import dotenv_values
from .proof import endpoint, proofread


def config_at(path, required):
    try:
        fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    except FileNotFoundError:
        if required:
            raise ValueError("Private .env file missing")
        return {}
    with os.fdopen(fd, encoding="utf-8") as handle:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
            raise ValueError("The .env must be an owner-only regular file (chmod 600)")
        return dotenv_values(stream=handle, interpolate=False)


def recognize(page, language):
    dpi = 300
    pix = page.get_pixmap(dpi=dpi, colorspace=pdf.csGRAY, alpha=False, annots=False)
    result = subprocess.run(["tesseract", "stdin", "stdout", "-l", language, "--dpi", str(dpi), "tsv"],
                            input=pix.tobytes("png"), stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                            timeout=180, check=True, env={**os.environ, "OMP_THREAD_LIMIT": "1"})
    rows = csv.DictReader(io.StringIO(result.stdout.decode()), delimiter="\t", quoting=csv.QUOTE_NONE)
    words = (r for r in rows if r["level"] == "5" and (r["text"] or "").strip())
    return [[[r["text"], *(int(r[k]) * 72 / dpi for k in ("left", "top", "width", "height"))] for r in line]
            for _, line in groupby(words, lambda r: (r["block_num"], r["par_num"], r["line_num"]))]


def insert(page, lines, corrections, font):
    if not lines:
        return
    names = {f[4] for f in page.get_fonts()}
    name = "LocalOCR"
    while name in names:
        name += "X"
    page.insert_font(fontname=name, fontbuffer=font.buffer)
    shape = page.new_shape()
    for index, line in enumerate(lines):
        tokens = corrections.get(index, [w[0] for w in line])
        for (_, x, y, w, h), token in zip(line, tokens, strict=True):
            size = max(1, h / (font.ascender - font.descender))
            width = font.text_length(token, fontsize=size)
            if width <= 0 or w <= 0:
                continue
            origin = pdf.Point(x, y + size * font.ascender)
            shape.insert_text(origin, token, fontsize=size, fontname=name, render_mode=3,
                              morph=(origin, pdf.Matrix(w / width, 1)))
    shape.commit()


def revision(info):
    return info.st_dev, info.st_ino, info.st_size, info.st_mtime_ns, info.st_ctime_ns


def check(doc):
    if not doc.is_pdf or doc.is_encrypted or doc.needs_pass or doc.get_sigflags() > 0 or doc.is_form_pdf:
        raise ValueError("Encrypted, signed and form-bearing PDFs are unsupported")
    if any(page.rotation for page in doc):
        raise ValueError("Rotated PDFs are unsupported")
    if any(page.get_text("words") for page in doc):
        raise ValueError("PDF already contains searchable text (possibly mixed pages)")
    if any(page.rect.width * page.rect.height * (300/72)**2 > 32_000_000 for page in doc):
        raise ValueError("Page exceeds the raster size limit")


def run(source, inplace, config, use_api):
    started = time.monotonic()
    before = source.lstat()
    if not stat.S_ISREG(before.st_mode) or source.suffix.lower() != ".pdf":
        raise ValueError("Supply a local regular PDF file")
    target = source if inplace else source.with_name(source.stem + ".searchable.pdf")
    if not inplace and os.path.lexists(target):
        raise ValueError("Searchable sibling already exists")
    concurrency = int(config.get("OCR_CONCURRENCY", 4))
    if use_api:
        endpoint(config)
        if not 1 <= concurrency <= 32:
            raise ValueError("OCR_CONCURRENCY must be between 1 and 32")
    fd, temporary = tempfile.mkstemp(prefix=".pdf-ocr-", suffix=".tmp", dir=source.parent)
    os.close(fd)
    try:
        with pdf.open(source) as doc:
            check(doc)
            t0 = time.monotonic()
            layout = [recognize(page, config.get("OCR_LANGUAGES", "eng")) for page in doc]
            report = {"pages": len(doc), "pages_with_words": sum(bool(lines) for lines in layout),
                      "tesseract_seconds": round(time.monotonic() - t0, 3)}
            if not any(layout):
                raise ValueError("Tesseract found no text; source retained")
            corrections = {}
            if use_api:
                corrections, usage = proofread(layout, config, concurrency)
                report.update(usage)
            font = pdf.Font(fontfile=config.get("OCR_FONT")) if config.get("OCR_FONT") else pdf.Font("cjk")
            for n, page in enumerate(doc, 1):
                insert(page, layout[n - 1], corrections.get(n, {}), font)
            doc.subset_fonts()
            doc.save(temporary, deflate=True)
        with pdf.open(source) as original, pdf.open(temporary) as result:
            if len(result) != len(layout):
                raise ValueError("Output page count changed")
            for n, page in enumerate(result):
                old = original[n]
                if (old.rect != page.rect or old.get_pixmap(dpi=96).digest != page.get_pixmap(dpi=96).digest
                        or (layout[n] and not page.get_text("words"))):
                    raise ValueError(f"Output validation failed on page {n+1}")
        if inplace:
            now = os.stat(temporary)
            if (before.st_uid, before.st_gid) != (now.st_uid, now.st_gid):
                os.chown(temporary, before.st_uid, before.st_gid)
            shutil.copystat(source, temporary)
            os.utime(temporary, ns=(before.st_atime_ns, max(time.time_ns(), (before.st_mtime_ns // 10**9 + 1) * 10**9)))
        with open(temporary, "rb") as file:
            os.fsync(file.fileno())
        if revision(source.lstat()) != revision(before):
            raise ValueError("Source changed during OCR; run again")
        if inplace:
            os.replace(temporary, target)
        else:
            os.link(temporary, target)
        report.update(output=str(target), wall_seconds=round(time.monotonic() - started, 3))
        return report
    finally:
        Path(temporary).unlink(missing_ok=True)


def main():
    parser = argparse.ArgumentParser(description="Add an invisible text layer to a local scanned PDF")
    parser.add_argument("pdf", type=Path)
    parser.add_argument("--in-place", action="store_true", help="atomically replace the source PDF")
    parser.add_argument("--proofread", action="store_true", help="send recognized text to the configured endpoint")
    parser.add_argument("--env", type=Path, help="private dotenv file (default ~/.config/pdf-ocr/.env)")
    args = parser.parse_args()
    default = Path(os.environ.get("XDG_CONFIG_HOME", Path.home() / ".config")) / "pdf-ocr/.env"
    try:
        config = config_at(args.env or default, args.env is not None or args.proofread)
        print(json.dumps(run(args.pdf, args.in_place, config, args.proofread), ensure_ascii=False))
    except subprocess.SubprocessError:
        parser.exit(1, "Tesseract failed or timed out; check the installed language packs.\n")
    except (OSError, ValueError, RuntimeError) as exc:
        parser.exit(1, f"pdf-ocr: {exc}\n")


if __name__ == "__main__":
    main()
