# Signature fixtures: TEST KEYS ONLY

Made with minisign 2.0.1 (official win64 binary) and throw-away TEST keys whose private halves were never committed.
Nothing here is a release or a release key.

| File | Contents |
|------|----------|
| `test-key-a.pub`, `test-key-b.pub`, `test-key-c.pub` | public TEST keys: active, reserve, unknown |
| `update.json` | signed test metadata |
| `update.signed-by-*.minisig` | signatures as minisign writes them on Windows (CRLF) |
| `update.signed-by-a.lf.minisig` | the signature of key A with the line endings converted to LF |
| `update.legacy-format.minisig` | the legacy format (`minisign -S -l`), which must be refused |

To make new ones: `minisign -G -E -W -p key.pub -s key.key`, then `minisign -S -s key.key -m update.json`.
