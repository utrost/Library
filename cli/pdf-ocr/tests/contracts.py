"""Run with python -m unittest discover -s cli/pdf-ocr/tests -p contracts.py."""
import contextlib
import json
import os
import tempfile
import threading
import time
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from unittest.mock import patch

import pymupdf as pdf
from pdf_ocr.cli import config_at, run
from pdf_ocr.proof import endpoint, proofread


def scan(path, pages=2):
    with pdf.open() as out:
        for i in range(pages):
            page = out.new_page(width=320, height=160)
            with pdf.open() as text:
                text.new_page(width=320, height=160).insert_text((20, 70), f"silver orchard marker {i + 1}", fontsize=18)
                page.insert_image(page.rect, pixmap=text[0].get_pixmap(dpi=144))
        out.new_page(width=320, height=160)
        out.set_metadata({"title": "Original title"})
        out.set_toc([[1, "Beginning", 1]])
        out.save(path)


class PdfTests(unittest.TestCase):
    def test_sibling_and_in_place(self):
        with tempfile.TemporaryDirectory() as d:
            src = Path(d) / "issue.pdf"
            scan(src)
            src.chmod(0o640)
            orig = src.stat()
            result = run(src, False, {}, False)
            self.assertEqual(result["pages_with_words"], 2)
            with pdf.open(result["output"]) as out, pdf.open(src) as old:
                self.assertEqual(old.get_toc(), out.get_toc())
                self.assertEqual(old.metadata["title"], out.metadata["title"])
                for i in range(2):
                    self.assertTrue(out[i].search_for(f"silver orchard marker {i+1}"))
                    self.assertFalse(old[i].search_for("orchard"))
                    self.assertEqual(out[i].get_pixmap().digest, old[i].get_pixmap().digest)
                self.assertFalse(out[2].get_text("words"))
            run(src, True, {}, False)
            self.assertNotEqual(src.stat().st_ino, orig.st_ino)
            self.assertGreater(src.stat().st_mtime_ns // 10**9, orig.st_mtime_ns // 10**9)
            self.assertEqual(src.stat().st_mode, orig.st_mode)
            before = src.read_bytes()
            with self.assertRaisesRegex(ValueError, "searchable"):
                run(src, True, {}, False)
            self.assertEqual(src.read_bytes(), before)

    def test_conflict(self):
        with tempfile.TemporaryDirectory() as d:
            src = Path(d) / "issue.pdf"
            scan(src, 1)
            from pdf_ocr.cli import recognize
            def edited(page, language):
                os.utime(src)
                return recognize(page, language)
            with patch("pdf_ocr.cli.recognize", edited), self.assertRaisesRegex(ValueError, "changed"):
                run(src, True, {}, False)
            self.assertFalse(list(Path(d).glob("*.tmp")))
            with pdf.open(src) as original:
                self.assertFalse(original[0].get_text("words"))

    def test_unsupported_documents_retain_original(self):
        with tempfile.TemporaryDirectory() as d:
            for kind in ("empty", "form", "encrypted", "mixed", "rotated"):
                with self.subTest(kind):
                    path = Path(d) / (kind + ".pdf")
                    with pdf.open() as doc:
                        page = doc.new_page(width=200, height=200)
                        if kind == "form":
                            field = pdf.Widget()
                            field.field_name = "signature"
                            field.field_type = pdf.PDF_WIDGET_TYPE_SIGNATURE
                            field.rect = pdf.Rect(10, 10, 80, 40)
                            page.add_widget(field)
                        if kind == "mixed":
                            page.insert_text((20, 40), "already searchable")
                            doc.new_page()
                        if kind == "rotated":
                            page.set_rotation(90)
                        options = {"encryption": pdf.PDF_ENCRYPT_AES_256, "user_pw": "fixture"} if kind == "encrypted" else {}
                        doc.save(path, **options)
                    original = path.read_bytes()
                    with self.assertRaises(ValueError):
                        run(path, True, {}, False)
                    self.assertEqual(original, path.read_bytes())

    def test_config(self):
        with tempfile.TemporaryDirectory() as d:
            path = Path(d) / ".env"
            path.write_text("OPENAI_BASE_URL=https://example.com/v1\n")
            path.chmod(0o644)
            with self.assertRaises(ValueError):
                config_at(path, True)
            path.chmod(0o600)
            with self.assertRaises(ValueError):
                endpoint(config_at(path, True))


@contextlib.contextmanager
def provider(mode):
    seen = []
    class Handler(BaseHTTPRequestHandler):
        def log_message(self, *args):
            pass
        def do_POST(self):
            doc = json.loads(json.loads(self.rfile.read(int(self.headers["Content-Length"])))["messages"][1]["content"])
            page = doc["page"]
            seen.append(page)
            if mode == "timeout":
                self.connection.shutdown(2)
                return
            if mode in ("quota", "backoff") and (mode == "quota" or len(seen) == 1):
                self.send_response(429)
                self.send_header("Retry-After", "0")
                self.end_headers()
                self.wfile.write(b'{"code":"insufficient_quota"}' if mode == "quota" else b'{}')
                return
            time.sleep(.035 * (5-page))
            doc["lines"][0]["text"] = "orchard"
            doc["lines"][1]["text"] = "page 88"
            msg = "broken" if mode == "bad" else json.dumps(doc)
            data = {"choices": [{"message": {"content": msg}}], "usage": {"prompt_tokens": 10, "completion_tokens": 5}}
            self.send_response(200)
            self.end_headers()
            self.wfile.write(json.dumps(data).encode())
    with ThreadingHTTPServer(("127.0.0.1", 0), Handler) as server:
        thread = threading.Thread(target=server.serve_forever)
        thread.start()
        url = f"http://127.0.0.1:{server.server_port}/v1"
        try:
            yield {"OPENAI_BASE_URL": url, "OCR_KEY_ENDPOINT": url, "OPENAI_API_KEY": "fixture",
                   "OCR_CURRENCY": "USD", "OCR_INPUT_PRICE": ".1", "OCR_OUTPUT_PRICE": ".5", "OCR_CACHED_PRICE": ".01"}, seen
        finally:
            server.shutdown()
            thread.join()


class ProofTests(unittest.TestCase):
    layout = [[[["orcbard", 0, 0, 10, 10]], [["page", 0, 10, 10, 10], [str(i), 10, 10, 8, 10]]] for i in range(1, 5)]

    def test_parallel(self):
        with provider("ok") as (config, seen):
            serial, first = proofread(self.layout, config, 1)
            parallel, last = proofread(self.layout, config, 4)
        self.assertEqual(serial, parallel)
        self.assertEqual(parallel, {i: {0: ["orchard"]} for i in range(1, 5)})
        self.assertLess(last["proofreading_seconds"], first["proofreading_seconds"])
        self.assertEqual(last["fallback_lines"], 4)
        self.assertEqual(last["output_tokens"], 20)
        self.assertAlmostEqual(last["estimated_cost"], .000014)

    def test_failures(self):
        for mode, calls in [("quota", 1), ("timeout", 4), ("bad", 4), ("backoff", 5)]:
            with self.subTest(mode), provider(mode) as (config, seen):
                _, report = proofread(self.layout, config, 1)
                self.assertEqual(len(seen), calls)
                self.assertEqual(report["calls"], calls)
                if mode == "bad":
                    self.assertEqual(report["accepted_lines"], 0)
                    self.assertEqual(report["output_tokens"], 20)
                if mode == "timeout":
                    self.assertEqual(report["missing_usage"], 4)
