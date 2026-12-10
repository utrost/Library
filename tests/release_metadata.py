"""Shared current-build identity; historical release evidence keeps its recorded version."""
import json
import re
from pathlib import Path

CURRENT_VERSION = json.loads((Path(__file__).resolve().parents[1] / 'package.json').read_text())['version']
CURRENT_ASSET_VERSION = re.sub(r'[^a-zA-Z0-9]+', '-', CURRENT_VERSION)
STABLE_VERSION = '0.3.0'

# Keep a single independent expectation for the release assets wired into PHP, JS and the archive.
ASSET_REVISION = 'compact-list-table-cover-96-fit-v15'
CURRENT_ASSET_BASENAME = f"{CURRENT_ASSET_VERSION}-{ASSET_REVISION}"
