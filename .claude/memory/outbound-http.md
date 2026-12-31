# Outbound HTTP

**Always** get a Guzzle client from `$container->httpFactory->makeClient()`. Never write `new Client()`. The factory pushes the forbidden-IP-ranges middleware (GHSA-6234-p3mh-7j3x) onto the handler stack, so every call site inherits SSRF protection for free; a hand-built client has none.

- Need a custom handler stack? Pass it as the `$stack` **parameter**. Passing a `handler` key in `$clientOptions` replaces the whole stack, drops the guard, and now throws a `LogicException`.
- `tests/Unit/Architecture/NoDirectGuzzleClientTest.php` enforces this.
- Writing a non-HTTP outbound connection (raw socket, another protocol) that no factory can wrap? Resolve once with `ForbiddenIpRanges::resolveForConnection()` (name from `canonicalHost()`), refuse if any address is forbidden or there is none, and connect to those addresses only. `resolveHost()` is the wider lookup, for checking a host somebody else connects to (saving, HTTP proxies).
- Direct requests (and `socks4://` / `socks5://` proxies) are pinned to the checked addresses (`CURLOPT_RESOLVE`), so a test must give its host names addresses, or expect a `ConnectException`; see `PinnedConnectionTest::seed()`. HTTP proxies and `socks4a`/`socks5h` are not pinned.
- Never add the `+` prefix to a pin: the entry would expire and cURL would look the name up again during a long request. The entry is therefore permanent in reused handles; `HttpFactory` removes it before an unpinned request to the same host and port.
- Without `ext-sockets` the connection addresses come from the hosts file, else IPv4, else DNS AAAA; `nsswitch` sources other than these are not used.
- Exceptions and log messages must not contain a URL's query: Akeeba Backup API v2 carries the secret there. Use `UriRedactor::redactUriForMessage()`.


## Guzzle 8 strictness

- Only `ResponseException` (and its subclasses) has `getResponse()`; `hasResponse()` is gone. Type rejection handlers as `Throwable`: network failures are not `RequestException`s.
- Header values and `auth` elements must be strings; `form_params` must not contain objects. Cast values coming from site configuration or from a site's JSON replies.

**Why:** Guzzle 7 cast or tolerated these; Guzzle 8 throws, and only when the odd value actually shows up at run time.

**How to apply:** when writing request options or exception handling, cast to the documented type at the call site and cover the odd input with a `MockHandler` test (see `tests/Integration/Library/Http/GuzzleEightCompatibilityTest.php`).
- Libraries may create their own clients. `akeeba/json-backup-api` does: use `GuardedBackupApiClient`, never `HttpClientGuzzle`.
