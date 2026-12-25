"""Check which files the shell runner dispatches and how it handles a failed case."""
import os
from pathlib import Path
import shutil
import subprocess

import pytest


ROOT = Path(__file__).resolve().parents[1]


@pytest.mark.parametrize("case_status", [0, 37])
def test_discovers_standalone_cases_in_order_and_propagates_failures(tmp_path, case_status):
    scripts = tmp_path / "scripts"
    scripts.mkdir()
    runner = scripts / "run-php-runtime-tests.sh"
    shutil.copy2(ROOT / "scripts" / runner.name, runner)
    (tmp_path / "tests/php").mkdir(parents=True)
    explicit = "tests/batch_apply_explicit_item_ids.php"
    first = "tests/php/new_test.php"
    second = "tests/php/second_test.php"
    for name in (second, explicit, "tests/php/live_integration.php", first):
        (tmp_path / name).touch()

    # Record the files actually passed to the interpreter, independently of runner output.
    php = tmp_path / "php"
    php.write_text(
        '#!/bin/sh\n'
        'if [ "$1" = "-r" ]; then exit 0; fi\n'
        'echo "$1" >> "$INVOCATIONS"\n'
        'if [ "$1" = "$FIRST_CASE" ]; then exit "$CASE_STATUS"; fi\n'
    )
    php.chmod(0o755)
    invocations = tmp_path / "invocations"
    env = {
        **os.environ,
        "PATH": f"{tmp_path}:{os.environ['PATH']}",
        "INVOCATIONS": str(invocations),
        "FIRST_CASE": first,
        "CASE_STATUS": str(case_status),
    }
    result = subprocess.run([runner, "--host"], cwd=tmp_path, env=env, capture_output=True, text=True)
    expected = [explicit, first] if case_status else [explicit, first, second]
    assert result.returncode == case_status, result.stderr
    assert invocations.read_text().splitlines() == expected
    assert result.stdout.splitlines()[:len(expected)] == [f"Running {path}" for path in expected]
    assert ("Passed 3 PHP runtime tests" in result.stdout) == (case_status == 0)
