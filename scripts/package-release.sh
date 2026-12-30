#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
APP_ID="library"
SIGNED=false
VERSION=""
for arg in "$@"; do
  case "$arg" in
    --signed)
      SIGNED=true
      ;;
    --help|-h)
      echo "Usage: scripts/package-release.sh [version] [--signed]"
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
DIST_DIR="$ROOT/dist"
STAGE_DIR="$DIST_DIR/$APP_ID"
ARCHIVE="$DIST_DIR/${APP_ID}-${VERSION}.tar.gz"
ARCHIVE_BASENAME="${APP_ID}-${VERSION}.tar.gz"

cd "$ROOT"
if [[ "$SIGNED" == true && -n "$(git status --porcelain)" ]]; then
  echo 'Commit the release sources and generated assets before signing.' >&2
  exit 1
fi
npm ci
npm audit --audit-level=high --omit=dev
npm run check:translations
npm run build
bash scripts/check-release-frontend.sh
rm -rf "$STAGE_DIR" "$ARCHIVE"
mkdir -p "$STAGE_DIR"

git ls-files -z -- appinfo lib templates reader css js l10n img README.md CHANGELOG.md LICENSE |
  tar --null --no-recursion -T - -cf - | tar -xf - -C "$STAGE_DIR"

node "$ROOT/scripts/stage-release-frontend.mjs" "$STAGE_DIR" "$VERSION"

if [ "$SIGNED" = true ]; then
  bash "$ROOT/scripts/sign-release-package.sh" "$STAGE_DIR"
fi

bash "$ROOT/scripts/create-reproducible-archive.sh" "$DIST_DIR" "$APP_ID" "$ARCHIVE"
(cd "$DIST_DIR" && sha256sum "$ARCHIVE_BASENAME" > "$ARCHIVE_BASENAME.sha256")
node "$ROOT/scripts/generate-release-sbom.mjs" "$ARCHIVE" "$VERSION" "$DIST_DIR"
if [ "$SIGNED" = true ]; then
  bash "$ROOT/scripts/audit-release-package.sh" "$VERSION" --require-signature
else
  bash "$ROOT/scripts/audit-release-package.sh" "$VERSION"
fi
printf 'release_archive_created=true\n'
printf 'release_checksum_created=true\n'
printf 'release_sbom_created=true\n'
printf 'release_provenance_created=true\n'
