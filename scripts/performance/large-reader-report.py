"""Write a shareable CSV of individual measurements and disposable server counters."""
import argparse
import csv
import json
from collections import defaultdict
from pathlib import Path


def records(path):
    with path.open() as stream:
        return [json.loads(line) for line in stream if line.strip()]


def field_size(name):
    if name == "Text-2000MB.pdf":
        return 2_000_000_000
    if name == "Text-2GiBminus1.pdf":
        return 2**31 - 1
    return int(Path(name).stem.split("-")[1]) * 1024**2


def measurements(phase, probe, server):
    requests = defaultdict(list)
    for event in records(Path(server)):
        requests[event["trial"]].append(event)
    for row in records(Path(probe)):
        trial = requests[row["tag"]]
        matching = [e for e in trial if row["start"] <= e["time"] * 1000 < row["end"]]
        is_epub = row["file"].endswith(".epub")
        # The initial probe marked ZIP open at return. Newer trials mark the source fopen itself.
        open_event = "source-open" if any(e["kind"] == "source-open" for e in trial) else "zip-rchar"
        opens = sum(e["kind"] == open_event for e in matching)
        dav_instrumented = any(e["kind"] == "dav-source" for e in trial)
        yield {
            "build_or_control": phase, "browser": row.get("engine", "chromium"),
            "fixture": row["file"], "file_bytes": field_size(row["file"]), "network": row["link"],
            "scenario": row["mode"], "visit": row["cache"], "pair": row["iteration"],
            "operation": row["op"], "outcome": row["status"], "ms": row["ms"],
            "browser_wire_bytes": row.get("wire"), "pdf_http_bytes": row.get("docBytes"),
            "pdf_http_206": row.get("ranges"), "pdf_http_200": row.get("whole"),
            "epub_source_opens": opens if is_epub and trial else None,
            "epub_source_temp_bytes": sum(e["bytes"] for e in matching if e["kind"] == "temp-copy") if is_epub and trial else None,
            "dav_source_bytes_sampled": sum(e["bytes"] for e in matching if e["kind"] == "dav-source") if not is_epub and dav_instrumented else None,
            "php_peak_bytes_sampled": max((e["phpPeak"] for e in matching), default=None),
            "largest_renderer_rss_sampled": row.get("rendererPeak"),
        }


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path)
    parser.add_argument("--run", nargs=3, action="append", required=True, metavar=("LABEL","PROBE_JSONL","SERVER_JSONL"))
    args = parser.parse_args()
    with args.output.open("w", newline="") as stream:
        writer = None
        for group in args.run:
            for sample in measurements(*group):
                if writer is None:
                    writer = csv.DictWriter(stream, fieldnames=sample.keys(), lineterminator="\n")
                    writer.writeheader()
                writer.writerow(sample)
