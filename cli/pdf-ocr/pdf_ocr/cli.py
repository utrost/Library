"""Local PDF recognition and validated invisible text insertion."""
import argparse
from contextlib import ExitStack
import csv
import io
import hashlib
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
from . import paddle_backend
from .catalogue import Catalogue
from .contents import extract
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
        for word, token in zip(line, tokens, strict=True):
            _, x, y, w, h = word[:5]
            if len(word) == 6:
                a, b, d = word[5]
                em = font.ascender - font.descender
                height = abs(d - a)
                size = height / em
                width = font.text_length(token, fontsize=size)
                if min(size, width) < 0.01:
                    continue
                baseline = a + (d - a) * (font.ascender / em)
                across, down = (b - a) / width, (d - a) / height
                transform = pdf.Matrix(across.x, -across.y, -down.x, down.y, 0, 0)
                shape.insert_text(baseline, token, fontsize=size, fontname=name, render_mode=3,
                                  morph=(baseline, transform))
                continue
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


class UnsupportedPdf(ValueError):
    pass


def check(doc, engine="tesseract"):
    if not doc.is_pdf or doc.is_encrypted or doc.needs_pass or doc.get_sigflags() > 0 or doc.is_form_pdf:
        raise UnsupportedPdf("Encrypted, signed and form-bearing PDFs are unsupported")
    if (doc.metadata.get("encryption") or not doc.permissions & pdf.PDF_PERM_MODIFY
            or doc.is_repaired or any(doc.xref_get_key(doc.pdf_catalog(), k)[0] != "null" for k in ("DSS", "Perms"))):
        raise UnsupportedPdf("Repaired, signed or modification-restricted PDF")
    if engine == "paddle":
        return
    if any(page.rotation for page in doc):
        raise UnsupportedPdf("Rotated PDFs are unsupported")
    if any(page.rect.width * page.rect.height * (300/72)**2 > 32_000_000 for page in doc):
        raise UnsupportedPdf("Page exceeds the raster size limit")


def needs_body_ocr(page, words):
    if not words:
        return bool(page.get_contents())
    middle = pdf.Rect(page.rect)
    margin = middle.height * 0.15
    middle.y0 += margin
    middle.y1 -= margin
    centers = [(pdf.Point((w[0]+w[2])/2, (w[1]+w[3])/2) * page.rotation_matrix, w[4]) for w in words]
    if any(middle.y0 <= point.y <= middle.y1
           and not text.isdecimal() for point, text in centers):
        return False
    return any(((pdf.Rect(im["bbox"]) * page.rotation_matrix) & middle).get_area() >= middle.get_area() * .15
               for im in page.get_image_info())


def new_words(lines, existing):
    if not existing:
        return lines
    areas = [pdf.Rect(w[:4]) + (-2, -2, 2, 2) for w in existing]
    kept = []
    for line in lines:
        fresh = []
        for word in line:
            _, x, y, width, height = word[:5]
            center = pdf.Point(x + width / 2, y + height / 2)
            if not any(rect.contains(center) for rect in areas):
                fresh.append(word)
        if fresh:
            kept.append(fresh)
    return kept


def verified_digest(path, before):
    digest = hashlib.sha256()
    with path.open("rb") as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b""):
            digest.update(chunk)
    if revision(path.stat()) != revision(before):
        raise ValueError("PDF changed while extracting contents; run again")
    return digest.hexdigest()


def run(source, inplace, config, use_api, contents=False, catalogue=None):
    report = process(source, inplace, config, use_api, contents or catalogue is not None, catalogue is not None)
    if catalogue:
        description = report.get("contents", {}).get("description", "")
        if description:
            try:
                report["catalogue"] = catalogue.save(source, report.pop("sha256"), description)
            except (OSError, ValueError, subprocess.SubprocessError) as exc:
                report["catalogue"] = {"status": "failed", "reason": str(exc)}
        else:
            report["catalogue"] = {"status": "no_contents"}
    return report


def process(source, inplace, config, use_api, contents, need_digest):
    started = time.monotonic()
    engine = paddle_backend.engine_name(config)
    before = source.lstat()
    if not stat.S_ISREG(before.st_mode) or source.suffix.lower() != ".pdf":
        raise ValueError("Supply a local regular PDF file")
    target = source if inplace else source.with_name(source.stem + ".searchable.pdf")
    with ExitStack() as cleanup:
        with pdf.open(source) as doc:
            def read_contents(report, layout, unchanged):
                if contents:
                    report["contents"] = extract(doc, layout)
                    if need_digest and unchanged and report["contents"]["description"]:
                        report["sha256"] = verified_digest(source, before)
                return report

            try:
                check(doc, engine)
            except UnsupportedPdf as exc:
                if not contents or not doc.is_pdf or doc.needs_pass or doc.is_encrypted:
                    raise
                return read_contents({"source": str(source), "status": "skipped", "reason": str(exc)}, [], True)
            existing_text = set()
            candidate_pages = set()
            partial = {}
            for page in doc:
                words = page.get_text("words")
                if words:
                    existing_text.add(page.number)
                if needs_body_ocr(page, words):
                    candidate_pages.add(page.number)
                    if words:
                        partial[page.number] = words
            report = {"source": str(source), "engine": engine, "pages": len(doc), "pages_with_words": 0,
                      "pages_already_searchable": len(existing_text - candidate_pages)}
            if not candidate_pages:
                return read_contents({**report, "status": "skipped", "reason": "all pages already have text or are empty"}, [], True)
            if not inplace and os.path.lexists(target):
                raise ValueError("Searchable sibling already exists")
            concurrency = 1
            if use_api:
                endpoint(config)
                concurrency = int(config.get("OCR_CONCURRENCY", 4))
                if not 1 <= concurrency <= 32:
                    raise ValueError("OCR_CONCURRENCY must be between 1 and 32")
            t0 = time.monotonic()
            font_path = config.get("OCR_FONT") or os.environ.get("OCR_FONT")
            font = pdf.Font(fontfile=font_path) if font_path else pdf.Font("cjk")
            def recognize_page(page):
                if engine == "paddle":
                    return paddle_backend.recognize(page, config, font)
                return recognize(page, config.get("OCR_LANGUAGES", "eng"))
            layout = [new_words(recognize_page(page), partial.get(page.number))
                      if page.number in candidate_pages else [] for page in doc]
            report["pages_with_words"] = sum(bool(lines) for lines in layout)
            report["ocr_seconds"] = round(time.monotonic() - t0, 3)
            report[engine + "_seconds"] = report["ocr_seconds"]
            read_contents(report, layout, not any(layout))
            if not any(layout):
                return {**report, "status": "skipped", "reason": "no new words recognized"}
            fd, temporary = tempfile.mkstemp(prefix=".pdf-ocr-", suffix=".tmp", dir=source.parent)
            os.close(fd)
            cleanup.callback(Path(temporary).unlink, missing_ok=True)
            corrections = {}
            if use_api:
                corrections, usage = proofread(layout, config, concurrency)
                report.update(usage)
            if engine == "paddle":
                shutil.copyfile(source, temporary)
                with pdf.open(temporary) as output:
                    for n, page in enumerate(output, 1):
                        insert(page, layout[n - 1], corrections.get(n, {}), font)
                    output.saveIncr()
            else:
                for n, page in enumerate(doc, 1):
                    insert(page, layout[n - 1], corrections.get(n, {}), font)
                if not existing_text:
                    doc.subset_fonts()
                doc.save(temporary, deflate=True)
        with pdf.open(source) as original, pdf.open(temporary) as result:
            if len(result) != len(layout):
                raise ValueError("Output page count changed")
            if (original.metadata != result.metadata or original.get_xml_metadata() != result.get_xml_metadata()
                    or original.get_toc(False) != result.get_toc(False) or original.get_page_labels() != result.get_page_labels()
                    or original.embfile_names() != result.embfile_names()):
                raise ValueError("Output metadata or navigation changed")
            matched = sampled = 0
            for n, page in enumerate(result):
                old = original[n]
                old_words = old.get_text("words") if n in existing_text else []
                matrix = paddle_backend.render_matrix(old, 96)
                if ((old.rect, old.rotation, old.cropbox, old.mediabox, old.annot_xrefs()) !=
                        (page.rect, page.rotation, page.cropbox, page.mediabox, page.annot_xrefs())
                        or old.get_pixmap(matrix=matrix).digest != page.get_pixmap(matrix=matrix).digest
                        or (old_words and page.get_text("words")[:len(old_words)] != old_words)
                        or (layout[n] and not page.get_text("words"))):
                    raise ValueError(f"Output validation failed on page {n+1}")
                if engine == "paddle" and layout[n]:
                    found, count = paddle_backend.placement_sample(layout[n], page.get_text("words"))
                    matched += found
                    sampled += count
            if engine == "paddle":
                report["placement"] = {"matched": matched, "sampled": sampled}
        if inplace:
            now = os.stat(temporary)
            if (before.st_uid, before.st_gid) != (now.st_uid, now.st_gid):
                os.chown(temporary, before.st_uid, before.st_gid)
            shutil.copystat(source, temporary)
            os.utime(temporary, ns=(before.st_atime_ns, max(time.time_ns(), (before.st_mtime_ns // 10**9 + 1) * 10**9)))
        with open(temporary, "rb") as file:
            os.fsync(file.fileno())
        if need_digest and report["contents"]["description"]:
            report["sha256"] = verified_digest(Path(temporary), os.stat(temporary))
        if revision(source.lstat()) != revision(before):
            raise ValueError("Source changed during OCR; run again")
        if inplace:
            os.replace(temporary, target)
        else:
            os.link(temporary, target)
        report.update(status="updated", output=str(target), wall_seconds=round(time.monotonic() - started, 3))
        return report


def emit(record):
    print(json.dumps(record, ensure_ascii=False), flush=True)


def run_folder(folder, config, use_api, contents=False, catalogue=None):
    counts = {"updated": 0, "skipped": 0, "failed": 0}
    if catalogue:
        counts["catalogue_failed"] = 0
    started = time.monotonic()

    def record(result):
        counts[result["status"]] += 1
        if result.get("catalogue", {}).get("status") == "failed":
            counts["catalogue_failed"] += 1
        emit(result)

    def walk_error(exc):
        record({"source": exc.filename, "status": "failed", "reason": str(exc)})

    for directory, subdirs, names in os.walk(folder, onerror=walk_error, followlinks=False):
        subdirs.sort()
        for name in sorted(names):
            source = Path(directory) / name
            if source.suffix.lower() != ".pdf":
                continue
            try:
                if not stat.S_ISREG(source.lstat().st_mode):
                    continue
                result = run(source, True, config, use_api, contents, catalogue)
                if result.get("stopped_on_auth_or_quota"):
                    use_api = False
            except paddle_backend.BackendUnavailable:
                raise
            except UnsupportedPdf as exc:
                result = {"source": str(source), "status": "skipped", "reason": str(exc)}
            except (OSError, ValueError, RuntimeError, subprocess.SubprocessError) as exc:
                result = {"source": str(source), "status": "failed", "reason": str(exc)}
            record(result)
    emit({"folder": str(folder), **counts, "wall_seconds": round(time.monotonic() - started, 3)})
    return int(bool(counts["failed"] or counts.get("catalogue_failed")))


def main():
    parser = argparse.ArgumentParser(description="Add an invisible text layer to a local scanned PDF")
    parser.add_argument("path", type=Path, help="a PDF or a folder to process recursively in place")
    parser.add_argument("--engine", choices=("paddle", "tesseract"), help="override the configured local OCR engine")
    parser.add_argument("--in-place", action="store_true", help="atomically replace the source PDF")
    parser.add_argument("--contents", action="store_true", help="include raw contents entries in the JSON report")
    parser.add_argument("--catalogue-path", help="fill blank Library descriptions at the matching Nextcloud file or folder path (implies in-place)")
    parser.add_argument("--proofread", action="store_true", help="send recognized text to the configured endpoint")
    parser.add_argument("--env", type=Path, help="private dotenv file (default ~/.config/pdf-ocr/.env)")
    args = parser.parse_args()
    default = Path(os.environ.get("XDG_CONFIG_HOME", Path.home() / ".config")) / "pdf-ocr/.env"
    try:
        config = config_at(args.env or default, args.env is not None or args.proofread)
        if args.engine:
            config["OCR_ENGINE"] = args.engine
        paddle_backend.engine_name(config)
        catalogue = Catalogue(config, args.catalogue_path, args.path) if args.catalogue_path is not None else None
        if args.path.is_dir() and not args.path.is_symlink():
            return run_folder(args.path, config, args.proofread, args.contents, catalogue)
        result = run(args.path, args.in_place or catalogue is not None, config, args.proofread, args.contents, catalogue)
        emit(result)
        return int(result.get("catalogue", {}).get("status") == "failed")
    except subprocess.SubprocessError:
        parser.exit(1, "Tesseract failed or timed out; check the installed language packs.\n")
    except (OSError, ValueError, RuntimeError) as exc:
        parser.exit(1, f"pdf-ocr: {exc}\n")


if __name__ == "__main__":
    sys.exit(main())
