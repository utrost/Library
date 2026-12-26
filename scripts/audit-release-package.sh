#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
VERSION=""
REQUIRE_SIGNATURE=false
for arg in "$@"; do
  case "$arg" in
    --require-signature)
      REQUIRE_SIGNATURE=true
      ;;
    --help|-h)
      echo "Usage: scripts/audit-release-package.sh [version] [--require-signature]"
      exit 0
      ;;
    *)
      if [ -n "$VERSION" ]; then
        echo "unexpected_argument=$arg" >&2
        exit 2
      fi
      VERSION="$arg"
      ;;
  esac
done
if [ -z "$VERSION" ]; then
  VERSION="$(python3 - <<'PY'
from pathlib import Path
import re
info = Path('appinfo/info.xml').read_text(encoding='utf-8')
match = re.search(r'<version>([^<]+)</version>', info)
if not match:
    raise SystemExit('Could not read app version from appinfo/info.xml')
print(match.group(1))
PY
)"
fi
APP_ID="library"
ARCHIVE="$ROOT/dist/${APP_ID}-${VERSION}.tar.gz"
TOP="$APP_ID"
mapfile -t WIRED_ASSETS < <(python3 - "$ROOT/lib/Service/FrontendAssets.php" <<'PY'
from pathlib import Path
import re
import sys

controller = Path(sys.argv[1]).read_text(encoding="utf-8")
for constant in ("VUE_SCRIPT_ASSET", "VUE_STYLE_ASSET"):
    match = re.search(rf"{constant}\s*=\s*'([^']+)'", controller)
    if not match:
        raise SystemExit(f"Could not read {constant} from FrontendAssets.php")
    print(match.group(1))
PY
)
VUE_SCRIPT_ASSET="${WIRED_ASSETS[0]}"
VUE_STYLE_ASSET="${WIRED_ASSETS[1]}"

if [ ! -f "$ARCHIVE" ]; then
  echo "release_archive_missing=$ARCHIVE"
  exit 1
fi

python3 "$ROOT/scripts/check-app-ocr.py" "$ARCHIVE"

MAX_PACKAGE_FRONTEND_BYTES="$(node --input-type=module -e '
  import { pathToFileURL } from "node:url"
  const { MAX_PACKAGE_FRONTEND_BYTES } = await import(pathToFileURL(process.argv[1]))
  console.log(MAX_PACKAGE_FRONTEND_BYTES)
' "$ROOT/scripts/runtime-budget.mjs")"
python3 - "$ARCHIVE" "$TOP" "$VERSION" "$REQUIRE_SIGNATURE" "$VUE_SCRIPT_ASSET" "$VUE_STYLE_ASSET" "$MAX_PACKAGE_FRONTEND_BYTES" <<'PY'
from __future__ import annotations
import sys
import tarfile
import re
from pathlib import PurePosixPath

archive, top, version, explicit_require_signature_arg, vue_script_asset, vue_style_asset = sys.argv[1:7]
max_package_frontend_bytes = int(sys.argv[7])
explicit_require_signature = explicit_require_signature_arg.lower() == "true"
require_signature = explicit_require_signature or '-' not in version
required = {
    f"{top}/appinfo/info.xml",
    f"{top}/appinfo/database.xml",
    f"{top}/appinfo/routes.php",
    *(f"{top}/reader/{path}" for path in ["fixed-v2.mjs","epub-tools.mjs","reading-tools.mjs","rustreader-import.mjs","passage-exchange.mjs","passage-tools.mjs","offline.mjs","research.mjs","range-tools.mjs","pattern-worker.mjs","dictionary.mjs","pdf-reader.mjs","browser-cover.mjs","cover-gallery.mjs","pdf-tools-v2.mjs","pdfjs/pdf.mjs","pdfjs/pdf.worker.mjs","pdfjs/LICENSE","pdfjs/wasm/openjpeg.wasm"]),
    f"{top}/css/reader-parity-v2.css",
    *(f"{top}/reader/koreader/library-annotations.koplugin/{path}" for path in ["_meta.lua","main.lua","sync.lua","transport.lua"]),
    f"{top}/lib/Metadata/reader/research.py",
    f"{top}/lib/Metadata/reader/pdf_cover_page.py",
    f"{top}/lib/AppInfo/Application.php",
    f"{top}/templates/main.php",
    f"{top}/js/{vue_script_asset}.mjs",
    f"{top}/css/{vue_style_asset}.css",
    f"{top}/bin/nextcloud-background-worker.sh",
    f"{top}/README.md",
    f"{top}/LICENSE",
    f"{top}/CHANGELOG.md",
}
for locale in ("en", "de", "ar"):
    required.add(f"{top}/l10n/{locale}.js")
    required.add(f"{top}/l10n/{locale}.json")
if require_signature:
    required.add(f"{top}/appinfo/signature.json")
forbidden_parts = {
    ".git",
    ".github",
    ".pytest_cache",
    "node_modules",
    "build",
    "dist",
    "tests",
    "scripts",
    "src",
    "coverage",
    "playwright-report",
    "test-results",
    "security-reports",
    "__pycache__",
}
forbidden_files = {
    "package.json",
    "package-lock.json",
    "RELEASE.md",
    "vite.config.js",
    "vitest.config.js",
    "playwright.config.ts",
    "phpunit.xml",
    ".env",
    "private.key",
    "signing.key",
}
forbidden_suffixes = (".pyc", ".pyo", ".key", ".pem")
allowed_root_files = {"README.md", "LICENSE", "CHANGELOG.md"}
allowed_frontend_files = {
    "css/fixed-page-v2.css", "css/reader-parity-v2.css", "js/fixed-page-v2.js",
    "css/library-reader-v4.css", "js/library-reader-v5.js", "js/library-reader-return-v1.js",
    "css/shelf-sync.css", "js/filing-conventions-v1.js", "js/shelf-sync-review.js",
    "css/style.css", "css/settings-workspace.css", "css/ui-contract.css", "css/dashboard.css", "js/library-dashboard.js", f"css/{vue_style_asset}.css",
    "js/library-help.js", "js/pdf-covers-v1.js", f"js/{vue_script_asset}.mjs",
    "js/library-shell.js", "js/scan-progress-worker.js", "js/settings-operations.js", "js/background-jobs.js", "js/provider-settings.js", "js/reading-apps.js", "js/reading-app-check-v1.js", "js/settings-folder-picker-dialog.js", "js/settings-workspace.js",
}
errors: list[str] = []
with tarfile.open(archive, "r:gz") as tar:
    members = tar.getmembers()
    names = [member.name for member in members]
    # Server-rendered pages must request the same immutable assets as the catalogue.
    for member in members:
        if member.isfile() and member.name.endswith('.php'):
            source = tar.extractfile(member).read().decode('utf-8')
            for marker in re.findall(r'data-library-version="([^"]+)"', source):
                if marker == '<?php p(FrontendAssets::APP_VERSION); ?>':
                    continue
                if marker != version:
                    errors.append(f"stale frontend version marker in {member.name}: {marker}")
            for asset in re.findall(r'library-(?:main|vue)-[0-9][A-Za-z0-9-]+', source):
                if asset not in {vue_script_asset, vue_style_asset}:
                    errors.append(f"stale frontend asset reference in {member.name}: {asset}")
    normalized_names: dict[str, str] = {}
    for member in members:
        name = member.name
        canonical_name = name[:-1] if name.endswith("/") else name
        components = canonical_name.split("/")
        unsafe_reason = None
        if not name or "\\" in name:
            unsafe_reason = "empty name or backslash"
        elif name.startswith("/") or re.match(r"^[A-Za-z]:", name):
            unsafe_reason = "absolute or Windows drive path"
        elif any(component in {"", ".", ".."} for component in components):
            unsafe_reason = "dot, dot-dot, or empty path component"
        elif any(re.match(r"^[A-Za-z]:$", component) for component in components):
            unsafe_reason = "Windows drive path component"
        elif PurePosixPath(canonical_name).as_posix() != canonical_name:
            unsafe_reason = "non-canonical path"
        if unsafe_reason:
            errors.append(f"unsafe or non-canonical archive entry ({unsafe_reason}): {name}")
            continue
        if canonical_name in normalized_names:
            errors.append(f"duplicate archive entry after normalization: {name} (already {normalized_names[canonical_name]})")
        else:
            normalized_names[canonical_name] = name
        if not (member.isfile() or member.isdir()):
            errors.append(f"unsupported archive entry type: {name}")
    if errors:
        print("release_package_audit_ok=false")
        print("\n".join(errors[:50]))
        if len(errors) > 50:
            print(f"... {len(errors) - 50} more errors")
        raise SystemExit(1)
    manifest_name = f"{top}/lib/Service/FrontendAssets.php"
    manifest_entry = next((entry for entry in members if entry.name == manifest_name and entry.isfile()), None)
    if manifest_entry is None:
        errors.append("missing packaged frontend manifest")
    else:
        manifest = tar.extractfile(manifest_entry).read().decode()
        for constant, expected in (("APP_VERSION", version), ("VUE_SCRIPT_ASSET", vue_script_asset), ("VUE_STYLE_ASSET", vue_style_asset)):
            if f"const {constant} = '{expected}';" not in manifest:
                errors.append(f"stale packaged asset manifest: {constant}")
    members_by_name = {member.name: member for member in members}
    for need in sorted(required):
        if need not in members_by_name:
            if need.endswith("/appinfo/signature.json"):
                errors.append(f"missing required signed release entry: {need}")
            else:
                errors.append(f"missing required package entry: {need}")
        elif not members_by_name[need].isfile():
            errors.append(f"required package entry is not a regular file: {need}")
    for member in members:
        name = member.name
        path = PurePosixPath(name)
        parts = set(path.parts)
        bad_parts = parts & forbidden_parts
        if bad_parts:
            errors.append(f"forbidden package path: {name}")
        if path.name in forbidden_files or path.match("*.key") or path.match("*.pem") or path.name.endswith(forbidden_suffixes):
            errors.append(f"forbidden package file: {name}")
        if not name.startswith(top + "/") and name != top:
            errors.append(f"entry outside top-level app directory: {name}")
        if len(path.parts) == 2 and path.parts[0] == top and not member.isdir() and path.name not in allowed_root_files:
            errors.append(f"unlisted root-level package file: {name}")
        elif member.isfile() and len(path.parts) >= 3 and path.parts[0] == top and path.parts[1] == "bin" and path.name == "nextcloud-background-worker.sh":
            if member.mode & 0o111 == 0:
                errors.append(f"worker helper is not executable in package: {name}")
        if member.isfile() and path.suffix == ".map":
            errors.append(f"production source map forbidden: {name}")
        if member.isfile() and len(path.parts) >= 3 and path.parts[0] == top and path.parts[1] in {"js", "css"}:
            relative_frontend = "/".join(path.parts[1:])
            if relative_frontend not in allowed_frontend_files:
                errors.append(f"unlisted frontend package file: {name}")
    actual_frontend = {
        "/".join(PurePosixPath(member.name).parts[1:])
        for member in members if member.isfile() and len(PurePosixPath(member.name).parts) >= 3
        and PurePosixPath(member.name).parts[1] in {"js", "css"}
    }
    missing_frontend = allowed_frontend_files - actual_frontend
    if missing_frontend:
        errors.append(f"missing frontend manifest entries: {', '.join(sorted(missing_frontend))}")
    frontend_bytes = sum(
        member.size for member in members
        if member.isfile() and len(PurePosixPath(member.name).parts) >= 3
        and PurePosixPath(member.name).parts[1] in {"js", "css"}
    )
    reader_bytes = sum(member.size for member in members if member.isfile() and member.name.startswith(top + "/reader/"))
    if reader_bytes > 8 * 1024 * 1024:
        errors.append(f"fixed-page reader asset budget exceeded: {reader_bytes}")
    if frontend_bytes > max_package_frontend_bytes:
        errors.append(f"package frontend budget exceeded: {frontend_bytes}/{max_package_frontend_bytes}")
if errors:
    print("release_package_audit_ok=false")
    print("\n".join(errors[:50]))
    if len(errors) > 50:
        print(f"... {len(errors) - 50} more errors")
    raise SystemExit(1)
print("release_package_audit_ok=true")
if not require_signature:
    print("unsigned_alpha_package=true")
print(f"release_package_entries={len(names)}")
print(f"package_frontend_bytes={frontend_bytes}")
PY

node "$ROOT/scripts/validate-module-closure.mjs" \
  --archive "$ARCHIVE" \
  --entry "$TOP/js/${VUE_SCRIPT_ASSET}.mjs" \
  --reject-orphans

python3 - "$ARCHIVE" "$ROOT/dist/${APP_ID}-${VERSION}.spdx.json" "$ROOT/dist/${APP_ID}-${VERSION}.provenance.json" <<'PY'
from __future__ import annotations
import json
import re
import sys
import tarfile
from pathlib import Path

archive_path, sbom_path, provenance_path = map(Path, sys.argv[1:4])
errors: list[str] = []
if not sbom_path.is_file():
    errors.append(f"missing release SBOM sidecar: {sbom_path}")
if not provenance_path.is_file():
    errors.append(f"missing release provenance sidecar: {provenance_path}")
if errors:
    print("release_sbom_audit_ok=false")
    print("release_provenance_audit_ok=false")
    print("\n".join(errors))
    raise SystemExit(1)
with tarfile.open(archive_path, "r:gz") as tar:
    archive_files = {member.name for member in tar.getmembers() if member.isfile()}
sbom = json.loads(sbom_path.read_text(encoding="utf-8"))
provenance = json.loads(provenance_path.read_text(encoding="utf-8"))
if sbom.get("spdxVersion") != "SPDX-2.3":
    errors.append("SBOM is not SPDX-2.3 JSON")
packages = sbom.get("packages", [])
package_names = {package.get("name") for package in packages}
missing_files = sorted(archive_files - package_names)
if missing_files:
    errors.append(f"SBOM missing packaged files: {', '.join(missing_files[:10])}")
if not any(str(package.get("name", "")).startswith("npm:") for package in packages):
    errors.append("SBOM missing npm dependency packages")
subject = provenance.get("subject", [{}])[0]
if subject.get("name") != archive_path.name:
    errors.append("provenance subject does not name release archive")
sha = subject.get("digest", {}).get("sha256", "")
if not re.fullmatch(r"[0-9a-f]{64}", sha):
    errors.append("provenance subject lacks sha256 digest")
resolved = provenance.get("predicate", {}).get("buildDefinition", {}).get("resolvedDependencies", [])
if not any(dep.get("uri") == "package-lock.json" for dep in resolved):
    errors.append("provenance missing package-lock dependency")
if errors:
    print("release_sbom_audit_ok=false")
    print("release_provenance_audit_ok=false")
    print("\n".join(errors[:50]))
    raise SystemExit(1)
print("release_sbom_audit_ok=true")
print("release_provenance_audit_ok=true")
PY

python3 "$ROOT/scripts/audit-runtime-inventory.py" "$ARCHIVE" "$TOP/js/${VUE_SCRIPT_ASSET}.mjs" "$ROOT/package-lock.json"
