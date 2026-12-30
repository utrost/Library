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
from pypdf.generic import (ArrayObject, DecodedStreamObject, DictionaryObject, IndirectObject,
                           NameObject, NumberObject, StreamObject, TextStringObject)

LIMIT = 2 << 30
GROWTH = 8 << 20
PRISM = "http://prismstandard.org/namespaces/basic/2.0/"
LIBRARY = "https://github.com/utrost/Library/ns/metadata/1/"
EXTRA = {"series": (CALIBRE,"calibre:series"), "subtitle": (LIBRARY,"library:subtitle"), "publication": (PRISM,"prism:publicationName"), "printedIssue": (PRISM,"prism:number"),
         "coverDateEnd": (LIBRARY,"library:coverDateEnd"), "coverDateLabel": (LIBRARY,"library:coverDateLabel"),
         "seriesNumber": (LIBRARY,"library:collectionPosition")}
INFO = {"title": "/Title", "authors": "/Author", "publisher": "/EBX_PUBLISHER"}

class ComparisonReader(io.BufferedReader):
    """Logical bytes supplied to the PDF inspector, including repeated reads."""
    bytes_read = 0

    def read(self, size=-1):
        data = super().read(size)
        self.bytes_read += len(data)
        return data

    def readline(self, size=-1):
        data = super().readline(size)
        self.bytes_read += len(data)
        return data


class ProtectedPdf(ValueError):
    def __init__(self, detail):
        super().__init__("protected_pdf")
        self.detail = detail


def original_digest(stream, size, check_signatures):
    stream.seek(0)
    digest = hashlib.sha256()
    tail = b""
    while size:
        block = stream.read(min(size, 1 << 20))
        if not block:
            raise ValueError("source_changed")
        if check_signatures and b"/ByteRange" in tail + block:
            raise ProtectedPdf("pdf_signature")
        tail = block[-16:]
        digest.update(block)
        size -= len(block)
    return digest.digest()

def form_snapshot(root):
    """Compare both the form reference and dictionary across the appended revision."""
    if "/AcroForm" not in root:
        return None
    data = io.BytesIO()
    ref = root.raw_get("/AcroForm")
    identity = (ref.idnum, ref.generation) if isinstance(ref, IndirectObject) else None
    root["/AcroForm"].write_to_stream(data)
    return identity, data.getvalue()


def check_catalogue_pdf(reader):
    if reader.is_encrypted:
        raise ProtectedPdf("pdf_encrypted")
    if any(key in reader.root_object for key in ("/Perms", "/DSS")):
        raise ProtectedPdf("pdf_permissions")
    if "/AcroForm" not in reader.root_object:
        return
    form = reader.root_object["/AcroForm"]
    if isinstance(form, DictionaryObject) and "/XFA" in form:
        raise ProtectedPdf("pdf_active_form")
    passive_keys = {"/Fields", "/CO", "/DA", "/DR", "/Q", "/NeedAppearances", "/SigFlags"}
    if (not isinstance(form, DictionaryObject) or isinstance(form, StreamObject)
            or set(form) - passive_keys or (form and "/Fields" not in form)):
        raise ProtectedPdf("pdf_unknown_form")
    if "/SigFlags" in form and (not isinstance(form["/SigFlags"], NumberObject) or form["/SigFlags"] != 0):
        raise ProtectedPdf("pdf_signature")
    for key in ("/Fields", "/CO"):
        if key in form:
            if not isinstance(form[key], ArrayObject):
                raise ProtectedPdf("pdf_unknown_form")
            if form[key]:
                raise ProtectedPdf("pdf_active_form")
    # Some producers leave widgets attached to pages even when /Fields is empty.
    for page in reader.pages:
        if "/Annots" not in page:
            continue
        annotations = page["/Annots"]
        if not isinstance(annotations, ArrayObject):
            raise ProtectedPdf("pdf_unknown_form")
        for entry in annotations:
            annotation = entry.get_object()
            if not isinstance(annotation, DictionaryObject) or "/Subtype" not in annotation:
                raise ProtectedPdf("pdf_unknown_form")
            if annotation["/Subtype"] == "/Widget" or "/FT" in annotation:
                raise ProtectedPdf("pdf_active_form")


def append_revision(stream, reader, doc, info_values):
    # Keep object references stable across /Prev trailers. Some readers expose
    # every catalog they encounter if a metadata update allocates a new root.
    root = reader.root_object
    root_ref = reader.trailer.raw_get("/Root")
    objects = {}
    next_id = max(int(reader.trailer["/Size"]), max(reader.xref_objStm, default=0) + 1)
    for generations in (reader.xref, reader.xref_free_entry):
        for entries in generations.values():
            next_id = max(next_id, max(entries, default=0) + 1)

    def stage(original_ref, obj):
        nonlocal next_id
        if isinstance(original_ref, IndirectObject):
            ref = original_ref
        else:
            ref = IndirectObject(next_id, 0, reader)
            next_id += 1
        if ref.idnum in objects or next_id > 1000000:
            raise ValueError("unsupported_pdf")
        objects[ref.idnum] = (ref.generation, obj)
        return ref

    old_meta = root.get("/Metadata")
    meta = DecodedStreamObject()
    if old_meta is not None:
        # Keep unrelated stream attributes. The new stream is uncompressed.
        meta.update({k: v for k, v in old_meta.get_object().items()
                     if k not in ("/Length", "/Filter", "/DecodeParms", "/DL")})
    meta.set_data(doc.toxml(encoding="utf-8"))
    meta.update({NameObject("/Type"): NameObject("/Metadata"), NameObject("/Subtype"): NameObject("/XML")})
    meta_ref = stage(old_meta, meta)
    if not isinstance(old_meta, IndirectObject):
        catalog = DictionaryObject(root)
        catalog[NameObject("/Metadata")] = meta_ref
        stage(root_ref, catalog)

    trailer = DictionaryObject({NameObject("/Root"): root_ref, NameObject("/Prev"): NumberObject(reader._startxref)})
    if "/ID" in reader.trailer:
        trailer[NameObject("/ID")] = reader.trailer.raw_get("/ID")
    old_info = reader.trailer.get("/Info")
    if info_values:
        info = DictionaryObject(old_info.get_object() if old_info is not None else {})
        for key, value in info_values.items():
            if value:
                info[NameObject(key)] = TextStringObject(value)
            else:
                info.pop(key, None)
        trailer[NameObject("/Info")] = stage(old_info, info)
    elif old_info is not None:
        trailer[NameObject("/Info")] = old_info
    trailer[NameObject("/Size")] = NumberObject(next_id)
    stream.seek(0, os.SEEK_END)
    end = stream.tell()
    suffix = io.BytesIO(b"\n")
    suffix.seek(0, os.SEEK_END)
    offsets = {}
    for idx, (generation, obj) in sorted(objects.items()):
        offsets[idx] = (end + suffix.tell(), generation)
        suffix.write(f"{idx} {generation} obj\n".encode())
        obj.write_to_stream(suffix)
        suffix.write(b"\nendobj\n")
    xref = end + suffix.tell()
    suffix.write(b"xref\n0 1\n0000000000 65535 f \n")
    for idx, (offset, generation) in offsets.items():
        suffix.write(f"{idx} 1\n{offset:010d} {generation:05d} n \n".encode())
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


def replace_literal(node, value):
    for part in list(node.childNodes):
        if part.nodeType in (part.TEXT_NODE, part.CDATA_SECTION_NODE):
            node.removeChild(part)
    if value:
        node.appendChild(node.ownerDocument.createTextNode(value))


def review(path, fields, inspect=False, subject_delta=None, subject_policy=None, catalogue_wins=False, sync_info=False):
    with (ComparisonReader(io.FileIO(path, "rb")) if inspect else open(path, "r+b")) as stream:
        size = os.fstat(stream.fileno()).st_size
        if size > LIMIT + GROWTH:
            raise ValueError("file_limit")
        digest = original_digest(stream, size, True)
        reader = PdfReader(stream, strict=True)
        check_catalogue_pdf(reader)
        doc = packet(reader.root_object)
        standard = {k:v for k,v in fields.items() if k not in EXTRA and k not in CLASSIFICATION_KEYS and k not in ("classifications","genres")}
        before, after = update(doc, {"values":standard, "catalogue":True, "catalogueWins":catalogue_wins, "subjectDelta":subject_delta, "subjectPolicy":subject_policy})
        info = reader.metadata or {}
        info_values = {}
        for key, prop in INFO.items():
            if key not in standard:
                continue
            existing = info.get(prop)
            if sync_info:
                if existing is not None:
                    existing = existing.get_object()
                    if not isinstance(existing, str):
                        error = ValueError("complex_metadata")
                        error.field = key
                        raise error
                # The review names a representation that actually needs a change.
                # Either one can already match, including an intentional clear.
                if before[key] == after[key] and str(existing or "") != "; ".join(after[key]):
                    before[key] = [str(existing)] if existing else []
            elif existing and not before[key]:
                before[key] = [str(existing)]
            elif existing and str(existing) != "; ".join(before[key]):
                error = ValueError("complex_metadata")
                error.field = key
                raise error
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
            if key == "series":
                resource = qualified_series_resource(node)
                if resource is not None:
                    # Calibre stores the name in rdf:value alongside the series index.
                    value = find_property([resource], RDF, "value")
                    if any(resource.hasAttributeNS(RDF, attr) for attr in ("about", "nodeID", "resource")):
                        raise ValueError("complex_metadata")
                    if value is None or elements(value) or any(
                        attr.namespaceURI == RDF for attr in value.attributes.values()
                    ):
                        raise ValueError("complex_metadata")
                    current = text(value)
                    before[key] = [current] if current else []
                    after[key] = fields[key]
                    if before[key] != after[key]:
                        replace_literal(value, fields[key][0] if fields[key] else "")
                    continue
            if key == "seriesNumber":
                positions = [node] if node is not None else []
                calibre = find_property(descriptions, CALIBRE, "series_index")
                if calibre is not None:
                    positions.append(calibre)
                    ns, name, node = CALIBRE, "calibre:series_index", calibre
                resources = [
                    resource for desc in descriptions for prop in elements(desc, CALIBRE, "series")
                    if (resource := qualified_series_resource(prop)) is not None
                ]
                if len(resources) > 1:
                    raise ValueError("complex_metadata")
                if resources:
                    qualified = find_property(resources, CALIBRE_SERIES_INDEX, "series_index")
                    if qualified is not None:
                        positions.append(qualified)
                    if node is None:
                        parent = resources[0]
                        ns, name, node = CALIBRE_SERIES_INDEX, "si:series_index", qualified
                if len(positions) > 1:
                    if not catalogue_wins or any(elements(pos) or any(
                        attr.namespaceURI == RDF for attr in pos.attributes.values()
                    ) for pos in positions):
                        raise ValueError("complex_metadata")
                    before[key] = list(dict.fromkeys(text(pos) for pos in positions))
                    after[key] = fields[key]
                    for pos in positions:
                        if not fields[key]:
                            pos.parentNode.removeChild(pos)
                        elif text(pos) != fields[key][0]:
                            replace_literal(pos, fields[key][0])
                    continue
            if node is not None and elements(node):
                raise ValueError("complex_metadata")
            before[key] = [text(node)] if node is not None else []
            after[key] = fields[key]
            if before[key] == fields[key]:
                continue
            if ns == CALIBRE_SERIES_INDEX and node is not None and fields[key]:
                replace_literal(node, fields[key][0])
                continue
            if node is not None:
                node.parentNode.removeChild(node)
            if fields[key]:
                child(parent,ns,name).appendChild(doc.createTextNode(fields[key][0]))
        if before != after and size > LIMIT:
            raise ValueError("file_limit")
        if not inspect and before != after:
            original_form = form_snapshot(reader.root_object)
            append_revision(stream,reader,doc,info_values)
            verify = PdfReader(stream,strict=True)
            if (verify.root_object.raw_get("/Pages").idnum != reader.root_object.raw_get("/Pages").idnum
                or form_snapshot(verify.root_object) != original_form
                or packet(verify.root_object).documentElement.toxml() != doc.documentElement.toxml()
                or any((verify.metadata or {}).get(key, "") != value for key, value in info_values.items())
                or original_digest(stream,size,False) != digest):
                raise ValueError("metadata_roundtrip_failed")
        return {"entry":"Document XMP","before":before,"after":after,"modified":before!=after,
                **({"sourceHash": digest.hex(), "sourceBytes": size, "readerBytes": stream.bytes_read} if inspect else {})}

if __name__ == "__main__":
    resource.setrlimit(resource.RLIMIT_AS,(512<<20,512<<20))
    resource.setrlimit(resource.RLIMIT_FSIZE,(LIMIT+GROWTH,LIMIT+GROWTH))
    resource.setrlimit(resource.RLIMIT_CPU,(240,245))
    signal.alarm(900)
    try:
        patch=json.load(sys.stdin)
        print(json.dumps(review(sys.argv[1],patch["values"],patch.get("inspect",False),patch.get("subjectDelta"),patch.get("subjectPolicy"),patch.get("catalogueWins",False),patch.get("syncInfo",False))))
    except Exception as exc:
        reasons={"complex_metadata","protected_pdf","metadata_roundtrip_failed","source_changed","file_limit","metadata_limit"}
        result = {"error": str(exc) if str(exc) in reasons else "unsupported_pdf"}
        if isinstance(exc, ProtectedPdf) and patch.get("diagnostics"):
            result["detail"] = exc.detail
        if str(exc) == "complex_metadata" and patch.get("diagnostics"):
            field = getattr(exc, "field", None)
            if field is None and len(patch["values"]) == 1:
                field = next(iter(patch["values"]))
            if field in patch["values"]:
                result["field"] = field
        print(json.dumps(result))
        sys.exit(1)
