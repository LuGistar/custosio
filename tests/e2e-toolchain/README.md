# Local E2E toolchain

The two suites share one pinned @playwright/test installation. Install the lockfile with
`npm ci --ignore-scripts --no-audit --no-fund`. Run the tooling checks with `npm test`.
The suite configuration forces one worker, zero retries and no fully parallel mode.
Traces and screenshots are retained on failure.

The exec proxy is a per-run component and must receive full container IDs resolved by
the trusted host from a fresh, isolated Compose lab. Give it only the fixture targets
(php and db for the browser suite, php for the installation suite). The daemon socket
belongs only to the proxy. The proxy has no network and exposes a Unix socket on a per-run volume shared only with the runner. PHP and DB share a separate internal Compose network with the runner. Stop the proxy with the lab. Only trusted
fixtures should share its network. A client on that network can issue commands in
the allowed lab containers, including root commands needed by the installation tests.
Lab containers must have no daemon socket, sensitive bind mounts, credentials,
privileged capabilities or host namespace access.

Before any daemon-backed run, independently review the HTTP transport and allowlist,
including Docker CLI negotiation, exec stdin, detached exec, denial of unrelated
container and exec IDs, connection handling and response filtering. The Node tests
exercise the authorization logic and page observer without connecting to Docker.

`run.sh` provides the host helper functions used by the two suites. `e2e_prepare_images`
builds the proxy and runner targets before the matrix. `e2e_playwright` checks the
Compose project and internal network, creates a private Unix socket volume, mounts
the inputs and result directory, and tears down its proxy on exit.

The Playwright and Docker CLI image digests were verified using the public
Microsoft Artifact Registry and Docker Hub registry manifest endpoints. The
Compose plugin is shipped by the pinned Docker CLI image.
