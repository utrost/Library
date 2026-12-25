"""Rendered catalogue controls and actual page links shared by feature contracts."""
import json
from pathlib import Path
import os
import shutil
import subprocess

import pytest

ROOT = Path(__file__).resolve().parents[1]


@pytest.fixture(scope="session")
def catalogue_ui():
    output = subprocess.check_output(
        ["npm", "test", "--", "src/components/CatalogueControls.test.js"], cwd=ROOT,
        env={**os.environ, "LIBRARY_TEST_CONTROLS": "1", "NO_COLOR": "1"}, text=True,
    )
    return json.loads(next(line.removeprefix("CATALOGUE_CONTROLS=") for line in output.splitlines() if line.startswith("CATALOGUE_CONTROLS=")))


@pytest.fixture(scope="session")
def catalogue_navigation():
    program = ["tests/php/catalogue_batch_controller_boundary_test.php", "--navigation-contract"]
    if shutil.which("php"):
        command = ["php", *program]
    else:
        command = ["docker", "run", "--rm", "-v", f"{ROOT}:/app:ro", "-w", "/app", "php:8.3-cli", "php", *program]
    return json.loads(subprocess.check_output(command, cwd=ROOT))
