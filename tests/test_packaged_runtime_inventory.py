import hashlib
import io
import json
from pathlib import Path
import subprocess
import sys
import tarfile

import pytest


@pytest.mark.parametrize("embedded,success", [("3.4.17", False), ("3.5.1", True)])
def test_runtime_version_must_match_even_when_all_artifact_hashes_agree(tmp_path, embedded, success):
    sha = lambda data: hashlib.sha256(data).hexdigest()
    archive = tmp_path / "library-test.tar.gz"
    name = "library/js/catalogue.mjs"
    data = f'x.version="{embedded}",x.removed=[]'.encode()
    with tarfile.open(archive, "w:gz") as tar:
        member = tarfile.TarInfo(name)
        member.size = len(data)
        tar.addfile(member, io.BytesIO(data))
    lock = tmp_path / "package-lock.json"
    lock.write_text(json.dumps({"packages": {"node_modules/dompurify": {"version": "3.5.1"}}}))
    sbom = tmp_path / "library-test.spdx.json"
    sbom.write_text(json.dumps({"packages": [
        {"name": name, "checksums": [{"algorithm": "SHA256", "checksumValue": sha(data)}]},
        {"name": "npm:dompurify", "versionInfo": "3.5.1"}]}))
    (tmp_path / "library-test.provenance.json").write_text(json.dumps({
        "subject": [{"digest": {"sha256": sha(archive.read_bytes())}}],
        "predicate": {"buildDefinition": {"resolvedDependencies": [
            {"uri": p.name, "digest": {"sha256": sha(p.read_bytes())}} for p in (lock, sbom)]}}}))
    script = Path(__file__).resolve().parents[1] / "scripts/audit-runtime-inventory.py"
    result = subprocess.run([sys.executable, script, archive, name, lock], capture_output=True, text=True)
    assert (result.returncode == 0) == success
    if not success:
        assert "Packaged DOMPurify differs" in result.stderr
