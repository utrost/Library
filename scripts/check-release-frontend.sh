#!/usr/bin/env bash
# Both packagers run this immediately after a clean locked install and build.
set -euo pipefail
git diff --exit-code HEAD -- js css lib/Service/FrontendAssets.php >/dev/null || {
    echo 'The locked build differs from the release commit. Review and commit the regenerated assets.' >&2
    exit 1
}
if [[ -n "$(git ls-files --others --exclude-standard -- js css lib/Service/FrontendAssets.php)" ]]; then
    echo 'The release build generated untracked assets.' >&2
    exit 1
fi
