"""Optional local evidence for human review. Never called by catalogue scans."""

import html.parser
import posixpath
import re
import subprocess
import tempfile
import zipfile
from pathlib import Path

from document import member, relative


class Body(html.parser.HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.inside = False
        self.content = []
        self.images = []

    def handle_starttag(self, tag, attrs):
        tag = tag.split(":")[-1]
        a = dict(attrs)
        if tag == "body":
            self.inside = True
        if self.inside and tag in ("p", "div", "h1", "h2", "br", "li"):
            self.content.append("\n")
        if self.inside and tag in ("img", "image"):
            self.images.append(a.get("src") or a.get("xlink:href") or a.get("href"))

    def handle_endtag(self, tag):
        if tag == "body":
            self.inside = False

    def handle_data(self, data):
        if self.inside:
            self.content.append(data)


def run(args):
    return subprocess.run(
        args, stdin=subprocess.DEVNULL, capture_output=True, timeout=30, check=True
    ).stdout


def ocr(image):
    return run(["tesseract", str(image), "stdout", "-l", "eng"]).decode("utf-8").strip()


def printed_claims(content):
    """Offer labelled printing/credit evidence for review without changing the saved edition."""
    lines = [line.strip() for line in content.splitlines() if line.strip()]
    claims = []
    for i, line in enumerate(lines):
        for match in re.finditer(
            r"(?<![0-9])(?:97[89][ -]?(?:[0-9][ -]?){9}[0-9]|[0-9](?:[ -]?[0-9]){8}[ -]?[0-9X])(?![0-9])",
            line,
        ):
            if "isbn" not in line.casefold():
                continue
            value = match.group()
            scope = next(
                (
                    s
                    for s in ("hardcover", "digital", "print", "paperback", "e-book")
                    if s in line.casefold()
                ),
                None,
            )
            claims.append(
                {"field": "isbn", "value": value, "scope": scope, "evidence": line}
            )
        lccn = re.search(
            r"Library of Congress Control Number:\s*(\d+)", line, re.IGNORECASE
        )
        if lccn:
            claims.append({"field": "lccn", "value": lccn[1], "evidence": line})
        if re.search(
            r"(?:first edition|1st edition|digital edition|1\. auflage|first published)",
            line,
            re.IGNORECASE,
        ):
            claims.append(
                {"field": "editionStatement", "value": line, "evidence": line}
            )
        for role, pattern in (
            ("editor", r"^edited by\b"),
            ("generalEditor", r"\bgeneral editor\b"),
            ("translator", r"^translated (?:by|from)\b|^aus dem .+ischen$"),
        ):
            if re.search(pattern, line, re.IGNORECASE):
                value = line
                if i + 1 < len(lines) and (
                    line.lower() == "edited by" or line.lower().startswith("aus dem ")
                ):
                    value += " " + lines[i + 1]
                claims.append({"field": role, "value": value, "evidence": value})
    return claims


def evidence(source, content, method, **extra):
    return dict(
        source=source,
        field="frontMatterText",
        value=content.strip(),
        method=method,
        claims=printed_claims(content),
        **extra,
    )


def collect(path, record, use_ocr):
    found = []
    with tempfile.TemporaryDirectory() as work:
        image = Path(work) / "page.png"
        if record["format"] == "pdf":
            for page in range(1, min(8, record.get("physicalPages", 0)) + 1):
                source = {"physicalPage": page}
                selection = ["-f", str(page), "-l", str(page)]
                value = run(
                    ["pdftotext", "-layout", *selection, str(path.resolve()), "-"]
                ).decode()
                private = bool(re.search("[\ue000-\uf8ff]", value))
                found.append(evidence(source, value, "text", privateUseGlyphs=private))
                if use_ocr and (private or len(value.strip()) < 15):
                    run(
                        [
                            "pdftoppm",
                            *selection,
                            "-scale-to",
                            "2400",
                            "-singlefile",
                            "-png",
                            str(path.resolve()),
                            str(image.with_suffix("")),
                        ]
                    )
                    found.append(evidence(source, ocr(image), "ocr"))
        else:
            with zipfile.ZipFile(path) as archive:
                for pkg in record["packages"]:
                    for i, entry in enumerate(pkg["spine"][:160]):
                        if (
                            not entry.lower().endswith((".html", ".xhtml", ".htm"))
                            or archive.getinfo(entry).file_size > 256 * 1024
                        ):
                            continue
                        body = Body()
                        body.feed(member(archive, entry).decode("utf-8-sig"))
                        value = "\n".join(
                            line.strip()
                            for line in "".join(body.content).splitlines()
                            if line.strip()
                        )
                        marked = re.search(
                            "copyright|titlepage|impressum",
                            posixpath.basename(entry),
                            re.IGNORECASE,
                        )
                        labeled = re.search(
                            "copyright|first edition|erste auflage|first published|erstauflage|©",
                            value,
                            re.IGNORECASE,
                        )
                        title = (
                            record["normalized"]
                            .get("title", [{}])[0]
                            .get("value", "")
                            .split("!")[0]
                        )
                        title_match = (
                            title
                            and title.casefold() in value[:200].casefold()
                            and len(value) < 1000
                        )
                        if not (
                            marked
                            or (labeled and len(value) < 10000)
                            or title_match
                            or (i < 4 and len(value) < 2500)
                        ):
                            continue
                        images = [relative(entry, ref) for ref in body.images if ref]
                        found.append(evidence(entry, value, "xhtml", images=images))
                        if use_ocr and re.search("title", entry, re.IGNORECASE):
                            for asset in images:
                                if not asset.lower().endswith(
                                    (".jpg", ".png", ".jpeg")
                                ):
                                    continue
                                if archive.getinfo(asset).file_size > 10 * 1024 * 1024:
                                    continue
                                image.write_bytes(archive.read(asset))
                                found.append(
                                    evidence(
                                        asset, ocr(image), "ocr", referencedBy=entry
                                    )
                                )
    return found
