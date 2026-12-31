# Self-update: signed update information

The built-in update address is `https://updates.luluksa.de/panopticon/v1/central/update.json`
(`src/Library/SelfUpdate/TrustAnchor.php`), next to the public keys of the owner's main and reserve root. Self-update
is therefore **on**: the application requests the update information from that address, and until signed files are
published there it can only report an error. An anchor with placeholder or unusable keys turns self-update off
(nothing is requested or cached, the page says that it is not configured) and makes a release build fail. Upstream feeds must not be used; their packages are upstream builds, not
releases of this fork. Trust model and keys: `28_UPDATE_TRUST.md`; publishing: `29_RELEASE_HOWTO.md`.

## Files on the update server

The two root keys are ordered by rank. A root signs the release-key list in the shared registry at `https://updates.luluksa.de/panopticon/v1/keys.json`. Its detached signature is `keys.json.minisig`. Installations only accept release metadata signed by a key in that list. The key list and both signatures have a 4 KiB limit each.

`update.json` and `update.json.minisig` next to it (same address plus `.minisig`):

```json
{
  "schema": 1, "product": "panopticon-community-central",
  "issued": "2027-01-10T12:00:00Z", "expires": "2027-04-10T12:00:00Z",
  "releases": [
    {
      "channel": "beta", "version": "3.0.0-beta.1",
      "download": "https://github.com/OWNER/REPO/releases/download/v3.0.0-beta.1/panopticon-3.0.0-beta.1.zip",
      "sha256": "<64 hexadecimal characters>", "size": 12345678, "php_min": "8.3.0",
      "info_url": "https://updates.example.org/panopticon/3.0.0-beta.1.html",
      "notes": "Markdown"
    }
  ]
}
```

Sign the key list using the applicable offline root key and sign the release metadata using the current release key. Upload each document and its detached signature unchanged.

Rules the application enforces:

- HTTPS only, also after redirects. The package may redirect to another host (GitHub release assets do); its size and
  SHA-256 come from the signed file. Serve `update.json` and its signature without a redirect. `update.json` is limited to 64 KiB, the signature to 4 KiB, the package to its
  signed size.
- The signature (prehashed Ed25519) must come from a trusted key. The legacy minisign format is refused.
- Every field shown above is required except `info_url`. Each release version must be unique. Multiple releases per channel are allowed, and `releases` may be empty after a recall.
- Optional `upgrade_from` and `db_min` constrain which releases can be offered. When a higher release is incompatible, the updater can offer a compatible intermediate release.
- `issued` at most 24 hours in the future and never older than the newest value accepted before (stored in
  `#__akeeba_common`, key `selfupdate.issued`). `expires` after `issued`, at most 120 days later, not yet reached.
- Versions: `X.Y.Z` in the `stable` channel, `X.Y.Z-beta.N` or `X.Y.Z-rc.N` (with the dot) in the `beta` channel.
  An installed `X.Y.Z-alpha.N`, `-beta.N` or `-rc.N` is offered both channels, a stable installation only `stable`.
  Alphas are never listed in `update.json`. Other installed versions (e.g. `dev`, `-fork.N`) do not update themselves.
- The information is cached for 6 hours (an unusable result for 5 minutes) and verified again on every use. It is
  reloaded before every download and every installation.
- The package is stored in the application's `tmp` directory only, and hashed again right before it is extracted (web,
  API and CLI).
- The PHP extension `sodium` is required. There is no fallback.

Problems are reported as a code (`assets/api/docs/selfupdate.md`) in the web interface, the CLI, the API, MCP and the log.
For `unreachable` and `storage_error` the `selfupdate` log also names the exception class and the HTTP status, never the
address query, the server's answer or the exception message.

## Update channel

System Configuration, Automation tab (Super Users only), `php cli/panopticon.php config:set update_channel <value>`,
or the environment variable `PANOPTICON_UPDATE_CHANNEL`.

| Value | Installed version is stable | Installed version is alpha, beta or RC |
|---|---|---|
| empty (default) | stable releases | pre-releases and stable releases |
| `off` | no update check | no update check |
| `stable` | stable releases | stable releases |
| `beta` | pre-releases and stable releases | pre-releases and stable releases |

A stable installation is offered a pre-release only after somebody set `beta`. With `off` nothing is requested by the
web interface, CLI, API, MCP or the scheduled task, and a downloaded package is not installed; there is then no notice
about security updates either. `selfupdate:cleanup` still works. There is no downgrade: after switching a pre-release
to `stable`, it stays until a higher stable release exists. Unknown values are rejected, or ignored when they come
from the environment (the default then applies, so check the spelling of `off`). The channel only filters the
releases; verification is unchanged.

## Firewall

An installation behind an outbound filter needs HTTPS access to `updates.luluksa.de`, `github.com` and
`release-assets.githubusercontent.com`.

Docker installations are updated by replacing the image, not by self-update.

## Own or test update server

Create `user_code/bootstrap.php` (survives updates):

```php
<?php
defined('AKEEBA') || die;

$container = \Akeeba\Panopticon\Factory::getContainer();

$container->primaryUpdateUrl = 'https://updates.example.org/update.json';
$container->updateKeysUrl = 'https://updates.example.org/keys.json';
// The second lines of the main and reserve minisign public key files, in that order.
$container->updateRootKeys = ['RW...', 'RW...'];
```

Set all three values together. The address and key overrides form a single configuration. Local development can set `LOCAL_DEVELOPMENT_UPDATES_URL`, `LOCAL_DEVELOPMENT_UPDATES_KEYS_URL` and `LOCAL_DEVELOPMENT_UPDATES_ROOT_KEYS`.

## Repairing unreadable update state

The `selfupdate` log identifies the affected row in `#__akeeba_common` as `selfupdate.issued` or `selfupdate.keys.<root-key-id>`. Back up the database, then verify the current `keys.json` and compare its counter with the value on the product website before proceeding. Replace `#__` with the installation's actual table prefix. Delete only the named row after confirming the verified key list and counter. Reopen Self Update and check that the valid state has been restored. Follow the trust model in `28_UPDATE_TRUST.md` for the manual verification steps.
