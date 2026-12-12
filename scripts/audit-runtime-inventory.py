"""Verify the shipped sanitizer and archive against the adjacent release evidence."""
import hashlib
import json
from pathlib import Path
import re
import sys
import tarfile


def digest(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def verify(archive, runtime, lock):
    stem = archive.name.removesuffix(".tar.gz")
    sbom = archive.with_name(stem + ".spdx.json")
    provenance = json.loads(archive.with_name(stem + ".provenance.json").read_bytes())
    dependencies = {dep["uri"]: dep["digest"]["sha256"] for dep in
                    provenance["predicate"]["buildDefinition"]["resolvedDependencies"] if "sha256" in dep["digest"]}
    if dependencies.get(lock.name) != digest(lock) or dependencies.get(sbom.name) != digest(sbom):
        raise ValueError("Lockfile or SPDX digest differs from provenance")
    if provenance["subject"][0]["digest"]["sha256"] != digest(archive):
        raise ValueError("Release archive digest differs from provenance")
    packages = json.loads(sbom.read_bytes())["packages"]
    with tarfile.open(archive, "r:gz") as package:
        bundle = package.extractfile(runtime).read()
    checksums = [p["checksums"] for p in packages if p["name"] == runtime]
    if checksums != [[{"algorithm": "SHA256", "checksumValue": hashlib.sha256(bundle).hexdigest()}]]:
        raise ValueError("Catalogue bundle digest differs from SPDX")
    locked = json.loads(lock.read_bytes())["packages"]["node_modules/dompurify"]["version"]
    versions = {p["versionInfo"] for p in packages if p["name"] == "npm:dompurify"}
    # DOMPurify initializes these adjacent public properties on its returned sanitizer.
    embedded = re.findall(rb'([\w$]+)\.version="([^"]+)",\1\.removed=\[\]', bundle)
    if {version.decode() for _, version in embedded} != {locked} or versions != {locked}:
        raise ValueError("Packaged DOMPurify differs from package-lock.json or SPDX")
    print(f"runtime_inventory_verified=true dompurify={locked} bundle_sha256={hashlib.sha256(bundle).hexdigest()}")


if __name__ == "__main__":
    verify(Path(sys.argv[1]), sys.argv[2], Path(sys.argv[3]))
