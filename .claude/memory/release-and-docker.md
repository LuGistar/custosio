# Release and Docker

## Release Process

Panopticon deviates from the generic Akeeba release-workflow recipe. The upstream build file and its publish targets were removed in the fork. Build the package with `scripts/fork/build/package.sh` and follow `docs/fork/29_RELEASE_HOWTO.md`; see the `panopticon-release` skill.

## Docker

Docker detection via absence of `src/.not_docker` file.

When asked to build or test the Docker image, read `assets/Docker Build.md` first — it describes the upstream procedure (the GHCR publish steps there target the archived upstream registry and must NOT be used in the fork; publishing is described in `docs/fork/29_RELEASE_HOWTO.md`) including prerequisites, local testing with `docker-compose.override.yml`, tagging conventions, and multi-arch Buildx commands.
