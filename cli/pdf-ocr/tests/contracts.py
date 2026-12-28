"""Run with python -m unittest discover -s cli/pdf-ocr/tests -p contracts.py."""
import hashlib
import contextlib
import json
import os
import subprocess
import sys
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
            self.assertEqual(run(src, True, {}, False)["status"], "skipped")
            self.assertEqual(src.read_bytes(), before)

    def test_mixed_page_positions_and_repeat(self):
        with tempfile.TemporaryDirectory() as d:
            src = Path(d) / "mixed.pdf"
            scan(src, 2)
            with pdf.open(src) as doc:
                doc[0].insert_text((20, 45), "Keep this native text")
                doc.saveIncr()
                old_words = doc[0].get_text("words")
            from pdf_ocr.cli import recognize
            with provider("bad") as (config, seen), patch("pdf_ocr.cli.recognize", wraps=recognize) as engine:
                result = run(src, True, config, True)
                self.assertEqual(seen, [2])
                self.assertEqual(engine.call_count, 1)
                self.assertEqual(result["pages_already_searchable"], 1)
                self.assertEqual(result["pages_with_words"], 1)
                with pdf.open(src) as doc:
                    self.assertEqual(doc[0].get_text("words"), old_words)
                    self.assertTrue(doc[1].search_for("orchard"))
                snapshot = src.read_bytes(), src.stat().st_mtime_ns
                self.assertEqual(run(src, True, config, True)["status"], "skipped")
                self.assertEqual(snapshot, (src.read_bytes(), src.stat().st_mtime_ns))
                self.assertEqual(seen, [2])
                self.assertEqual(engine.call_count, 1)

    def test_folder_entrypoint(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp) / "magazines"
            nested = root / "year" / "winter"
            nested.mkdir(parents=True)
            outside = Path(tmp) / "outside"
            outside.mkdir()
            scan(outside / "external.pdf", 1)
            (root / "shortcut.pdf").symlink_to(outside / "external.pdf")
            (root / "shortcut").symlink_to(outside, target_is_directory=True)
            (root / "cycle").symlink_to(root, target_is_directory=True)
            (root / "notes.txt").write_text("notes")
            broken = root / "broken.pdf"
            broken.write_bytes(b"broken")
            target = nested / "special.PDF"
            scan(target, 1)
            with pdf.open() as doc:
                doc.new_page().insert_text((32, 54), "native text")
                doc.save(root / "native.pdf")
            command = [sys.executable, "-m", "pdf_ocr.cli", str(root)]
            with patch.dict(os.environ, {"XDG_CONFIG_HOME": tmp}):
                first = subprocess.run(command, capture_output=True, text=True)
                self.assertEqual(first.returncode, 1, first.stderr)
                records = [json.loads(line) for line in first.stdout.splitlines()]
                self.assertEqual([r["status"] for r in records[:-1]], ["failed", "skipped", "updated"])
                self.assertEqual([records[-1][k] for k in ("updated","skipped","failed")], [1,1,1])
                with pdf.open(target) as doc:
                    self.assertTrue(doc[0].search_for("orchard"))
                self.assertEqual(broken.read_bytes(), b"broken")
                broken.unlink()
                before = target.read_bytes(), target.stat().st_mtime_ns
                second = subprocess.run(command, capture_output=True, text=True, check=True)
                summary = json.loads(second.stdout.splitlines()[-1])
                self.assertEqual([summary[k] for k in ("updated","skipped","failed")], [0,2,0])
                self.assertEqual(before, (target.read_bytes(), target.stat().st_mtime_ns))
                with pdf.open(outside / "external.pdf") as doc:
                    self.assertFalse(doc[0].get_text("words"))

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
            for kind in ("form", "encrypted", "rotated"):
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
            if len(doc["lines"]) > 1:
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


class ContentsTests(unittest.TestCase):
    titles = ["Winter orchards", "Hidden valleys", "Copper forest",
              "Silver islands", "River markets", "Garden bridges"]

    def contents_page(self, doc):
        page = doc.new_page(width=600, height=400)
        page.insert_text((30, 52), "Contents", fontsize=24)
        for i, title in enumerate(self.titles):
            x = 30 + 300 * (i // 3)
            y = 110 + 48 * (i % 3)
            page.insert_text((x, y), title, fontsize=15)
            page.insert_text((x+180, y), str(12+i*4), fontsize=15)
        return page

    def test_native_and_image_columns_via_folder(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            nested = root / "edition"
            nested.mkdir()
            with pdf.open() as native, pdf.open() as mixed:
                page = self.contents_page(native)
                native.save(root / "native.pdf")
                scan = mixed.new_page(width=600, height=400)
                scan.insert_image(scan.rect, pixmap=page.get_pixmap(dpi=144))
                scan.insert_text((25, 16), "Journal")
                scan.insert_text((295, 392), "7")
                original = scan.get_pixmap().digest
                mixed.new_page().insert_text((15, 55), "Native editorial")
                mixed.save(nested / "scan.pdf")
            command = [sys.executable, "-m", "pdf_ocr.cli", "--contents", str(root)]
            with patch.dict(os.environ, {"XDG_CONFIG_HOME": tmp}):
                result = subprocess.run(command, capture_output=True, text=True, check=True)
                native, scanned, _ = map(json.loads, result.stdout.splitlines())
                expected = "\n".join(f"{name} — {12+i*4}" for i, name in enumerate(self.titles))
                for record in (native, scanned):
                    self.assertEqual(record["contents"]["description"], expected)
                    self.assertEqual(record["contents"]["pages"], [1])
                self.assertEqual(scanned["pages_with_words"], 1)
                with pdf.open(nested / "scan.pdf") as doc:
                    self.assertTrue(doc[0].search_for("Garden bridges"))
                    self.assertTrue(doc[1].search_for("Native editorial"))
                    self.assertEqual(doc[0].get_pixmap().digest, original)
                    self.assertEqual([w[4] for w in doc[0].get_text("words")].count("Journal"), 1)
                before = (nested / "scan.pdf").stat().st_mtime_ns
                again = subprocess.run(command, capture_output=True, text=True, check=True)
                self.assertEqual(json.loads(again.stdout.splitlines()[-1])["updated"], 0)
                self.assertEqual(before, (nested / "scan.pdf").stat().st_mtime_ns)
                self.assertEqual(json.loads(again.stdout.splitlines()[1])["contents"]["description"], expected)

    def test_contents_on_rotated_page_in_display_coordinates(self):
        from pdf_ocr.contents import extract
        with pdf.open() as doc:
            page = doc.new_page(width=400, height=600)
            page.set_rotation(90)
            def display_text(x, y, text):
                origin = pdf.Point(x, y) * page.derotation_matrix
                page.insert_text(origin, text, fontsize=15, rotate=90)
            display_text(30, 52, "Contents")
            for i, title in enumerate(self.titles[:3]):
                display_text(30, 110 + 48*i, title)
                display_text(210, 110 + 48*i, str(12+i*4))
            self.assertEqual(extract(doc, [])["description"],
                             "\n".join(f"{title} — {12+i*4}" for i, title in enumerate(self.titles[:3])))

    def test_bookmarks_window_and_no_list(self):
        from pdf_ocr.contents import extract
        with pdf.open() as doc:
            for i in range(8):
                doc.new_page().insert_text((22, 38), "Subscribe today")
            self.contents_page(doc)
            doc.set_toc([[1, f"scan-{i}.jpg", i] for i in range(1, 5)])
            self.assertEqual(extract(doc, [])["method"], "none")
            doc.set_toc([[1, name, i] for i, name in enumerate(self.titles[:3], 2)])
            result = extract(doc, [])
            self.assertEqual(result["method"], "bookmarks")
            self.assertEqual(result["description"].splitlines()[-1], "Copper forest — PDF p. 4")

    def test_unnumbered_cover_and_unrelated_advertisement(self):
        from pdf_ocr.contents import extract
        with pdf.open() as doc:
            cover = doc.new_page()
            for i, title in enumerate(self.titles[:3]):
                cover.insert_text((24, 80+50*i), title)
                cover.insert_text((24, 94+50*i), "With 12 Illustrations")
            ad = doc.new_page()
            for i in range(3):
                ad.insert_text((24, 80+20*i), f"Order product {10+i}")
            self.assertEqual(extract(doc, [])["description"], "\n".join(self.titles[:3]))

    def test_catalogue_retry_maps_nested_path_and_keeps_pdf(self):
        from pdf_ocr.catalogue import Catalogue
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            nested = root / "year"
            nested.mkdir()
            src = nested / "Magazine (2).PDF"
            with pdf.open() as doc:
                self.contents_page(doc)
                doc.save(src)
            settings = {"LIBRARY_CONTAINER": "rehearsal", "LIBRARY_USER": "reader"}
            catalogue = Catalogue(settings, "/My magazines", root)
            before = src.stat().st_mtime_ns
            with patch("pdf_ocr.catalogue.subprocess.run") as command:
                command.return_value = subprocess.CompletedProcess([], 1, "", "PDF contents differ")
                report = run(src, True, {}, False, catalogue=catalogue)
                self.assertEqual(report["status"], "skipped")
                self.assertEqual(report["catalogue"]["status"], "failed")
                sent = json.loads(command.call_args.kwargs["input"])
                self.assertEqual(sent["path"], "/My magazines/year/Magazine (2).PDF")
                self.assertEqual(sent["user"], "reader")
                self.assertEqual(sent["description"], report["contents"]["description"])
                self.assertEqual(sent["sha256"], hashlib.sha256(src.read_bytes()).hexdigest())
                command.return_value = subprocess.CompletedProcess([], 0, '{"status":"already_filled","item":1}', "")
                self.assertEqual(run(src, True, {}, False, catalogue=catalogue)["catalogue"]["status"], "already_filled")
                self.assertEqual(src.stat().st_mtime_ns, before)
                blank = root / "blank.pdf"
                with pdf.open() as doc:
                    doc.new_page()
                    doc.save(blank)
                self.assertEqual(run(blank, True, {}, False, catalogue=catalogue)["catalogue"]["status"], "no_contents")
                self.assertEqual(command.call_count, 2)


class PaddleContracts(unittest.TestCase):
    def test_bounded_rotation_and_incremental_write(self):
        from pdf_ocr import paddle_backend
        from pdf_ocr.cli import UnsupportedPdf, check
        with tempfile.TemporaryDirectory() as d:
            src = Path(d) / "rotated.pdf"
            with pdf.open() as doc:
                page = doc.new_page(width=2200, height=1500)
                page.draw_rect((12, 12, 60, 60))
                page.set_rotation(90)
                doc.save(src)
            def recognize(page, config, font):
                self.assertLessEqual(max(page.rect * paddle_backend.render_matrix(page, 300)), 3200)
                quad = [pdf.Point(x, y) * page.derotation_matrix for x, y in
                        [(120, 100), (360, 103), (360, 135), (120, 132)]]
                return [paddle_backend.positioned_line("Silver orchard", quad, font)]
            with pdf.open(src) as doc:
                with self.assertRaises(UnsupportedPdf):
                    check(doc)
                check(doc, "paddle")
            with patch.object(paddle_backend, "recognize", recognize):
                result = run(src, False, {"OCR_ENGINE": "paddle"}, False, contents=True)
            out = Path(result["output"])
            self.assertTrue(out.read_bytes().startswith(src.read_bytes()))
            self.assertEqual(result["placement"], {"matched": 2, "sampled": 2})
            with pdf.open(out) as doc:
                self.assertEqual(doc[0].rotation, 90)
                self.assertTrue(doc[0].search_for("orchard"))
            with patch.object(paddle_backend, "recognize", side_effect=AssertionError):
                self.assertEqual(run(out, True, {"OCR_ENGINE": "paddle"}, False)["status"], "skipped")

    def test_unavailable_models_leave_source_untouched(self):
        from pdf_ocr.paddle_backend import BackendUnavailable
        with tempfile.TemporaryDirectory() as d:
            src = Path(d) / "test.pdf"
            scan(src, 1)
            original = src.read_bytes()
            with self.assertRaises(BackendUnavailable):
                run(src, True, {"OCR_ENGINE": "paddle", "OCR_MODEL_DIR": d}, False)
            self.assertEqual(src.read_bytes(), original)

    def test_legacy_geometry_recheck_and_publication(self):
        from pdf_ocr import paddle_backend
        with tempfile.TemporaryDirectory() as d, patch.dict(os.environ, {
            "MAGAZINE_ROOT": d, "MAGAZINE_SCRATCH": d, "MAGAZINE_STATE": d, "OCR_ENGINE": "paddle",
            "MAGAZINE_MOUNT": "Shelf", "MAGAZINE_CONTAINER_ROOT": "/external/shelf",
            "LIBRARY_USER": "reader", "LIBRARY_CONTAINER": "test",
        }):
            with patch.object(sys, "path", [str(Path(__file__).resolve().parents[1] / "magazines"), *sys.path]):
                import magazine_queue as queue
                import work
            src = Path(d) / "test.pdf"
            scan(src, 1)
            with contextlib.closing(queue.db()) as con:
                for i, reason in enumerate((*queue.GEOMETRY_HOLDS, "signed or restricted PDF")):
                    con.execute("INSERT INTO jobs(rel,stamp,state,pages,size,detail) VALUES(?,?,'held',2,?,?)",
                                (src.name if not i else str(i), queue.stamp(src), src.stat().st_size, reason))
                self.assertEqual(queue.recheck_geometry(con), 2)
                self.assertEqual(queue.recheck_geometry(con), 0)
                self.assertEqual(con.execute("SELECT state FROM jobs WHERE rel='2'").fetchone()[0], "held")
                def recognize(page, config, font):
                    quad = [pdf.Point(x, y) for x, y in [(20, 52), (222, 52), (222, 73), (20, 73)]]
                    return [paddle_backend.positioned_line("silver orchard marker", quad, font)]
                con.execute("UPDATE jobs SET state='running' WHERE rel=?", (src.name,))
                row = lambda: con.execute("SELECT * FROM jobs WHERE rel=?", (src.name,)).fetchone()
                with patch.object(paddle_backend, "recognize", recognize):
                    work.prepare(con, row(), src)
                staged = row()
                self.assertEqual(staged["state"], "publishing")
                self.assertEqual(queue.digest(Path(staged["backup"])), queue.digest(src))
                # Exercise the actual lock/index handshake against a disposable index peer.
                docker = Path(d) / "docker"
                docker.write_text("#!/bin/sh\nread path\necho locked\nread action\n"
                                  "test \"$action\" = index && echo indexed\n")
                docker.chmod(0o700)
                with patch.dict(os.environ, PATH=d + os.pathsep + os.environ["PATH"]):
                    work.finish(con, staged, src)
                self.assertEqual(row()["state"], "done")
                self.assertEqual(queue.digest(src), staged["after"])
                self.assertEqual(con.execute("SELECT COUNT(*) FROM receipts").fetchone()[0], 1)
