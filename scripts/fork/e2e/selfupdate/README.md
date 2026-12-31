# End-to-end test of the self-update

Builds test packages of a commit with `scripts/fork/build/package.sh --test-build`, installs `3.0.0-beta.1` from its
ZIP and updates it over HTTPS to `3.0.0-beta.2` through the web interface, the CLI and the API, then to `3.0.0`.
The update server is a throw-away one: own CA, own root and release keys, the package behind a redirect to a second host. The
installation is pointed at it through `user_code/bootstrap.php` and `user_code/cacert.pem`; the shipped code is not
changed. `3.0.0-beta.2` and `3.0.0` are built from a dangling commit which adds one database column, so that the update
has to migrate.

```bash
PANOPTICON_FORKBUILD_IMAGE=sha256:... scripts/fork/e2e/selfupdate/run.sh --app-image=IMAGE [--work=DIR] [--commit=SHA]
```

`--app-image` provides Apache and PHP only (a fork production image will do); its program files are hidden by the
installation under test. Packages in `--work` are reused when they were built from the same commit.

Key generation, signing and the choice of the channel are `keygen()`, `sign()` and `channelOf()` in `lab.php`, the
root-signed key list is its `delegate` command; what the
installation is told about the channel is `configure_installation` in `run.sh`.

Covered key list scenarios: a change of the release key without an application update, revocation, a replayed older
list, takeover by the reserve root and refusal of the retired main root afterwards, an expired and an altered list.
With `PNPT_SU_KEEP=1` the lab keeps running after the run for diagnosis.

Covered refusals (each through `selfupdate:run`, the installation must stay as it was): foreign key, wrong signature,
modified package, older metadata, expired metadata, aborted download, server gone. A stable installation is not offered
a beta. Not covered here: the Docker images (self-update is refused there) and web servers other than Apache.
