#!/usr/bin/env python3
"""Compare occurrence JSONL to a privately supplied EPUB/PDF reference manifest."""

import argparse
import io
import json
import sys
from pathlib import Path
from xml.etree import ElementTree

NS = {
    "dc": "http://purl.org/dc/elements/1.1/",
    "opf": "http://www.idpf.org/2007/opf",
    "xml": "http://www.w3.org/XML/1998/namespace",
    "rdf": "http://www.w3.org/1999/02/22-rdf-syntax-ns#",
    "pdf": "http://ns.adobe.com/pdf/1.3/",
    "pdfx": "http://ns.adobe.com/pdfx/1.3/",
    "ebooksorter": "urn:ebook-sorter:metadata:",
    "xmp": "http://ns.adobe.com/xap/1.0/",
    "xmpMM": "http://ns.adobe.com/xap/1.0/mm/",
}
NS.update(xap=NS["xmp"], xapMM=NS["xmpMM"])


def expand(name):
    prefix, sep, local = name.partition(":")
    return "{" + NS[prefix] + "}" + local if sep else name


def attributes(data):
    return {expand(k): v for k, v in data.items()}


def same(label, actual, expected):
    if actual != expected:
        raise ValueError(f"{label} differs from reference")


def compare(expected, actual):
    same("file size", actual["sizeBytes"], expected["size_bytes"])
    same("source parsing errors", actual["errors"], [])
    rows = actual["occurrences"]
    if "package_path" in expected:
        pkg = actual["packages"][0]
        same("media type", actual["mimetype"], expected["mimetype"])
        same("package path", pkg["path"], expected["package_path"])
        same(
            "package attributes",
            {
                k: v
                for k, v in pkg["attributes"].items()
                if not k.startswith("{http://www.w3.org/2000/xmlns/}")
            },
            attributes(expected["package_attributes"]),
        )
        metadata = [r for r in rows if r["source"] == pkg["path"]]
        same("OPF count", len(metadata), len(expected["metadata_fields"]))
        for row, field in zip(metadata, expected["metadata_fields"]):
            a = {
                k: v
                for k, v in row["attributes"].items()
                if not k.startswith("{http://www.w3.org/2000/xmlns/}")
            }
            same("OPF field", row["field"], expand(field["field"]))
            same("OPF attributes", a, attributes(field["attributes"]))
            same(
                "OPF value",
                row["value"],
                field["attributes"].get("content", field["text"]),
            )
        cover = expected["cover"]
        for c in pkg["covers"]:
            same("cover path", c["path"], cover["archive_path"])
            same("cover item", c["item"], cover["manifest_item"])
            same("cover member exists", c["present"], True)
        same(
            "cover declarations",
            len(pkg["covers"]),
            1
            + int(
                "cover-image" in cover["manifest_item"].get("properties", "").split()
            ),
        )
        nav = expected["navigation"]
        same("NCX path", pkg["ncx"], nav["path"])
        ncx = [r for r in rows if r["source"] == pkg["ncx"]]
        same(
            "NCX head",
            [r["attributes"] for r in ncx if r["parent"] == "head"],
            nav["head"],
        )
        for key in ("docTitle", "docAuthor"):
            same(
                "NCX " + key,
                [r["value"] for r in ncx if r["parent"] == key],
                [nav[key]],
            )
        if "ibooks_display_options_xml" in expected:
            same(
                "Apple display options",
                ElementTree.tostring(
                    ElementTree.fromstring(actual["displayOptions"]["xml"])
                ),
                ElementTree.tostring(
                    ElementTree.fromstring(expected["ibooks_display_options_xml"])
                ),
            )
        print(f"EPUB: {len(metadata)} OPF entries plus cover and NCX verified")
    else:
        same(
            "PDF version",
            actual["pdfVersion"],
            expected["format"].replace("PDF ", "%PDF-"),
        )
        same("physical pages", actual["physicalPages"], expected["physical_pages"])
        same("bookmarks", actual["bookmarkCount"], expected["bookmark_count"])
        wheels = Path(__file__).resolve().parents[1] / "lib/Metadata/reader"
        sys.path.insert(0, str(next(wheels.glob("pypdf-*.whl"))))
        from pypdf.generic import read_object

        ids = read_object(io.BytesIO(expected["trailer_id"].encode("ascii")), None)
        same(
            "trailer file identifiers",
            actual["trailerIds"],
            [value.original_bytes.hex() for value in ids],
        )
        info = [r for r in rows if r["source"]["kind"] == "pdfInfo"]
        same(
            "Info object",
            {r["source"]["object"] for r in info},
            {str(expected["info_object"]) + " 0 R"},
        )
        same(
            "Info dictionary",
            {r["field"][1:]: r["value"] for r in info},
            expected["info_fields"],
        )
        xmp = [r for r in rows if r["source"]["kind"] == "documentXmp"]
        same(
            "XMP object",
            {r["source"]["object"] for r in xmp},
            {str(expected["xmp_object"]) + " 0 R"},
        )
        same("XMP count", len(xmp), len(expected["xmp_fields"]))
        for row, prop in zip(xmp, expected["xmp_fields"]):
            same("XMP property", row["field"], expand(prop["field"]))
            value = prop.get("text")
            if "container" in prop:
                value = {
                    "kind": prop["container"].split(":")[-1],
                    "items": [
                        {
                            "value": item["text"],
                            "qualifiers": attributes(item["attributes"]),
                        }
                        for item in prop["items"]
                    ],
                }
            same("XMP value and qualifiers", row["value"], value)
        print(
            f"PDF: {len(info)} Info entries, {len(xmp)} XMP properties and {actual['physicalPages']} pages verified"
        )


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("reference", type=Path)
    parser.add_argument("records", type=Path)
    args = parser.parse_args()
    expected = json.loads(args.reference.read_text())
    actual = [json.loads(line) for line in args.records.read_text().splitlines()]
    same(
        "file hashes",
        sorted(r["sha256"] for r in actual),
        sorted(r["sha256"] for r in expected),
    )
    by_hash = {r["sha256"]: r for r in actual}
    for ref in expected:
        compare(ref, by_hash[ref["sha256"]])
