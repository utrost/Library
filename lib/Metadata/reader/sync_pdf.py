"""Inspect or append a reviewed PDF metadata revision on a PRIVATE staging file."""
import hashlib
import io
import json
import os
import resource
import signal
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from write_pdf import DC, RDF, SORTER, SHAPES, child, elements, find_property, packet, text, update
from document import CALIBRE, CALIBRE_SERIES_INDEX, qualified_series_resource
from pypdf import PdfReader
from pypdf.generic import (DecodedStreamObject, DictionaryObject, IndirectObject, NameObject,
                           NumberObject, TextStringObject)

LIMIT = 2 << 30
GROWTH = 8 << 20
PRISM = "http://prismstandard.org/namespaces/basic/2.0/"
LIBRARY = "https://github.com/utrost/Library/ns/metadata/1/"
EXTRA = {"series": (CALIBRE,"calibre:series"), "subtitle": (LIBRARY,"library:subtitle"), "publication": (PRISM,"prism:publicationName"), "printedIssue": (PRISM,"prism:number"),
         "coverDateEnd": (LIBRARY,"library:coverDateEnd"), "coverDateLabel": (LIBRARY,"library:coverDateLabel"),
         "seriesNumber": (LIBRARY,"library:collectionPosition")}
INFO = {"title": "/Title", "authors": "/Author", "publisher": "/EBX_PUBLISHER"}

def original_digest(stream, size, check_signatures):
    stream.seek(0)
    digest = hashlib.sha256()
    tail = b""
    while size:
        block = stream.read(min(size, 1 << 20))
        if not block:
            raise ValueError("source_changed")
        if check_signatures and b"/ByteRange" in tail + block:
            raise ValueError("protected_pdf")
        tail = block[-16:]
        digest.update(block)
        size -= len(block)
    return digest.digest()

def append_revision(stream, reader, doc, info_values):
    # Reuse the untouched page tree and resources by reference. Serialize only the
    # replacement catalog, XMP and Info objects using pypdf's object encoders.
    root = reader.root_object
    start = int(reader.trailer["/Size"])
    known = max([max(refs, default=0) for gen, refs in reader.xref.items() if gen != 65535]
                + [max(reader.xref_objStm, default=0)])
    if not known < start <= 1000000:
        raise ValueError("unsupported_pdf")
    def ref(offset):
        return IndirectObject(start + offset, 0, reader)
    meta = DecodedStreamObject()
    meta.set_data(doc.toxml(encoding="utf-8"))
    meta.update({NameObject("/Type"): NameObject("/Metadata"), NameObject("/Subtype"): NameObject("/XML")})
    catalog = DictionaryObject(root)
    catalog[NameObject("/Metadata")] = ref(0)
    objects = [meta, catalog]
    trailer = DictionaryObject({NameObject("/Root"): ref(1), NameObject("/Prev"): NumberObject(reader._startxref)})
    if "/ID" in reader.trailer:
        trailer[NameObject("/ID")] = reader.trailer.raw_get("/ID")
    if "/Info" in reader.trailer or info_values:
        info = DictionaryObject(reader.trailer.get("/Info").get_object() if "/Info" in reader.trailer else {})
        for key, value in info_values.items():
            if value:
                info[NameObject(key)] = TextStringObject(value)
            else:
                info.pop(key, None)
        trailer[NameObject("/Info")] = ref(2)
        objects.append(info)
    trailer[NameObject("/Size")] = NumberObject(start+len(objects))
    stream.seek(0, os.SEEK_END)
    end = stream.tell()
    suffix = io.BytesIO(b"\n")
    suffix.seek(0, os.SEEK_END)
    offsets = []
    for idx, obj in enumerate(objects, start):
        offsets.append(end+suffix.tell())
        suffix.write(f"{idx} 0 obj\n".encode())
        obj.write_to_stream(suffix)
        suffix.write(b"\nendobj\n")
    xref = end+suffix.tell()
    suffix.write(f"xref\n0 1\n0000000000 65535 f \n{start} {len(objects)}\n".encode())
    for offset in offsets:
        suffix.write(f"{offset:010d} 00000 n \n".encode())
    suffix.write(b"trailer\n")
    trailer.write_to_stream(suffix)
    suffix.write(f"\nstartxref\n{xref}\n%%EOF\n".encode())
    if suffix.tell() > GROWTH:
        raise ValueError("metadata_limit")
    stream.write(suffix.getbuffer())
    stream.flush()

CLASSIFICATION_KEYS = {"DDC": "dewey_decimal_class", "LCC": "lc_classifications"}


def update_classifications(doc, descriptions, values, genres=False, scheme=None):
    prop = find_property(descriptions, SORTER, "bibliography")
    if prop is not None and elements(prop):
        raise ValueError("complex_metadata")
    data = json.loads(text(prop)) if prop is not None else {}
    if not isinstance(data, dict):
        raise ValueError("complex_metadata")
    if genres or scheme is not None:
        key = "genre" if genres else CLASSIFICATION_KEYS[scheme]
        old = data.get(key, [])
        if not isinstance(old, list) or not all(isinstance(v, str) for v in old):
            raise ValueError("complex_metadata")
        before = sorted(old)
        data[key] = sorted(values)
    else:
        desired = {key: [] for key in CLASSIFICATION_KEYS}
        for value in values:
            label, sep, code = value.partition(":")
            if not sep or label not in desired or not code.strip():
                raise ValueError("complex_metadata")
            desired[label].append(code.strip())
        before = []
        for label, key in CLASSIFICATION_KEYS.items():
            old = data.get(key, [])
            if not isinstance(old, list) or not all(isinstance(v, str) for v in old):
                raise ValueError("complex_metadata")
            before.extend(f"{label}: {v}" for v in old)
            if old != desired[label]:
                data[key] = desired[label]
    if sorted(before) != sorted(values):
        if prop is None:
            prop = child(descriptions[0], SORTER, "ebooksorter:bibliography")
        while prop.firstChild:
            prop.removeChild(prop.firstChild)
        prop.appendChild(doc.createTextNode(json.dumps(data, ensure_ascii=False)))
    return sorted(before), sorted(values)


def review(path, fields, inspect=False, subject_delta=None, subject_policy=None):
    with open(path, "rb" if inspect else "r+b") as stream:
        size = os.fstat(stream.fileno()).st_size
        if size > LIMIT + GROWTH:
            raise ValueError("file_limit")
        digest = original_digest(stream, size, True)
        reader = PdfReader(stream, strict=True)
        if reader.is_encrypted or any(k in reader.root_object for k in ("/Perms","/AcroForm","/DSS")):
            raise ValueError("protected_pdf")
        doc = packet(reader.root_object)
        standard = {k:v for k,v in fields.items() if k not in EXTRA and k not in CLASSIFICATION_KEYS and k not in ("classifications","genres")}
        before, after = update(doc, {"values":standard, "catalogue":True, "subjectDelta":subject_delta, "subjectPolicy":subject_policy})
        info = reader.metadata or {}
        info_values = {}
        for key, prop in INFO.items():
            if key not in standard:
                continue
            existing = info.get(prop)
            if existing and not before[key]:
                before[key] = [str(existing)]
            elif existing and str(existing) != "; ".join(before[key]):
                raise ValueError("complex_metadata")
            info_values[prop] = "; ".join(after[key])
        descriptions = elements(doc.getElementsByTagNameNS(RDF,"RDF")[0],RDF,"Description")
        if "classifications" in fields:
            before["classifications"], after["classifications"] = update_classifications(doc, descriptions, fields["classifications"])
        for scheme in CLASSIFICATION_KEYS:
            if scheme in fields:
                before[scheme], after[scheme] = update_classifications(doc, descriptions, fields[scheme], scheme=scheme)
        if "genres" in fields:
            before["genres"], after["genres"] = update_classifications(doc, descriptions, fields["genres"], True)
        for key, (ns, name) in EXTRA.items():
            if key not in fields:
                continue
            node = find_property(descriptions,ns,name.split(":")[1])
            parent = descriptions[0]
            if key == "seriesNumber":
                calibre = find_property(descriptions, CALIBRE, "series_index")
                if calibre is not None:
                    if node is not None:
                        raise ValueError("complex_metadata")
                    ns, name, node = CALIBRE, "calibre:series_index", calibre
                resources = [
                    resource for desc in descriptions for prop in elements(desc, CALIBRE, "series")
                    if (resource := qualified_series_resource(prop)) is not None
                ]
                if len(resources) > 1:
                    raise ValueError("complex_metadata")
                if resources:
                    qualified = find_property(resources, CALIBRE_SERIES_INDEX, "series_index")
                    if qualified is not None and node is not None:
                        raise ValueError("complex_metadata")
                    if node is None:
                        parent = resources[0]
                        ns, name, node = CALIBRE_SERIES_INDEX, "si:series_index", qualified
            if node is not None and elements(node):
                raise ValueError("complex_metadata")
            before[key] = [text(node)] if node is not None else []
            after[key] = fields[key]
            if before[key] == fields[key]:
                continue
            if ns == CALIBRE_SERIES_INDEX and node is not None and fields[key]:
                for child_node in list(node.childNodes):
                    if child_node.nodeType in (child_node.TEXT_NODE, child_node.CDATA_SECTION_NODE):
                        node.removeChild(child_node)
                node.appendChild(doc.createTextNode(fields[key][0]))
                continue
            if node is not None:
                node.parentNode.removeChild(node)
            if fields[key]:
                child(parent,ns,name).appendChild(doc.createTextNode(fields[key][0]))
        if before != after and size > LIMIT:
            raise ValueError("file_limit")
        if not inspect and before != after:
            append_revision(stream,reader,doc,info_values)
            verify = PdfReader(stream,strict=True)
            if (verify.root_object.raw_get("/Pages").idnum != reader.root_object.raw_get("/Pages").idnum
                or packet(verify.root_object).documentElement.toxml() != doc.documentElement.toxml()
                or original_digest(stream,size,False) != digest):
                raise ValueError("metadata_roundtrip_failed")
        return {"entry":"Document XMP","before":before,"after":after,"modified":before!=after}

if __name__ == "__main__":
    resource.setrlimit(resource.RLIMIT_AS,(512<<20,512<<20))
    resource.setrlimit(resource.RLIMIT_FSIZE,(LIMIT+GROWTH,LIMIT+GROWTH))
    resource.setrlimit(resource.RLIMIT_CPU,(240,245))
    signal.alarm(900)
    try:
        patch=json.load(sys.stdin)
        print(json.dumps(review(sys.argv[1],patch["values"],patch.get("inspect",False),patch.get("subjectDelta"),patch.get("subjectPolicy"))))
    except Exception as exc:
        reasons={"complex_metadata","protected_pdf","metadata_roundtrip_failed","source_changed","file_limit","metadata_limit"}
        print(json.dumps({"error":str(exc) if str(exc) in reasons else "unsupported_pdf"}))
        sys.exit(1)
