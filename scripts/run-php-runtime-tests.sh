#!/usr/bin/env bash
set -euo pipefail

repo_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$repo_dir"

if (( $# == 0 )); then
    if command -v php >/dev/null; then
        set -- --host
    else
        set -- --docker
    fi
fi
if (( $# != 1 )) || [[ "$1" != --host && "$1" != --docker ]]; then
    echo "Usage: $0 [--host|--docker]" >&2
    exit 2
fi
if [[ "$1" == --docker ]]; then
    # This image includes the ZIP and XML extensions used by the reader and write-back tests.
    exec docker run --rm --pull=never --network=none -v "$repo_dir:/app:ro" -w /app \
        --entrypoint bash nextcloud:34.0.4-apache scripts/run-php-runtime-tests.sh --host
fi

php -r '
    foreach (["dom", "mbstring", "SimpleXML", "zip"] as $extension) {
        if (!extension_loaded($extension)) {
            fwrite(STDERR, "PHP runtime tests require the $extension extension\n");
            exit(1);
        }
    }
'

export LC_ALL=C
tests=(tests/batch_apply_explicit_item_ids.php tests/php/*_test.php)
for test_file in "${tests[@]}"; do
    printf 'Running %s\n' "$test_file"
    php "$test_file"
done
printf 'Passed %d PHP runtime tests\n' "${#tests[@]}"
