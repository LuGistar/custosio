# Custosio API — Self-update

> Part of the Custosio JSON API. Back to [overview.md](./overview.md).

The Self-update endpoints expose Custosio's own integrated update mechanism — the same
flow that the **System ▸ Self-update** page drives — over the JSON API. They are the
counterpart of `src/Controller/Selfupdate.php`.

> **All four endpoints require an authenticated super-user.** Non-super tokens receive
> `403 auth.forbidden`. This is enforced on every handler with no exceptions.

The endpoints map to the four steps of the legacy upgrade flow:

1. `GET /v1/selfupdate` — query state. Returns the installed version and the latest
   available version. No side effects (the update channel is hit only when the on-disk
   cache is stale, or `?force=1` is passed).
2. `GET /v1/selfupdate/download` — download the update package into the local staging
   area (`<APATH_TMP>/update.zip`).
3. `GET /v1/selfupdate/install` — extract the staged package over `APATH_ROOT`,
   invalidate OPcache for the replaced PHP files, and clear precompiled Blade templates.
4. `GET /v1/selfupdate/postinstall` — run the database schema update and post-update
   bookkeeping (default tasks check, obsolete-file cleanup, cache invalidation).

The four endpoints are intended to be called **in that order**. `install` returns
`409 selfupdate.not_downloaded` if step 2 has not run.

Step 4 is mandatory. `install` pauses the scheduled tasks before it replaces any file, and they stay paused until
`postinstall` succeeds. This is also the case when `install` fails.

Self-update only works with signed update information (`update.json` plus `.minisig`, see `docs/fork/22_SELFUPDATE.md`).
While no update information URL and public key are configured nothing is requested, `GET /v1/selfupdate` reports
`configured: false`, and `download` returns `409 selfupdate.not_configured`. `download` and `install` reload and verify
the update information first; a package is only installed when its size and SHA-256 checksum match the signed values.

Like the web interface, `download` and `install` refuse to run under Docker (`409 selfupdate.docker`).

The configuration key `update_channel` chooses the releases: empty (default: stable releases; an installed
pre-release also gets pre-releases), `stable`, `beta` (pre-releases and stable releases) or `off`. With `off` nothing
is requested, `GET /v1/selfupdate` reports `configured: false`, `download` returns `409 selfupdate.not_configured`,
and a package which was already downloaded is not installed. `GET /v1/selfupdate` reports the channel in effect
(`stable`, `beta` or `off`) as `update_channel`.

## `GET /v1/selfupdate`

Returns the current self-update status.

```http
GET /api/v1/selfupdate HTTP/1.1
Authorization: Bearer ...
```

Query parameters:

| Param   | Type | Notes                                                             |
|---------|------|-------------------------------------------------------------------|
| `force` | int  | Set to `1` to bust the update cache before reading (default `0`). |

Response:

```json
{
  "success": true,
  "data": {
    "installed_version":  "3.0.0-beta.1",
    "configured":         true,
    "update_channel":     "beta",
    "latest_version":     "3.0.0-beta.2",
    "has_update":         true,
    "release_date":       null,
    "release_notes_url":  "https://updates.example.org/panopticon/3.0.0-beta.2.html",
    "release_notes":      "* Lots of bug fixes",
    "download_url":       "https://updates.example.org/panopticon/panopticon-3.0.0-beta.2.zip",
    "loaded_update":      true,
    "stuck":              false,
    "error":              null
  }
}
```

| Status | Code                       | Notes                                                 |
|--------|----------------------------|-------------------------------------------------------|
| 200    | —                          | Success.                                              |
| 401    | `auth.invalid_token`       | Missing/invalid token.                                |
| 403    | `auth.forbidden`           | Not a super-user.                                     |

`release_date` is always `null`; the signed update information has none. `error` is `null` or one of these codes; a
problem with the update information is not an HTTP error. `stuck` is `true` whenever `error` is set.

| `error`               | Meaning                                                                                |
|-----------------------|----------------------------------------------------------------------------------------|
| `unsupported_version` | The installed version is a development build.                                          |
| `sodium_missing`      | The PHP `sodium` extension is not available.                                           |
| `unreachable`         | The key list, update metadata, or a detached signature could not be downloaded or exceeded its limit.               |
| `invalid_signature`   | The signature does not match.                                                          |
| `unknown_key`         | Signed with a key this installation does not trust.                                    |
| `invalid_metadata`    | Signed, but not in the expected format.                                                |
| `wrong_channel`       | A version number contradicts its channel.                                              |
| `issued_in_future`    | Issued more than 24 hours in the future; check the server clock.                       |
| `rollback`            | Older than information accepted before.                                                |
| `expired`             | Past its expiry date.                                                                  |
| `storage_error`       | The database or cache could not be used.                                               |
| `php_too_old`         | The offered release needs a newer PHP version.                                         |
| `keys_invalid`      | The key list format, root key, or signature was rejected. |
| `keys_rollback`     | The key list is older or from a superseded root. |
| `keys_expired`      | The key list has expired. |
| `upgrade_step_required` | Install a compatible intermediate version first. |
| `db_too_old`        | The offered release requires a newer database server. |

## `GET /v1/selfupdate/download`

Downloads the latest release archive into the local staging area. The response carries
`path` (the **basename** of the staged file — server paths are not leaked), `size`, and
`sha256` so a caller can verify the package.

```http
GET /api/v1/selfupdate/download HTTP/1.1
Authorization: Bearer ...
```

```json
{
  "success": true,
  "data": {
    "path":   "update.zip",
    "size":   8123456,
    "sha256": "f2c1…"
  },
  "message": "Update package downloaded successfully."
}
```

| Status | Code                              | Notes                                                            |
|--------|-----------------------------------|------------------------------------------------------------------|
| 200    | —                                 | Package staged.                                                  |
| 401    | `auth.invalid_token`              |                                                                  |
| 403    | `auth.forbidden`                  | Not a super-user.                                                |
| 409    | `selfupdate.no_update_available`  | `hasUpdate()` returned false. Call `/v1/selfupdate` first.       |
| 409    | `selfupdate.not_configured`       | No update information URL and public key are configured.         |
| 409    | `selfupdate.unverifiable_package` | Update information rejected (code in `message`), or wrong file.  |
| 409    | `selfupdate.docker`               | Running under Docker.                                            |
| 502    | `selfupdate.download_failed`      | Network error or update channel unreachable.                     |

Audit: `selfupdate.download`, `details: {from_version, to_version, size}`.

## `GET /v1/selfupdate/install`

Installs the previously-downloaded package: extracts the ZIP over the application root,
invalidates OPcache, and clears compiled Blade templates. Implemented by
`Model\Selfupdate::performInstall()`, which is also used by the legacy controller.

```http
GET /api/v1/selfupdate/install HTTP/1.1
Authorization: Bearer ...
```

```json
{ "success": true, "data": null, "message": "Update package installed successfully." }
```

Scheduled tasks are paused now. Call `/v1/selfupdate/postinstall` to complete the update.

| Status | Code                          | Notes                                                            |
|--------|-------------------------------|------------------------------------------------------------------|
| 200    | —                             | Package extracted and OPcache invalidated.                       |
| 401    | `auth.invalid_token`          |                                                                  |
| 403    | `auth.forbidden`              | Not a super-user.                                                |
| 409    | `selfupdate.not_downloaded`   | No staged package; call `/v1/selfupdate/download` first.         |
| 409    | `selfupdate.package_mismatch` | The staged file does not match the release checksum.             |
| 409    | `selfupdate.docker`           | Running under Docker.                                            |
| 500    | `selfupdate.install_failed`   | Extraction failed (corrupt ZIP, no write permission, …).         |

Audit: `selfupdate.install`, `details: {from_version, to_version}`.

> **The server replaces its own running PHP files.** The very next HTTP request runs on
> the new code. Some PHP-FPM setups need an explicit pool reload before the swap is
> visible; that's an operational concern outside the API's control.

## `GET /v1/selfupdate/postinstall`

Runs the post-install bookkeeping: database schema update, default task check, obsolete
file/folder cleanup, and cache pool invalidation. Safe to call repeatedly.

This step is required after `install`. When it succeeds it lifts the pause of the scheduled tasks.

```http
GET /api/v1/selfupdate/postinstall HTTP/1.1
Authorization: Bearer ...
```

```json
{ "success": true, "data": null, "message": "Post-installation completed successfully." }
```

| Status | Code                              | Notes                                                       |
|--------|-----------------------------------|-------------------------------------------------------------|
| 200    | —                                 | Post-install ran cleanly.                                   |
| 401    | `auth.invalid_token`              |                                                             |
| 403    | `auth.forbidden`                  | Not a super-user.                                           |
| 500    | `selfupdate.postinstall_failed`   | Schema migration or cleanup failed; see message.            |

Audit: `selfupdate.postinstall`, `details: {from_version}`.

## Audit events

| Event                     | Triggered by                                |
|---------------------------|---------------------------------------------|
| `selfupdate.info`         | `GET /v1/selfupdate`                        |
| `selfupdate.download`     | `GET /v1/selfupdate/download` (on success). |
| `selfupdate.install`      | `GET /v1/selfupdate/install` (on success).  |
| `selfupdate.postinstall`  | `GET /v1/selfupdate/postinstall`.           |

`details` always includes `from_version` (the running version at the time of the call)
and, where known, `to_version` (the target version from the update channel).

## Tests

The integration suite covers the **forbidden-for-non-super** case for every endpoint
(the master-plan-mandated test) plus the **401-without-token** case. The happy paths for
`download` / `install` / `postinstall` are **not** integration-tested because they touch
the outbound network, the local filesystem under `APATH_ROOT`, and may replace running
PHP files. `Info` is also skipped at the happy-path level because it consults a
network-backed cache; the failure-path tests cover its auth wiring.

## See also

- [overview.md](./overview.md) — cross-cutting concerns (auth, envelope, error codes).
- [`../openapi.yaml`](../openapi.yaml) — machine-readable OpenAPI 3.1 specification.
