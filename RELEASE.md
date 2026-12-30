# Packaging Library

Use Node 24, npm 11, Python 3.11 or later and GNU tar. Run the package command from a clean checkout with the app version recorded in `appinfo/info.xml` and `package.json`.

For a stable release, set `NEXTCLOUD_SIGNING_PRIVATE_KEY` and `NEXTCLOUD_SIGNING_CERTIFICATE` to the signing files outside the checkout. Run:

```sh
npm run package:release -- --signed
```

The sign step runs Nextcloud’s `occ integrity:sign-app`. Set `NEXTCLOUD_CONTAINER` if your signing container has a name other than `nextcloud`. A prerelease can be built with `npm run package:release`. Stable packages require a signature.

The packager installs locked dependencies, validates translations, rebuilds frontend assets and checks them against the commit. It stages tracked app files, creates a reproducible archive with one top-level `library/` directory, and writes its SHA-256 checksum, SPDX inventory and provenance to `dist/`. To audit those files again, run `npm run audit:release-package`.
