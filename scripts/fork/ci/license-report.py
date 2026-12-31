#!/usr/bin/env python3
"""Report the licenses declared in composer.lock (P01-04). Read-only, stdlib only.

Prints a summary per license and the packages without a declared license. Exit 1 only if a package has no
license entry at all (needs manual review), otherwise 0. This is NOT a legal review and not an SBOM.
"""
import collections
import json
import sys
from pathlib import Path

root = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(__file__).resolve().parents[3]
lock = json.loads((root / "composer.lock").read_text(encoding="utf-8"))
by_license = collections.defaultdict(list)
missing = []
for section in ("packages", "packages-dev"):
    for pkg in lock.get(section, []):
        licenses = pkg.get("license") or []
        if not licenses:
            missing.append(pkg["name"])
        for lic in licenses or ["(none)"]:
            by_license[lic].append(pkg["name"] + ("" if section == "packages" else " [dev]"))
for lic, names in sorted(by_license.items(), key=lambda kv: (-len(kv[1]), kv[0])):
    print(f"{len(names):4d}  {lic}")
if missing:
    print("Packages without a declared license: " + ", ".join(sorted(missing)), file=sys.stderr)
    sys.exit(1)
