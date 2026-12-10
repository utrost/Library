"""Inspect text usability locally. The receipt is bounded and contains no page images."""
import hashlib
import json
import re
import resource
import sys
import unicodedata
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE / "pypdf-7.2.0-py3-none-any.whl"))
sys.path.insert(0, str(HERE))
from pypdf import PdfReader
from document import extract


def sample_pages(count):
    return sorted({round((count - 1) * index / 8) for index in range(9)})


def classify(text, image):
    compact = "".join(text.split())
    bad = sum(c == "\ufffd" or unicodedata.category(c) in {"Co", "Cc"} for c in compact)
    if bad >= 2 and bad * 20 >= len(compact) or re.search(r"(?:\(cid:\d+\)\s*){3}", text):
        return "damaged"
    if len(compact) >= 30 and sum(c.isalpha() for c in compact) >= 15:
        return "readable"
    return "image" if image and len(compact) < 12 else "sparse"


def printed_lines(obj):
    """Look for several narrow, word-like ink bands in a substantial raster."""
    width, height = int(obj.get("/Width", 0)), int(obj.get("/Height", 0))
    channels = {"/DeviceRGB": 3, "/DeviceGray": 1}.get(str(obj.get("/ColorSpace")))
    if not channels or obj.get("/BitsPerComponent") != 8 or min(width,height)<128 or width*height>16_000_000:
        return False
    data = obj.get_data()
    if len(data) != width*height*channels:
        # Common JPEG scans need a decoder when Pillow is available.
        try:
            from io import BytesIO
            from PIL import Image
            with Image.open(BytesIO(data)) as decoded:
                if decoded.size != (width,height):
                    return False
                decoded.thumbnail((900,1200))
                gray=decoded.convert("L")
                width,height=gray.size
                data=gray.tobytes()
                channels=1
        except (ImportError, OSError, ValueError):
            return False
    bands=0
    run=0
    step=max(1,width//700)
    for y in range(0,height,max(1,height//1000)):
        start=y*width*channels
        row=data[start:start+width*channels:step*channels]
        ink=sum(pixel<125 for pixel in row)
        edges=sum((a<125)!=(b<125) for a,b in zip(row,row[1:]))
        line=len(row)*.012 < ink < len(row)*.75 and edges>=12
        if line:
            run+=1
        else:
            if 1<=run<=40:
                bands+=1
            run=0
        if bands>=3:
            return True
    return False


def quality(rows):
    kinds = [row["reason"] for row in rows]
    if "readable" in kinds:
        return "needs_review" if {"damaged", "image", "scan"}.intersection(kinds) else "looks_usable"
    if "damaged" in kinds or "scan" in kinds:
        return "needs_ocr"
    # Images alone could be a photograph album. Require human review.
    return "needs_review"


def digest(value):
    return hashlib.sha256(json.dumps(value, ensure_ascii=False, sort_keys=True).encode()).hexdigest()


def inspect(path, detailed=False, pages=None):
    with open(path, "rb") as stream:
        reader = PdfReader(stream, strict=False)
        if reader.is_encrypted:
            raise ValueError("encrypted_pdf")
        count = len(reader.pages)
        if count < 1:
            raise ValueError("empty_pdf")
        rows = []
        for i in sample_pages(count) if pages is None else pages:
            if i >= count:
                continue
            page = reader.pages[i]
            content = page.extract_text() or ""
            resources = page.get("/Resources", {})
            xobjs = resources.get_object().get("/XObject", {}) if resources else {}
            image = any(v.get_object().get("/Subtype") == "/Image" for v in xobjs.get_object().values()) if xobjs else False
            reason=classify(content,image)
            if reason=="image" and any(printed_lines(v.get_object()) for v in xobjs.get_object().values() if v.get_object().get("/Subtype")=="/Image"):
                reason="scan"
            rows.append({"page": i + 1, "reason": reason,
                         "snippet": " ".join(content.split())[:180]})
        result = {"quality": quality(rows), "pages": count, "samples": rows}
        if detailed:
            protected = any(k in reader.root_object for k in ("/Perms", "/AcroForm", "/DSS"))
            stream.seek(0)
            tail = b""
            while block := stream.read(1024 * 1024):
                if b"/ByteRange" in tail + block:
                    protected = True
                    break
                tail = block[-10:]
            evidence = extract(path, "pdf", inspect_pages=False)
            groups = {}
            examples = {}
            for row in evidence["occurrences"]:
                key = row["source"]["kind"] + " " + row["field"]
                value = row["value"]
                groups.setdefault(key, []).append(value)
                if row["field"] == "{urn:ebook-sorter:metadata:}bibliography" and isinstance(value, str):
                    try:
                        bibliography = json.loads(value)
                    except ValueError:
                        bibliography = None
                    if isinstance(bibliography, dict):
                        for prop, label in (("dewey_decimal_class", "Dewey"), ("lc_classifications", "Library of Congress")):
                            if prop in bibliography:
                                groups.setdefault(label, []).append(bibliography[prop])
                                examples[label] = json.dumps(bibliography[prop], ensure_ascii=False)[:180]
                if row["field"] == "{http://purl.org/dc/elements/1.1/}identifier":
                    examples[key] = json.dumps(value, ensure_ascii=False)[:180]
            fingerprints = {key: digest(values) for key, values in groups.items()}
            def outlines(entries):
                return [outlines(e) if isinstance(e, list) else [e.title, reader.get_destination_page_number(e)] for e in entries]
            if reader.outline:
                fingerprints["Bookmarks"] = digest(outlines(reader.outline))
            annotations = []
            for n, page in enumerate(reader.pages):
                for ref in page.get("/Annots", []):
                    obj = ref.get_object()
                    annotations.append([n, *[str(obj.get(key, "")) for key in ("/Subtype", "/Rect", "/Contents", "/T", "/QuadPoints")]])
            if annotations:
                fingerprints["Annotations"] = digest(annotations)
            result.update(fields=fingerprints, examples=examples, incomplete=bool(evidence["errors"]), protected=protected)
        return result


if __name__ == "__main__":
    resource.setrlimit(resource.RLIMIT_AS, (384 * 1024**2,) * 2)
    resource.setrlimit(resource.RLIMIT_CPU, (18, 18))
    try:
        pages = [int(p)-1 for p in sys.argv[3].split(",")] if len(sys.argv)>3 else None
        print(json.dumps(inspect(Path(sys.argv[1]), sys.argv[2]=="review", pages)))
    except Exception as error:
        print(json.dumps({"error": "encrypted_pdf" if str(error)=="encrypted_pdf" else "pdf_unreadable"}))
