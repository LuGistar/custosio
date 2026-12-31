# Building the package

A reproducible ZIP without the build files of the original project, without any publish path and without network access
in the packaging phase. Nothing is ever published automatically, see [29_RELEASE_HOWTO.md](29_RELEASE_HOWTO.md).

## Usage

```bash
export PANOPTICON_FORKBUILD_IMAGE=sha256:<full local image ID>
# Release build
bash scripts/fork/build/package.sh --commit=<SHA> --version=3.0.0-beta.1 --out=<directory>
# Test build
bash scripts/fork/build/package.sh --test-build --commit=<SHA> --version=3.0.0-beta.1 --out=<directory>
bash scripts/fork/build/verify-zip.sh <directory>/panopticon-3.0.0-beta.1.zip 3.0.0-beta.1
```

| | Release build (no switch) | Test build (`--test-build`) |
|---|---|---|
| Versions | `X.Y.Z`, `X.Y.Z-alpha.N`, `-beta.N`, `-rc.N` | also `X.Y.Z-fork.N` |
| `TrustAnchor` with placeholders, or fewer than two root keys | refused (`check-release-anchor.php`) | allowed |
| `build-info` | `build: release`, `release_eligible: yes` if the tools are clean and match | `build: test`, never release eligible |

* Other versions end with exit code 2. The dotted form is required (`beta.1`, not `beta1`).
* `PANOPTICON_FORKBUILD_IMAGE` must be a full `sha256:` image ID. It is used with `--pull never`.
* Output: `panopticon-<version>.zip`, `.filelist.txt`, `.manifest.txt`, `.build-info.txt`. Existing files are not
  overwritten.
* `PANOPTICON_FORKBUILD_KEEP=1` keeps the internal Docker volume.
* `package.sh` does not build Docker images, see `assets/Docker Build.md`.

## How it works

1. The commit is exported into a fresh Git directory inside a container without network.
2. Phase 1 (online, no scripts): `composer install --no-dev --no-scripts --no-plugins` and `npm ci --ignore-scripts`
   against the lock files.
3. Phase 2 (offline): language and CSS checks, autoloader, front-end assets, packaging.
4. The ZIP and the file list are read from the volume; the container has no writable host mount.

`package-rules.txt` is an allow list with exclusions. Entries are sorted, all modification times are the commit time and
permissions are fixed, so that two builds of one commit are identical.

## Verification

`verify-zip.sh` runs in a container without network. It checks the structure and physical layout of the ZIP, the
contents against the Git objects of the build commit and against the build manifest, `vendor/` against
`composer.lock`, `php -l` for all application files and `cli/panopticon.php list`. `verify-selftest.sh <zip>` mutates
copies of the ZIP and requires every mutation to be rejected. `static-check.sh` checks the build scripts for network,
upload and publish commands.

## Limits

The manifest comes from the same build as the ZIP and is not signed: it detects changes after the build, not a faulty
build. Before a release, build the same commit again in a fresh environment and compare the SHA-256 of both ZIPs. Files
below `vendor/<package>/` are not checked against an independent source. TinyMCE language packs are not included.
