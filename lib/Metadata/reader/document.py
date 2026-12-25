"""Read document-level evidence, then derive catalogue values. All processing is local."""

import argparse
from datetime import date
import hashlib
import json
import posixpath
import re
import sys
import zipfile
from pathlib import Path
from urllib.parse import unquote, urlsplit
from xml.dom import Node, minidom
from xml.parsers import expat

HERE = Path(__file__).resolve().parent
DC = "http://purl.org/dc/elements/1.1/"
OPF = "http://www.idpf.org/2007/opf"
CONTAINER = "urn:oasis:names:tc:opendocument:xmlns:container"
NCX = "http://www.daisy.org/z3986/2005/ncx/"
RDF = "http://www.w3.org/1999/02/22-rdf-syntax-ns#"
XML = "http://www.w3.org/XML/1998/namespace"
SORTER = "urn:ebook-sorter:metadata:"
CALIBRE = "http://calibre-ebook.com/xmp-namespace"
CALIBRE_SERIES_INDEX = "http://calibre-ebook.com/xmp-namespace-series-index"
MAX_XML = 4 * 1024 * 1024


def expanded(node):
    return (
        f"{{{node.namespaceURI}}}{node.localName}"
        if node.namespaceURI
        else node.nodeName
    )


def attrs(node):
    return {expanded(a): a.value for a in node.attributes.values()}


def elements(node, ns=None, name=None):
    return [
        child
        for child in node.childNodes
        if child.nodeType == Node.ELEMENT_NODE
        and (ns is None or child.namespaceURI == ns)
        and (name is None or child.localName == name)
    ]


def text(node):
    return "".join(
        c.data if c.nodeType in (Node.CDATA_SECTION_NODE, Node.TEXT_NODE) else text(c)
        for c in node.childNodes
        if c.nodeType != Node.COMMENT_NODE
    )


def xml(data):
    if len(data) > MAX_XML:
        raise ValueError("metadata XML exceeds size limit")

    def reject(*args):
        raise ValueError("entity declarations are unsupported")

    # NCX documents may legitimately declare an external DTD. Never fetch it.
    check = expat.ParserCreate()
    check.EntityDeclHandler = reject
    check.Parse(data, True)
    return minidom.parseString(data)


def member(archive, path):
    info = archive.getinfo(path)
    if info.file_size > MAX_XML:
        raise ValueError("metadata member exceeds size limit")
    return archive.read(info)


def relative(package, href):
    uri = urlsplit(href)
    path = unquote(uri.path)
    if uri.scheme or uri.netloc or path.startswith("/") or "\\" in path:
        raise ValueError("external archive reference")
    path = posixpath.normpath(posixpath.join(posixpath.dirname(package), path))
    if path == ".." or path.startswith("../"):
        raise ValueError("path outside archive")
    return path


def add(record, source, field, value, **context):
    row = dict(
        index=len(record["occurrences"]),
        source=source,
        field=field,
        value=value,
        **context,
    )
    record["occurrences"].append(row)
    return row


def decode_custom(row):
    value = row["value"]
    try:
        row["json"] = json.loads(value)
    except (ValueError, RecursionError):
        row["parseError"] = "Invalid embedded JSON"


def epub(record, path):
    with zipfile.ZipFile(path) as archive:
        root = xml(member(archive, "META-INF/container.xml")).documentElement
        if (root.namespaceURI, root.localName) != (CONTAINER, "container"):
            raise ValueError("unexpected container document")
        record["packages"] = []
        if "mimetype" in archive.NameToInfo:
            record["mimetype"] = member(archive, "mimetype").decode("ascii")
        display = "META-INF/com.apple.ibooks.display-options.xml"
        if display in archive.NameToInfo:
            record["displayOptions"] = {
                "path": display,
                "xml": member(archive, display).decode("utf-8"),
            }
        for roots in elements(root, CONTAINER, "rootfiles"):
            for ref in elements(roots, CONTAINER, "rootfile"):
                package = relative("", ref.getAttribute("full-path"))
                node = xml(member(archive, package)).documentElement
                if (node.namespaceURI, node.localName) != (OPF, "package"):
                    raise ValueError("unexpected package root")
                pkg = {
                    "path": package,
                    "attributes": attrs(node),
                    "rootfile": attrs(ref),
                    "covers": [],
                    "spine": [],
                }
                record["packages"].append(pkg)
                metadata = elements(node, OPF, "metadata")[0]
                pkg["metadataXml"] = metadata.toxml()
                ids = {
                    el.getAttribute("id"): {
                        "field": expanded(el),
                        "id": el.getAttribute("id"),
                    }
                    for el in node.getElementsByTagName("*")
                    if el.hasAttribute("id")
                }
                meta_rows = []
                for order, el in enumerate(elements(metadata)):
                    a = attrs(el)
                    key = (
                        (a.get("name") or a.get("property"))
                        if (el.namespaceURI, el.localName) == (OPF, "meta")
                        else None
                    )
                    value = (
                        a["content"]
                        if key is not None and "name" in a and "content" in a
                        else text(el)
                    )
                    row = add(
                        record, package, expanded(el), value, order=order, attributes=a
                    )
                    meta_rows.append(row)
                    if "id" in a:
                        ids[a["id"]]["occurrence"] = row["index"]
                    if key is not None:
                        row["key"] = key
                        if key in (
                            "ebooksorter:bibliography",
                            "calibre:author_link_map",
                            "calibre:user_metadata",
                        ) or key.startswith("calibre:user_metadata:"):
                            decode_custom(row)
                for row in meta_rows:
                    refines = row["attributes"].get("refines")
                    if refines is not None:
                        row["target"] = (
                            ids.get(refines[1:]) if refines.startswith("#") else None
                        )
                pkg["primaryIdentifier"] = ids.get(
                    node.getAttribute("unique-identifier")
                )
                for row in meta_rows:
                    target = row.get("target")
                    if target and "occurrence" in target:
                        record["occurrences"][target["occurrence"]].setdefault(
                            "refinements", []
                        ).append(row["index"])
                by_id = {}
                manifest_items = {}
                for manifest in elements(node, OPF, "manifest"):
                    for item in elements(manifest, OPF, "item"):
                        a = attrs(item)
                        try:
                            entry = relative(package, a["href"])
                        except (ValueError, KeyError):
                            continue
                        by_id[a.get("id")] = entry
                        manifest_items[a.get("id")] = a
                        if "cover-image" in a.get("properties", "").split():
                            pkg["covers"].append(
                                {
                                    "method": "manifest",
                                    "item": a,
                                    "path": entry,
                                    "present": entry in archive.NameToInfo,
                                }
                            )
                for row in meta_rows:
                    if row.get("key") == "cover":
                        entry = by_id.get(row["value"])
                        row["target"] = ids.get(row["value"])
                        pkg["covers"].append(
                            {
                                "method": "meta",
                                "item": manifest_items.get(row["value"]),
                                "path": entry,
                                "present": entry in archive.NameToInfo,
                            }
                        )
                for spine in elements(node, OPF, "spine"):
                    pkg["spine"].extend(
                        by_id[x.getAttribute("idref")]
                        for x in elements(spine, OPF, "itemref")
                        if x.getAttribute("idref") in by_id
                    )
                    nav = by_id.get(spine.getAttribute("toc"))
                    if nav:
                        pkg["ncx"] = nav
                        try:
                            read_ncx(record, archive, nav)
                        except (ValueError, KeyError, expat.ExpatError) as err:
                            record["errors"].append({"source": nav, "error": str(err)})


def read_ncx(record, archive, path):
    root = xml(member(archive, path)).documentElement
    order = 0
    for parent in elements(root, NCX):
        if parent.localName not in ("head", "docTitle", "docAuthor"):
            continue
        for child in elements(
            parent, NCX, "meta" if parent.localName == "head" else "text"
        ):
            a = attrs(child)
            add(
                record,
                path,
                expanded(child),
                a.get("content", text(child)),
                attributes=a,
                parent=parent.localName,
                order=order,
                key=a.get("name"),
            )
            order += 1


def qualified_series_resource(series):
    if series is None or (series.namespaceURI, series.localName) != (CALIBRE, "series"):
        return None
    if series.getAttributeNS(RDF, "parseType") == "Resource":
        return series
    children = elements(series)
    if len(children) == 1 and (children[0].namespaceURI, children[0].localName) == (RDF, "Description"):
        return children[0]
    return None


def xmp(record, data, source):
    dom = xml(data)
    for packet in dom.getElementsByTagNameNS(RDF, "RDF"):
        for di, desc in enumerate(elements(packet, RDF, "Description")):
            for a in desc.attributes.values():
                if a.namespaceURI not in ("http://www.w3.org/2000/xmlns/", RDF, XML):
                    add(
                        record,
                        source,
                        expanded(a),
                        a.value,
                        description=di,
                        serialization="attribute",
                        descriptionAttributes=attrs(desc),
                        spelling=a.name,
                    )
            for order, el in enumerate(elements(desc)):
                nested = elements(el)
                context = {
                    "description": di,
                    "order": order,
                    "attributes": attrs(el),
                    "descriptionAttributes": attrs(desc),
                    "spelling": el.tagName,
                }
                resource = qualified_series_resource(el)
                if resource is not None:
                    names = elements(resource, RDF, "value")
                    value = text(names[0]) if len(names) == 1 and not elements(names[0]) else None
                    context["seriesIndices"] = [
                        text(index) for index in elements(resource, CALIBRE_SERIES_INDEX, "series_index")
                        if not elements(index)
                    ]
                elif (
                    len(nested) == 1
                    and nested[0].namespaceURI == RDF
                    and nested[0].localName in ("Bag", "Alt", "Seq")
                ):
                    rows = []
                    for item in elements(nested[0], RDF, "li"):
                        entry = {"value": text(item), "qualifiers": attrs(item)}
                        if elements(item):
                            entry["xml"] = item.toxml()
                        rows.append(entry)
                    value = {"kind": nested[0].localName, "items": rows}
                else:
                    value = text(el)
                row = add(record, source, expanded(el), value, **context)
                # Retain original qualified structure, including RDF shapes beyond the common collections.
                row["xml"] = el.toxml()
                if (el.namespaceURI, el.localName) == (SORTER, "bibliography"):
                    decode_custom(row)
    return dom


def pdf(record, path, inspect_pages):
    sys.path.insert(0, str(HERE / "pypdf-7.2.0-py3-none-any.whl"))
    from pypdf import PdfReader
    from pypdf.generic import ByteStringObject, IndirectObject, NullObject

    def location(ref, fallback):
        return (
            f"{ref.idnum} {ref.generation} R"
            if isinstance(ref, IndirectObject)
            else fallback
        )

    with open(path, "rb") as stream:
        reader = PdfReader(stream, strict=False)
        trailer = reader.trailer
        record["pdfVersion"] = reader.pdf_header
        try:
            record["trailerIds"] = [
                s.original_bytes.hex() for s in trailer.get("/ID", [])
            ]
        except (AttributeError, TypeError, ValueError):
            record["errors"].append(
                {"source": "trailer/ID", "error": "Invalid file identifier"}
            )
        for kind in ("info", "xmp", "pages"):
            try:
                if kind == "info" and "/Info" in trailer:
                    ref = trailer.raw_get("/Info")
                    source = {
                        "kind": "pdfInfo",
                        "object": location(ref, "trailer/Info"),
                    }
                    info = ref.get_object()
                    if isinstance(info, NullObject):
                        continue
                    for key, raw in info.items():
                        obj = raw.get_object()
                        value = (
                            None
                            if isinstance(obj, NullObject)
                            else (
                                obj.hex()
                                if isinstance(obj, ByteStringObject)
                                else str(obj)
                            )
                        )
                        add(record, source, str(key), value, pdfType=type(obj).__name__)
                if kind == "xmp" and "/Metadata" in reader.root_object:
                    ref = reader.root_object.raw_get("/Metadata")
                    obj = ref.get_object()
                    source = {
                        "kind": "documentXmp",
                        "object": location(ref, "catalog/Metadata"),
                        "type": str(obj.get("/Type", "")),
                        "subtype": str(obj.get("/Subtype", "")),
                    }
                    packet = obj.get_data()
                    dom = xmp(record, packet, source)
                    if inspect_pages:
                        encoding = dom.encoding or "utf-8"
                        if packet.startswith((b"\xff\xfe", b"\xfe\xff")):
                            encoding = "utf-16"
                        record["xmpXml"] = packet.decode(encoding)
                if kind == "pages" and inspect_pages:
                    record["physicalPages"] = len(reader.pages)
                    pending = [reader.outline]
                    total = 0
                    while pending:
                        for entry in pending.pop():
                            if isinstance(entry, list):
                                pending.append(entry)
                            else:
                                total += 1
                    record["bookmarkCount"] = total
            except Exception as err:  # noqa: BLE001 - preserve the other independent metadata source.
                record["errors"].append({"source": kind, "error": str(err)})


def pdf_history_date(value):
    # Some PDF Info dictionaries use compact calendar dates without the PDF prefix.
    if re.fullmatch(r"[0-9]{4}(?:[0-9]{2}){0,2}", value):
        try:
            date(int(value[:4]), int(value[4:6] or 1), int(value[6:8] or 1))
        except ValueError:
            return value
        value = "D:" + value
    match = re.fullmatch(
        r"D:(\d{4})(\d{2})?(\d{2})?(\d{2})?(\d{2})?(\d{2})?(Z|[+-]\d{2}(?:'?\d{2}'?)?)?",
        value,
    )
    if not match:
        return value
    year, month, day, hour, minute, second, zone = match.groups()
    stamp = year
    for part, sep in (
        (month, "-"),
        (day, "-"),
        (hour, "T"),
        (minute, ":"),
        (second, ":"),
    ):
        if part is not None:
            stamp += sep + part
    if zone and zone != "Z":
        zone = zone.replace("'", "")
        if len(zone) == 5:
            zone = zone[:3] + ":" + zone[3:]
    return stamp + (zone or "")


def normalized(record, package=None):
    result = {}

    def put(field, value, idx):
        if not isinstance(value, str) or not value.strip():
            return
        values = result.setdefault(field, [])
        entry = next((v for v in values if v["value"] == value), None)
        if entry is None:
            entry = {"value": value, "occurrences": []}
            values.append(entry)
        if idx not in entry["occurrences"]:
            entry["occurrences"].append(idx)

    # Prefer bibliographic XMP when choosing a catalogue default; occurrences keep source order.
    rows = sorted(
        record["occurrences"],
        key=lambda r: (
            isinstance(r["source"], dict) and r["source"]["kind"] == "pdfInfo"
        ),
    )
    for row in rows:
        if package and row["source"] != package:
            continue
        idx, field, raw = row["index"], row["field"], row["value"]
        values = [i["value"] for i in raw["items"]] if isinstance(raw, dict) else [raw]
        for index in row.get("seriesIndices", []):
            put("seriesNumber", index, idx)
        if (
            field == "{" + SORTER + "}bibliography"
            or row.get("key") == "ebooksorter:bibliography"
        ):
            custom = row.get("json")
            if isinstance(custom, dict):
                for key, scheme in (
                    ("dewey_decimal_class", "DDC"),
                    ("lc_classifications", "LCC"),
                ):
                    for code in (
                        custom.get(key, []) if isinstance(custom.get(key), list) else []
                    ):
                        if isinstance(code, str) and code.strip():
                            put("classifications", scheme + ": " + code.strip(), idx)
                if isinstance(custom.get("genre"), list):
                    for genre in custom["genre"]:
                        put("genres", genre, idx)
        local = (
            field.removeprefix("{" + DC + "}")
            if field.startswith("{" + DC + "}")
            else ""
        )
        key = {
            "creator": "authors",
            "subject": "subjects",
            "date": "publicationDate",
        }.get(local, local)
        key = {
            "{http://calibre-ebook.com/xmp-namespace}series": "series",
            "{http://calibre-ebook.com/xmp-namespace}series_index": "seriesNumber",
            "{https://github.com/utrost/Library/ns/metadata/1/}subtitle": "subtitle",
            "{http://prismstandard.org/namespaces/basic/2.0/}number": "printedIssue",
            "{http://prismstandard.org/namespaces/basic/2.0/}publicationName": "publication",
            "{https://github.com/utrost/Library/ns/metadata/1/}coverDateLabel": "coverDateLabel",
            "{https://github.com/utrost/Library/ns/metadata/1/}coverDateEnd": "coverDateEnd",
            "{https://github.com/utrost/Library/ns/metadata/1/}collectionPosition": "seriesNumber",
        }.get(field,key)
        if field.startswith("/"):
            key = {
                "/Title": "title",
                "/Author": "authors",
                "/Subject": "subtitle",
                "/EBX_PUBLISHER": "publisher",
            }.get(field, "")
        if field == "{http://ns.adobe.com/pdfx/1.3/}EBX_PUBLISHER":
            key = "publisher"
        event = row.get("attributes", {}).get("{" + OPF + "}event", "").lower()
        if (
            event in ("creation", "modification")
            or row.get("key") == "dcterms:modified"
            or field
            in (
                "/CreationDate",
                "/ModDate",
                *(
                    "{http://ns.adobe.com/xap/1.0/}" + n
                    for n in ("CreateDate", "ModifyDate", "MetadataDate")
                ),
            )
        ):
            key = "fileHistory"
        for value in values:
            if key:
                if (
                    key == "fileHistory"
                    and isinstance(value, str)
                    and (value.startswith("D:") or field in ("/CreationDate", "/ModDate"))
                ):
                    value = pdf_history_date(value)
                put(key, value, idx)
            if key == "identifier" and isinstance(value, str):
                isbn = (
                    re.sub(r"^(?:urn:)?isbn:", "", value.strip(), flags=re.IGNORECASE)
                    .replace("-", "")
                    .replace(" ", "")
                    .upper()
                )
                if re.fullmatch(r"(?:[0-9]{9}[0-9X]|[0-9]{13})", isbn):
                    put("isbn", isbn, idx)
    return result


def catalogue(record):
    normal = record["normalized"]
    simple = (
        "title",
        "subtitle",
        "publisher",
        "publicationDate",
        "language",
        "description", "series", "printedIssue", "publication", "coverDateLabel", "coverDateEnd", "seriesNumber",
    )
    output = {key: normal[key][0]["value"] for key in simple if normal.get(key)}
    for key in ("authors", "subjects", "classifications"):
        if key in normal:
            output[key] = [item["value"] for item in normal[key]]
    if "subjects" in output:
        markers = [row["value"] for row in record["occurrences"]
                   if row["field"] == "{https://github.com/utrost/Library/ns/metadata/1/}inheritedSubjects"
                   or row.get("key") == "library:inheritedSubjects"]
        if len(markers) == 1 and isinstance(markers[0], str):
            try:
                owned = json.loads(markers[0])
            except ValueError:
                owned = None
            if isinstance(owned, list) and all(isinstance(s, str) for s in owned):
                inherited = set(owned)
                output["subjects"] = [s for s in output["subjects"] if s not in inherited]
    if "authors" in output:
        xmp_credits = [
            v["value"]
            for v in normal["authors"]
            if any(
                record["occurrences"][i]["field"] == "{" + DC + "}creator"
                for i in v["occurrences"]
            )
        ]
        if xmp_credits:
            output["authors"] = xmp_credits
        output["creators"] = "; ".join(output["authors"])
    if normal.get("isbn"):
        output["identifiers"] = [
            {"scheme": "isbn", "displayValue": i["value"], "userEdited": False}
            for i in normal["isbn"]
        ]
    # PDF keyword/subject identifiers remain usable on files with no dc:identifier.
    if record["format"] == "pdf":
        identifiers = output.setdefault("identifiers", [])
        seen = {(v["scheme"], v["displayValue"]) for v in identifiers}
        for row in record["occurrences"]:
            if row["field"] not in ("/Subject", "/Keywords", "{" + DC + "}identifier"):
                continue
            values = row["value"]
            if isinstance(values, dict):
                values = [i["value"] for i in values["items"]]
            else:
                values = [values]
            for value in values:
                for scheme, match in re.findall(
                    r"\b(ISBN(?:-1[03])?|ISSN)\s*:?\s*([0-9][0-9 -]{5,18}[0-9X])",
                    str(value),
                    re.IGNORECASE,
                ):
                    scheme = "issn" if scheme.lower() == "issn" else "isbn"
                    compact = re.sub(r"[ -]", "", match).upper()
                    if (
                        len(compact) not in ((8,) if scheme == "issn" else (10, 13))
                        or (scheme, compact) in seen
                    ):
                        continue
                    seen.add((scheme, compact))
                    identifiers.append(
                        {
                            "scheme": scheme,
                            "displayValue": match.strip(),
                            "userEdited": False,
                        }
                    )
        if not identifiers:
            del output["identifiers"]
    if normal.get("language"):
        output["language"] = "; ".join(v["value"] for v in normal["language"])
    for value in normal.get("identifier", []):
        match = re.fullmatch(r"(ASIN|GGKEY|ISSN|ISBN):(.+)",value["value"],re.I)
        if match:
            scheme, code = match[1].lower(), match[2]
            ids = output.setdefault("identifiers", [])
            if not any(i["scheme"]==scheme and i["displayValue"]==code for i in ids):
                ids.append({"scheme":scheme,"displayValue":code,"userEdited":False})
    if normal.get("subtitle"):
        explicit = [row["value"] for row in record["occurrences"] if row["field"] == "{https://github.com/utrost/Library/ns/metadata/1/}subtitle" and isinstance(row["value"], str)]
        if explicit:
            output["subtitle"] = explicit[0]
    if normal.get("genres"):
        output["genres"] = [row["value"] for row in normal["genres"]]
        output["genre"] = normal["genres"][0]["value"]
    return output


def extract(path, fmt, inspect_pages=True):
    record = {"format": fmt, "occurrences": [], "errors": []}
    if fmt == "epub":
        epub(record, path)
        for package in record["packages"]:
            package["normalized"] = normalized(record, package["path"])
        record["normalized"] = (
            record["packages"][0]["normalized"] if record["packages"] else {}
        )
    else:
        pdf(record, path, inspect_pages)
        record["normalized"] = normalized(record)
    return record


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("files", nargs="+", type=Path)
    parser.add_argument("--managed", action="store_true", help="include ambiguous source fields in catalogue output")
    parser.add_argument("--format", choices=("epub", "pdf"))
    parser.add_argument(
        "--catalogue", action="store_true", help="emit scanner fields for one file"
    )
    parser.add_argument(
        "--front-matter",
        action="store_true",
        help="include local title/copyright evidence for review",
    )
    parser.add_argument(
        "--ocr",
        action="store_true",
        help="OCR front matter containing images or private-use glyphs",
    )
    args = parser.parse_args()
    if args.catalogue and len(args.files) != 1:
        parser.error("--catalogue requires one input")
    if args.catalogue:
        # Keep malformed or very large compressed metadata inside the worker budget.
        import resource

        resource.setrlimit(resource.RLIMIT_AS, (256 * 1024**2, 256 * 1024**2))
        resource.setrlimit(resource.RLIMIT_CPU, (12, 12))
    for path in args.files:
        fmt = args.format or path.suffix.lower().lstrip(".")
        if fmt not in ("epub", "pdf"):
            parser.error("expected EPUB or PDF")
        record = extract(path, fmt, inspect_pages=not args.catalogue)
        if args.catalogue:
            result = catalogue(record)
            if args.managed:
                if record.get("errors"):
                    raise ValueError("metadata_unreadable")
                props = {}
                for row in record["occurrences"]:
                    value = row["value"]
                    if isinstance(value, dict):
                        value = "; ".join(i["value"] for i in value["items"] if isinstance(i["value"], str))
                    if isinstance(value, str) and value.strip():
                        props.setdefault(row["field"], []).append(value.strip())
                ambiguous = {}
                for key, info, name in (("authors", "/Author", "creator"), ("title", "/Title", "title"), ("publisher", "/EBX_PUBLISHER", "publisher")):
                    info_values = props.get(info, [])
                    dc_values = props.get("{" + DC + "}" + name, [])
                    if info_values and dc_values and info_values != dc_values:
                        ambiguous[key] = {"info": info_values, "xmp": dc_values}
                calibre_index = props.get("{" + CALIBRE + "}series_index", []) + [
                    index.strip() for row in record["occurrences"]
                    for index in row.get("seriesIndices", []) if index.strip()
                ]
                local_index = props.get("{https://github.com/utrost/Library/ns/metadata/1/}collectionPosition", [])
                if len(set(calibre_index + local_index)) > 1:
                    ambiguous["seriesNumber"] = {"xmp": calibre_index + local_index}
                if result.get("subtitle") == result.get("description") and not props.get("{https://github.com/utrost/Library/ns/metadata/1/}subtitle"):
                    result.pop("subtitle", None)
                result["_ambiguous"] = ambiguous
        else:
            with path.open("rb") as stream:
                digest = hashlib.sha256()
                for block in iter(lambda: stream.read(1024 * 1024), b""):
                    digest.update(block)
            record["sha256"] = digest.hexdigest()
            record["sizeBytes"] = path.stat().st_size
            record["filename"] = path.name
            if args.front_matter or args.ocr:
                sys.path.insert(0, str(HERE))
                from frontmatter import collect

                record["frontMatter"] = collect(path, record, args.ocr)
            result = record
        print(json.dumps(result, ensure_ascii=False, allow_nan=False))


if __name__ == "__main__":
    main()
