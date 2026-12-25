"""Offline checks for the pilot examples. The source check takes a locally retrieved PDF."""
from decimal import Decimal
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys

FIXTURE = Path(__file__).parent / "fixtures/classification/lcc-outline.json"


def test_pilot_examples():
    fixture = json.loads(FIXTURE.read_text())
    nodes = fixture["nodes"]
    for example in fixture["examples"]:
        recorded = example["recorded"]
        path = []
        if example["scheme"] == "LCC":
            for node in nodes:
                if node["parent"] is not None and node["parent"] not in path:
                    continue
                if node["level"] == "range":
                    prefix, lower, upper = re.fullmatch(r"([A-Z]+)(\d+)-(\d+)", node["id"]).groups()
                    value = re.fullmatch(prefix + r"(\d+(?:\.\d+)?)", recorded)
                    if value and Decimal(lower) <= Decimal(value[1]) <= Decimal(upper):
                        path.append(node["id"])
                elif re.match(node["id"] + (r"(?:\d|$)" if node["level"] == "subclass" else ""), recorded):
                    path.append(node["id"])
        assert path == example["outlinePath"], recorded


def verify_source(pdf):
    fixture = json.loads(FIXTURE.read_text())
    assert hashlib.sha256(pdf.read_bytes()).hexdigest() == fixture["source"]["sha256"], "Source revision differs"
    pages = subprocess.check_output(["pdftotext", "-layout", str(pdf), "-"], text=True).split("\f")
    for node in fixture["nodes"]:
        page = pages[node["page"] - 1]
        heading = {"class": "CLASS ", "subclass": "Subclass ", "range": ""}[node["level"]]
        pattern = re.escape(heading + node["id"]) + r"(?:\s+-)?[ \t]+" + re.escape(node["label"])
        assert re.search("^ *" + pattern + r" *$", page, re.MULTILINE | re.IGNORECASE), node["id"]
    test_pilot_examples()
    print("Verified 4 published nodes and 7 pilot examples. QB200.42 ends at QB140-237.")


if __name__ == "__main__":
    verify_source(Path(sys.argv[1]))
