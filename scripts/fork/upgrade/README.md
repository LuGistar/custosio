# Upgrade test: 2.6.0 with existing data to a fork package

Covers INS-02 (upgrade), INS-03 (failing upgrades) and BKP-02 (backup and restore) in throw-away containers on an
internal network. All data is synthetic.

```bash
scripts/fork/upgrade/run.sh --zip=<release>/panopticon-<version>.zip --commit=<SHA> --version=<version>
    [--db=mariadb:11.4,mysql:8.0] [--cases=zip,backup,failure,docker] [--log-dir=DIR] [--image=<fork Apache image>]
```

* The ZIP's `build-info.txt` must sit next to it; commit, version and checksum are checked.
* The old installation is built from the Git tag `2.6.0` with that tag's lock files. It is **not** the published
  package: it keeps development files the release tooling strips. Only this build needs the network.
* The Docker route needs the fork's Apache image (default `panopticon-fork-prod-apache:acc<SHA8>`) and builds the old
  image from the tag's own Dockerfile.
* `--db` names the database of the existing installation. With MySQL, the Docker route starts 2.6.0 on it and the new
  stack on the database of the shipped Compose file (MySQL 8.4), so the data is converted; with MariaDB both use it.
* `PNPT_B3_CACHE` keeps the built 2.6.0 tree between runs.
* Exit 1 means at least one FAIL line; see `summary.*.txt` in the log directory.

The "connected Joomla site" is a stand-in (`stub.php`) which accepts exactly one token. It shows that the stored URL
and token are still used after the upgrade; it does not test a real Joomla site or connector.

The harness resets and removes its own disposable Docker projects and data (prefix `PNPT_B3_PREFIX`, default `pnpt-u260`).

## The documented commands

`verbatim.py` takes the bash blocks out of `INSTALL.md` and `UPGRADE.md` of the given commit and runs them: new Docker
installation with backup and restore, Docker upgrade in the same project and the way back, and the ZIP database
commands. Every replaced placeholder is printed as `SUBST`, every manual step as `EDIT`, what did not run as `NOTRUN`.
It uses the fixed container names of the shipped Compose files, so it needs a Docker host without them.
