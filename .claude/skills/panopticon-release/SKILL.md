---
name: panopticon-release
description: Use when building or releasing Panopticon in the community fork. The upstream build and publish chain was removed; this skill only points to the fork build (package.sh) and the release guide in docs/fork/29_RELEASE_HOWTO.md.
---

# Panopticon Release (community fork)

The upstream release chain (build-tool targets `git-app`, `all`, `release`, `update`, `updatejson`, GitHub/FTP/SFTP upload to getpanopticon.com, ghcr.io push) was removed from the fork. Do NOT recreate it and do NOT look for it in older revisions to re-enable it. The previous skill text stays available in the Git history.

## What to do instead

1. Build a package locally and offline-isolated: `scripts/fork/build/package.sh --test-build --version=3.0.0-alpha.N` (needs Docker and `PANOPTICON_FORKBUILD_IMAGE`, the reviewed local image ID; see `docs/fork/15_FORK_BUILD.md`). The result is `panopticon-<version>.zip` plus filelist, manifest and build-info.
2. Verify it: `scripts/fork/build/verify-zip.sh` (and `verify-selftest.sh` for the checker itself), as described in `docs/fork/15_FORK_BUILD.md`.
3. Run the new-installation test with that ZIP: `composer test:install -- --zip=<path>` (`tests/Installation/README.md`).
4. Release, tagging and publishing: only according to `docs/fork/29_RELEASE_HOWTO.md` and only after explicit approval of the project owner. There is no automated publish path in this repository.

Rules: no push, no upload, no registry login, no public release without owner approval. A passing test is only valid for the exact commit that was built.
