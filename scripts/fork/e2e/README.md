# End-to-end lab: central server and Joomla connector

Runs this working tree as the central server against real Joomla sites with a connector package, in disposable
containers, and checks the results through the REST API, the CLI, the real task runner and the site itself.

```bash
scripts/fork/e2e/run.sh --zip=/path/pkg_panopticon.zip --zip-sha256=<hex> [--upstream=/path/pkg_panopticon-1.2.2.zip]
```

| Option | Meaning |
|---|---|
| `--matrix="5.4.12 6.2.2"` | Joomla versions (PHP 8.3 and 8.4). With scenario 4 the sites start on 5.4.11 / 6.2.1 and are updated by it, otherwise they start on the version named. |
| `--scenarios="1 2 4 3 5 6 8"` | Scenarios to run, in this order. 1 is needed by all, 2 by 3. Scenario 8: a site address which redirects to another host. Scenario 7 (the update default of a new site: patch installed unattended, major never) is not in the default list and runs alone: `--scenarios=7`. |
| `--upstream=ZIP` | Adds scenarios 1-3 with the official 1.2.2 package (scenario 7). Its SHA-256 is checked. |
| `--break=N` | Negative run: disturbs scenario N, which then has to fail. |
| `--product=COMMIT` | Application commit under test. Default: the last commit touching anything outside this directory. |
| `--log-dir=DIR` | Logs. Default: `$PNPT_E2E_CACHE/logs` (`~/.cache/pnpt-e2e`). |

Exit code 0 only if every expected check of the selected scenarios reported PASS.

## Testing another central server commit or connector package

The connector is whatever `--zip` names; `--zip-sha256` must match it (`sha256sum pkg_panopticon.zip`).

The central server is built from a commit, and the files outside `scripts/fork/e2e` in the worktree must equal that
commit (the run stops with exit code 2 otherwise). To test a commit which does not contain this lab, check it out in a
worktree of its own and put the lab into it; nothing has to be committed:

```bash
git worktree add --detach ../panopticon-e2e-run <commit>
git -C ../panopticon-e2e-run checkout <harness-commit> -- scripts/fork/e2e
../panopticon-e2e-run/scripts/fork/e2e/run.sh --product=<commit> --zip=/path/pkg_panopticon.zip --zip-sha256=<hex> \
	--upstream=/path/pkg_panopticon-1.2.2.zip
```

Once the lab is part of the branch under test, `--zip` and `--zip-sha256` are enough. The log names the product commit,
the lab commit (`uncommitted` counts the added files) and the package hashes. A new commit is built once, with network
access, and kept as `central-<commit>.tar` in the cache directory.

## Scenarios

1. Add a site and test the connection; wrong token, wrong path and unknown host; no secret in output or logs.
2. Site information and extension list.
3. Extension update from a local feed: scheduled detection, feed errors, queued installation.
4. Core update: scheduled detection and real installation from the official signed update metadata and package.
5. Core file checksums: nothing without a source; local HTTPS source; a changed core file is reported.
6. Unreachable site: error state and recovery.

## Isolation

Network access is only used by the preparation: image builds and pulls, `composer install`, and downloading the
official Joomla packages (GitHub release digests) and update metadata. Everything else runs on a Docker network marked
`internal`, without published ports. The host names `update.joomla.org`, `downloads.joomla.org` and others resolve to
a local server with a throwaway CA which only the lab containers trust; its request log is kept. Mail is off.
Passwords and tokens are random per run and are never passed as process arguments. All containers, the network and the
volume are named `pnpt-e2e-<run>-*` and removed on exit, also on INT and TERM. A forced kill (SIGKILL, ending the process tree on Windows) cannot be
handled and leaves them behind; remove everything matching the run's prefix then.

## Controlled clock

The installed schedule is left as it is. Each tick runs `task:run` with the central server (libfaketime) and its
database sessions (`init_connect`) 16 minutes further ahead. The site's clock cannot be changed: scenario 3 takes
seven hours off Joomla's own "last checked" stamps instead, so that the site's six hour update cache expires. The
output also shows what a fetch within that time offers.

## Requirements and limits

Docker, Git Bash or a Linux shell, git, and the `panopticon-fork-dev:local` image (built if missing). The web server
of the central application is PHP's built-in one. Not covered: WordPress, PostgreSQL, Akeeba Backup and Admin Tools,
mail delivery, the web interface, adding a site through the REST API (it makes no connection test).

Scenario 4 mirrors the live signed update metadata. Once Joomla publishes a newer stable release in one of the two
series, the offered version no longer is the one in the matrix and `4-detected` fails until the versions in `run.sh`,
`scenarios.sh` and `prepare.php` are raised.
