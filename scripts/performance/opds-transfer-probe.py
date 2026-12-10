"""Verify paginated OPDS discovery and bounded transfers on a labelled disposable Nextcloud."""
import argparse
import hashlib
import html
import re
import runpy
import secrets
import shutil
import subprocess
import tempfile
import time
from pathlib import Path
from urllib.parse import urlparse
import xml.etree.ElementTree as ET
import json

import requests

ROOT = Path(__file__).resolve().parents[2]
ATOM = "{http://www.w3.org/2005/Atom}"
ACQUIRE = "http://opds-spec.org/acquisition"
THUMB = "http://opds-spec.org/image/thumbnail"
TITLE = "Étoiles & <Lunes> 星 #1 (β)"


def corpus(directory):
    fixture = runpy.run_path(str(ROOT / "scripts/generate-mixed-publications.py"))
    for number in range(26):
        data = fixture["metadata"](number, "epub")
        if number == 0:
            data["title"] = html.escape(TITLE)
        fixture["write_epub"](directory / f"Book-{number:02}.epub", data)
    (directory / "Unrelated.txt").write_text("A non-publication fixture.")
    info = fixture["metadata"](1, "opf")
    (directory / "Metadata.opf").write_text(fixture["opf_document"](info))
    name = directory / "Large.pdf"
    fixture["write_pdf"](name, fixture["metadata"](1, "pdf"))
    original = name.read_bytes()
    marker = re.search(rb"startxref\n(\d+)\n%%EOF", original)
    old_offset = int(marker[1])
    assert original[old_offset:].startswith(b"xref")
    # Legal comment lines between the final object and xref leave object offsets intact.
    chunk = (b"%" + b"m" * 1022 + b"\n") * 1024
    with name.open("wb") as stream:
        stream.write(original[:old_offset])
        for _ in range(128):
            stream.write(chunk)
        stream.write(original[old_offset:marker.start(1)])
        stream.write(str(old_offset + len(chunk) * 128).encode())
        stream.write(original[marker.end(1):])
    return name


def run(args):
    def docker(*cmd, **kwargs):
        return subprocess.check_output(["docker", *cmd], **kwargs)

    assert docker("inspect", "--format", '{{index .Config.Labels "library.disposable"}}', args.container).strip() == b"personal-lists"
    base = args.base_url.rstrip("/")
    origin = urlparse(base)
    assert origin.scheme == "http" and origin.hostname == "127.0.0.1" and origin.port
    uid = "opds-transfer-" + secrets.token_hex(8)
    remote = "/tmp/" + uid
    key = (args.profile / "profiler-key").read_text().strip()
    http = requests.Session()
    http.trust_env = False

    def setup(action, *extra, **kwargs):
        return docker("exec", "-i", "-u", "www-data", "-e", "LIBRARY_DISPOSABLE_FIXTURE=1", args.container,
                      "php", remote + "/fixture.php", action, uid, *extra, **kwargs)

    def get(url, label="", **kwargs):
        target = urlparse(url)
        assert (target.scheme, target.netloc) == (origin.scheme, origin.netloc)
        headers = kwargs.pop("headers", {})
        if label:
            headers.update({"X-Library-Benchmark": key, "X-Library-Benchmark-Id": uid + "-" + label})
        response = http.get(url, headers=headers, allow_redirects=False, timeout=(5, 90), **kwargs)
        assert "no-store" in response.headers.get("Cache-Control", ""), response.status_code
        return response

    def feed(url, **kwargs):
        with get(url, **kwargs) as result:
            result.raise_for_status()
            assert result.headers["Content-Type"].startswith("application/atom+xml")
            return ET.fromstring(result.content)

    def href(doc, rel):
        link = doc.find(f"{ATOM}link[@rel='{rel}']")
        return link.get("href") if link is not None else None

    with tempfile.TemporaryDirectory(prefix=uid + "-") as tmp:
        folder = Path(tmp)
        books = folder / "books"
        books.mkdir()
        pdf = corpus(books)
        shutil.copyfile(Path(__file__).with_name("opds-transfer-fixture.php"), folder / "fixture.php")
        for path in books.iterdir():
            path.chmod(0o644)
        books.chmod(0o755)
        (folder / "fixture.php").chmod(0o644)
        docker("exec", args.container, "mkdir", "-m", "755", remote)
        try:
            docker("cp", str(books), args.container + ":" + remote + "/books")
            docker("cp", str(folder / "fixture.php"), args.container + ":" + remote + "/fixture.php")
            setup("seed")
            def connect(account, action):
                create = """import {createTemporaryAppPassword as create} from './scripts/temporary-app-password.mjs';
                    process.stdout.write(create(process.argv[1], process.argv[2], 'OPDS transfer'));"""
                credential = subprocess.check_output(["node", "--input-type=module", "-e", create, args.container, account], cwd=ROOT).split()[-1]
                setup(action, input=credential)
                http.cookies.clear()
                http.auth = (account, credential.decode())

            connect(uid, "register")
            endpoint = base + "/apps/library/opds"
            page = feed(endpoint, params={"view": "books"})
            entries = []
            sizes = []
            while True:
                batch = page.findall(ATOM + "entry")
                sizes.append(len(batch))
                entries.extend(batch)
                next_url = href(page, "next")
                if not next_url:
                    break
                assert len(sizes) < 4, "Pagination failed to advance"
                page = feed(next_url)
            ids = {e.findtext(ATOM + "id") for e in entries}
            assert len(ids) == len(entries) == 27 and max(sizes) <= 24 and len(sizes) > 1, sizes
            hits = feed(endpoint, params={"view": "books", "q": "Étoiles"}).findall(ATOM + "entry")
            assert [e.findtext(ATOM + "title") for e in hits] == [TITLE]
            assert not feed(endpoint, params={"view": "books", "q": "AbsentFixtureTitleXYZ"}).findall(ATOM + "entry")
            isbn = "9780306406157"
            isbn_hits = feed(endpoint, params={"view": "books", "q": isbn}).findall(ATOM + "entry")
            assert [entry.findtext(ATOM + "title") for entry in isbn_hits] == [isbn], "Identifier search duplicated or missed an edition"
            with get(href(hits[0], THUMB)) as cover:
                assert cover.ok and cover.headers["Content-Type"].startswith("image/svg+xml") and b"Library cover placeholder" in cover.content

            url = next(href(e, ACQUIRE) for e in entries if e.find(f"{ATOM}link[@rel='{ACQUIRE}']").get("type") == "application/pdf")
            expected_size = pdf.stat().st_size
            with pdf.open("rb") as stream:
                expected_sum = hashlib.file_digest(stream, "sha256").digest()
                stream.seek(-4096, 2)
                tail = stream.read()
            start = time.perf_counter()
            with get(url, "full", stream=True) as response:
                assert response.status_code == 200 and response.headers["Content-Type"].startswith("application/pdf")
                actual = hashlib.sha256()
                count = 0
                for chunk in response.iter_content(64 * 1024):
                    count += len(chunk)
                    actual.update(chunk)
                assert count == expected_size and actual.digest() == expected_sum
            elapsed = time.perf_counter() - start
            with get(url, "tail", headers={"Range": "bytes=-4096"}) as partial:
                assert partial.status_code == 206 and partial.content == tail
                assert partial.headers["Content-Range"] == f"bytes {expected_size - 4096}-{expected_size - 1}/{expected_size}"
            with get(url, "beyond", headers={"Range": f"bytes={expected_size}-"}) as invalid:
                assert invalid.status_code == 416 and not invalid.content
                assert invalid.headers["Content-Range"] == f"bytes */{expected_size}"
            rows = docker("exec", args.container, "grep", "-F", '"id":"' + uid + "-", "/tmp/library-performance-http.jsonl")
            samples = {row["id"][len(uid) + 1:]: row for row in map(json.loads, rows.splitlines())}
            assert samples.keys() == {"full", "tail", "beyond"}
            peaks = {name: row["peakMemoryBytes"] for name, row in samples.items()}
            assert max(peaks.values()) < expected_size // 2, peaks
            print(f"OPDS pages {sizes}, 27 unique acquisitions, Unicode search and cover placeholder verified.")
            print(f"Byte-identical {expected_size}-byte PDF in {elapsed:.3f}s, tail 206 and invalid range 416.")
            print("PHP peak bytes:", peaks)

            # Match precise item IDs across pages, including hits beyond the first candidate window.
            for term, expected in json.loads(setup("search-pages")).items():
                actual = []
                found = feed(endpoint, params={"view": "books", "q": term})
                while True:
                    for entry in found.findall(ATOM + "entry"):
                        actual.append(int(urlparse(href(entry, ACQUIRE)).path.split("/")[-2]))
                    following = href(found, "next")
                    if not following:
                        break
                    assert len(actual) <= len(expected) and found.findall(ATOM + "entry"), term
                    found = feed(following)
                assert actual == expected, (term, len(actual), len(expected))
            print("Dense, sparse and late-only searches returned the exact ordered file editions across 130 sources.")

            grants = json.loads(setup("shares"))
            connect(uid + "-reader", "register-recipient")
            first = feed(endpoint, params={"view": "shared"})
            second = feed(href(first, "next"))
            first_grants = first.findall(ATOM + "entry")
            second_grants = second.findall(ATOM + "entry")
            assert (len(first_grants), len(second_grants)) == (24, 2) and href(second, "next") is None
            directory = [href(entry, "subsection") for entry in first_grants + second_grants]
            assert len(set(directory)) == 26 and len(grants) == 26
            oldest = feed(directory[-1])
            assert [entry.findtext(ATOM + "title") for entry in oldest.findall(ATOM + "entry")] == [TITLE]
            descriptor = href(oldest, "search")
            with get(descriptor) as discovery:
                discovery.raise_for_status()
                search = ET.fromstring(discovery.content).find("{http://a9.com/-/spec/opensearch/1.1/}Url").get("template")
            direct = oldest.find(f"{ATOM}link[@rel='search'][@type='application/atom+xml']")
            assert direct is not None and direct.get("href") == search
            assert "{searchTerms}" in search
            matches = feed(search.replace("{searchTerms}", requests.utils.quote("Étoiles")))
            assert [entry.findtext(ATOM + "title") for entry in matches.findall(ATOM + "entry")] == [TITLE]
            for term in ["étoiles", "#1 (Β)"]:
                hits = feed(search.replace("{searchTerms}", requests.utils.quote(term)))
                assert [e.findtext(ATOM + "title") for e in hits.findall(ATOM + "entry")] == [TITLE]
            assert not feed(search.replace("{searchTerms}", "Mixed")).findall(ATOM + "entry"), "An unselected title was searchable"
            acquired = href(matches.find(ATOM + "entry"), ACQUIRE)
            with get(acquired) as shared_file:
                assert shared_file.content == (books / "Book-00.epub").read_bytes()
            setup("revoke", str(grants[0]))
            for denied in [directory[-1], descriptor, search.replace("{searchTerms}", "Mixed"), acquired]:
                with get(denied) as result:
                    assert result.status_code == 404, result.status_code
            print("26 selected grants over two pages, scoped OpenSearch, original bytes and post-revocation denial verified.")
        finally:
            http.close()
            try:
                setup("remove")
            finally:
                docker("exec", args.container, "rm", "-rf", "--", remote)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("container")
    parser.add_argument("base_url")
    parser.add_argument("profile", type=Path)
    run(parser.parse_args())
