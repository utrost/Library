"""Apply a reviewed provider patch to a private staging copy of a PDF."""
import json
import os
from pathlib import Path
import resource
import sys
import tempfile

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
sys.path.insert(0, str(HERE / "pypdf-7.2.0-py3-none-any.whl"))
from document import DC, RDF, SORTER, XML, elements, text, xml
from pypdf import PdfReader, PdfWriter
from pypdf.generic import DecodedStreamObject, NameObject

SHAPES = {"authors": ("creator", "Seq"), "description": ("description", "Alt"), "title": ("title", "Alt"), "publisher": ("publisher", "Bag"),
          "language": ("language", "Bag"), "publicationDate": ("date", "Seq"),
          "subjects": ("subject", "Bag"), "identifiers": ("identifier", "Bag")}
EMPTY = f'<rdf:RDF xmlns:rdf="{RDF}"><rdf:Description rdf:about=""/></rdf:RDF>'.encode()


def packet(root):
    stream = root.get("/Metadata")
    return xml(stream.get_object().get_data() if stream is not None else EMPTY)


def child(parent, ns, name):
    node = parent.ownerDocument.createElementNS(ns, name)
    node.setAttribute("xmlns:" + name.split(":")[0], ns)
    parent.appendChild(node)
    return node


def find_property(descriptions, ns, name):
    found = []
    for desc in descriptions:
        if desc.hasAttributeNS(ns, name):
            raise ValueError("complex_metadata")
        found.extend(elements(desc, ns, name))
    if len(found) > 1:
        raise ValueError("complex_metadata")
    return found[0] if found else None


SUBJECT_NS = "https://github.com/utrost/Library/ns/metadata/1/"


def project_subjects(descriptions, existing, direct, policy, fallback):
    marker = find_property(descriptions, SUBJECT_NS, "inheritedSubjects")
    if marker is None and not policy["parents"] and not policy.get("refresh"):
        return fallback, [], []
    if marker is not None and elements(marker):
        raise ValueError("complex_metadata")
    old = json.loads(text(marker)) if marker is not None else []
    if not isinstance(old, list) or not all(isinstance(s, str) and s for s in old):
        raise ValueError("complex_metadata")
    remove = {s.lower() for s in old + policy["remove"]}
    values = {}
    for value in existing:
        if value.lower() not in remove:
            values.setdefault(value.lower(), value)
    for value in direct:
        values.setdefault(value.lower(), value)
    owned = []
    for value in policy["parents"]:
        if value.lower() not in values:
            values[value.lower()] = value
            owned.append(value)
    if old != owned:
        if not owned:
            marker.parentNode.removeChild(marker)
        else:
            if marker is None:
                marker = child(descriptions[0], SUBJECT_NS, "library:inheritedSubjects")
            while marker.firstChild:
                marker.removeChild(marker.firstChild)
            marker.appendChild(marker.ownerDocument.createTextNode(json.dumps(owned, ensure_ascii=False)))
    return list(values.values()), old, owned


def update(doc, patch):
    roots = doc.getElementsByTagNameNS(RDF, "RDF")
    if len(roots) != 1:
        raise ValueError("complex_metadata")
    desc = elements(roots[0], RDF, "Description")
    if not desc:
        desc = [child(roots[0], RDF, "rdf:Description")]
    # Preserve descriptions of other resources, refusing to target their properties.
    if any(d.getAttributeNS(RDF, "about") for d in desc):
        raise ValueError("complex_metadata")
    before, after = {}, {}
    for key, values in patch["values"].items():
        try:
            local, kind = SHAPES[key]
            prop = find_property(desc, DC, local)
            if prop is None:
                prop = child(desc[0], DC, "dc:" + local)
                container = child(prop, RDF, "rdf:" + kind)
            else:
                containers = elements(prop)
                if len(containers) != 1 or containers != elements(prop, RDF, kind):
                    raise ValueError("complex_metadata")
                container = containers[0]
            items = elements(container)
            if items != elements(container, RDF, "li") or any(elements(li) for li in items):
                raise ValueError("complex_metadata")
            if kind == "Alt":
                items = [li for li in items if li.getAttributeNS(XML, "lang") == "x-default"]
                if len(items) > 1:
                    raise ValueError("complex_metadata")
            before[key] = [text(li) for li in items]
            if key == "subjects" and patch.get("subjectDelta") is not None:
                delta = patch["subjectDelta"]
                removed = {s.lower() for s in delta["remove"]}
                values = [s for s in before[key] if s.lower() not in removed]
                add = delta["add"] if not delta.get("requireRemoved") or len(values) < len(before[key]) else []
                for label in add:
                    if label.lower() not in {s.lower() for s in values}:
                        values.append(label)
            if key == "subjects" and patch.get("subjectPolicy") is not None:
                delta = patch.get("subjectDelta") or {}
                matched = {s.lower() for s in before[key]}.intersection(s.lower() for s in delta.get("remove", []))
                if not delta.get("requireRemoved") or matched:
                    values, old, owned = project_subjects(desc, [] if patch.get("catalogueWins") else before[key], patch["values"][key], patch["subjectPolicy"], values)
                    if old or owned:
                        before["inheritedSubjects"], after["inheritedSubjects"] = old, owned
            if key == "identifiers":
                retained = before[key]
                if patch.get("catalogueWins"):
                    retained = [v for v in retained if v.partition(":")[0].upper() not in {"ISBN","ISSN","ASIN","GGKEY"} or v in values]
                values = retained + [v for v in values if v not in retained]
            for index, value in enumerate(values):
                existing = index < len(items)
                li = items[index] if existing else child(container, RDF, "rdf:li")
                if existing and text(li) == value:
                    continue
                if existing and any(a.namespaceURI != "http://www.w3.org/2000/xmlns/" and
                                    (kind != "Alt" or a.namespaceURI != XML or a.localName != "lang") for a in li.attributes.values()):
                    raise ValueError("complex_metadata")
                while li.firstChild:
                    li.removeChild(li.firstChild)
                if kind == "Alt":
                    li.setAttributeNS(XML, "xml:lang", "x-default")
                li.appendChild(doc.createTextNode(value))
            for li in items[len(values):]:
                if any(a.namespaceURI != "http://www.w3.org/2000/xmlns/" and (kind != "Alt" or a.namespaceURI != XML or a.localName != "lang") for a in li.attributes.values()):
                    raise ValueError("complex_metadata")
                container.removeChild(li)
            after[key] = values
        except ValueError as exc:
            if str(exc) == "complex_metadata":
                exc.field = key
            raise
    if patch.get("catalogue"):
        return before, after
    bib = find_property(desc, SORTER, "bibliography")
    if bib is None:
        bib = child(desc[0], SORTER, "ebooksorter:bibliography")
        data = {}
    else:
        if elements(bib):
            raise ValueError("complex_metadata")
        try:
            data = json.loads(text(bib))
        except ValueError as exc:
            raise ValueError("complex_metadata") from exc
    if not isinstance(data, dict):
        raise ValueError("complex_metadata")
    for key, additions in patch["classifications"].items():
        old = data.setdefault(key, [])
        if not isinstance(old, list) or not all(isinstance(v, str) for v in old):
            raise ValueError("complex_metadata")
        before[key] = list(old)
        old.extend(v for v in additions if v not in old)
        after[key] = old
    records = data.setdefault("provider_records", [])
    if not isinstance(records, list):
        raise ValueError("complex_metadata")
    before["provider_records"] = [json.dumps(record, ensure_ascii=False) for record in records]
    for record in [patch["record"], *patch.get("additionalRecords", [])]:
        if record not in records:
            records.append(record)
    after["provider_records"] = [json.dumps(record, ensure_ascii=False) for record in records]
    while bib.firstChild:
        bib.removeChild(bib.firstChild)
    bib.appendChild(doc.createTextNode(json.dumps(data, ensure_ascii=False)))
    return before, after


def write(path, patch):
    reader = PdfReader(path, strict=True)
    if reader.is_encrypted:
        raise ValueError("protected_pdf")
    root = reader.root_object
    # Decline interactive forms as even an unsigned form can hold a signature field.
    if any(key in root for key in ("/Perms", "/AcroForm", "/DSS")):
        raise ValueError("protected_pdf")
    # A previous revision can retain a signature after its form was removed.
    with open(path, "rb") as source:
        tail = b""
        while block := source.read(1048576):
            if b"/ByteRange" in tail + block:
                raise ValueError("protected_pdf")
            tail = block[-10:]
    doc = packet(root)
    before, after = update(doc, patch)
    info = reader.metadata or {}
    if "title" in before and before["title"] and info.get("/Title") not in (None, before["title"][0]):
        raise ValueError("complex_metadata")
    if patch.get("inspect"):
        return {"entry": "Document XMP", "before": before, "after": after, "modified": before != after}
    writer = PdfWriter(path, incremental=True, strict=True)
    # pypdf can omit the previous cross-reference stream from its cloned
    # object list. Reserve its number before allocating another object.
    size = int(reader.trailer["/Size"])
    if size > 1_000_000:
        raise ValueError("unsupported_pdf")
    writer._objects.extend([None] * max(0, size - 1 - len(writer._objects)))
    stream = DecodedStreamObject()
    stream.set_data(doc.toxml(encoding="utf-8"))
    stream[NameObject("/Type")] = NameObject("/Metadata")
    stream[NameObject("/Subtype")] = NameObject("/XML")
    writer.root_object[NameObject("/Metadata")] = writer._add_object(stream)
    if "title" in after:
        writer.add_metadata({"/Title": after["title"][0]})
    # pypdf 7.2 emits /Info in an incremental trailer only when it writes
    # the dictionary. Poppler uses the newest trailer for document Info.
    # Mark the existing object dirty without rebuilding or normalizing it.
    if writer._info is not None:
        index = writer._info.indirect_reference.idnum - 1
        if index < len(writer._original_hash):
            writer._original_hash[index] = None
    with tempfile.NamedTemporaryFile(dir=Path(path).parent, delete=False) as tmp:
        target = tmp.name
    try:
        writer.write(target)
        verify = PdfReader(target, strict=True)
        if len(verify.pages) != len(reader.pages) or packet(verify.root_object).documentElement.toxml() != doc.documentElement.toxml():
            raise ValueError("metadata_roundtrip_failed")
        if "title" in after and verify.metadata.title != after["title"][0]:
            raise ValueError("metadata_roundtrip_failed")
        # Incremental output must retain the entire input byte-for-byte.
        with open(path,"rb") as src, open(target,"rb") as dst:
            while block := src.read(1048576):
                if dst.read(len(block)) != block:
                    raise ValueError("content_changed")
        os.replace(target,path)
    finally:
        if os.path.exists(target):
            os.unlink(target)
    return {"entry":"Document XMP","before":before,"after":after,"modified":True}


if __name__ == "__main__":
    resource.setrlimit(resource.RLIMIT_CPU, (15, 16))
    resource.setrlimit(resource.RLIMIT_AS, (512 << 20, 512 << 20))
    resource.setrlimit(resource.RLIMIT_FSIZE, (128 << 20, 128 << 20))
    import signal
    signal.alarm(25)
    try:
        print(json.dumps(write(sys.argv[1], json.load(sys.stdin))))
    except Exception as exc:
        reason = str(exc)
        print(json.dumps({"error":reason if reason in {"protected_pdf","complex_metadata","metadata_roundtrip_failed","content_changed"} else "unsupported_pdf"}))
        sys.exit(1)
