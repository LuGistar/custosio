#!/usr/bin/env python3
"""Structure check for docs/fork/TASKS.csv and TEST_MATRIX.csv (P01-04).

Quote-aware (stdlib csv, delimiter ';', quote '"'), UTF-8 BOM tolerated, read-only.
It checks structure only: field counts, unique IDs, known status values and that a PASS
carries a commit and evidence. It does NOT prove that a PASS is real.
"""
import csv
import io
import sys
from pathlib import Path

SPECS = {
    "TASKS.csv": dict(
        header="id;phase;priority;title;depends_on;role;acceptance;test_ids;status;owner;reviewer;branch;commit;evidence;notes",
        status_col="status",
        statuses={"DISCOVERED", "IN_PROGRESS", "REVIEW", "DONE", "BLOCKED", "CANCELLED"},
        pass_status="DONE", pass_needs=("evidence",),
    ),
    "TEST_MATRIX.csv": dict(
        header="id;gate;priority;type;required_when;area;procedure;expected;status;commit;environment;evidence;reviewer;notes",
        status_col="status",
        statuses={"NOT_RUN", "PASS", "FAIL", "BLOCKED", "NOT_APPLICABLE"},
        pass_status="PASS", pass_needs=("commit", "evidence"),
    ),
}


def check_text(name, text):
    """Return a list of error strings for the CSV content of file `name`."""
    spec = SPECS[name]
    errors = []
    if text.startswith("\ufeff"):
        text = text[1:]
    if "\r" in text.replace("\r\n", ""):
        errors.append("bare CR line ending")
    rows = list(csv.reader(io.StringIO(text, newline=""), delimiter=";", quotechar='"', strict=True))
    if not rows:
        return ["empty file"]
    header = rows[0]
    if ";".join(header) != spec["header"]:
        errors.append("unexpected header: " + ";".join(header))
        return errors
    width = len(header)
    col = {h: i for i, h in enumerate(header)}
    seen = set()
    for number, row in enumerate(rows[1:], start=2):
        if not row:
            errors.append(f"row {number}: empty line")
            continue
        if len(row) != width:
            errors.append(f"row {number} ({row[0]}): {len(row)} fields, expected {width}")
            continue
        rid = row[0]
        if not rid.strip():
            errors.append(f"row {number}: empty id")
        if rid in seen:
            errors.append(f"row {number}: duplicate id {rid}")
        seen.add(rid)
        status = row[col[spec["status_col"]]]
        if status not in spec["statuses"]:
            errors.append(f"row {number} ({rid}): unknown status {status!r}")
        if status == spec["pass_status"]:
            for need in spec["pass_needs"]:
                if not row[col[need]].strip():
                    errors.append(f"row {number} ({rid}): status {status} without {need}")
    return errors


def main(argv):
    root = Path(argv[1]) if len(argv) > 1 else Path(__file__).resolve().parents[2] / "docs" / "fork"
    failed = False
    for name in SPECS:
        try:
            text = (root / name).read_text(encoding="utf-8")
        except (OSError, UnicodeError) as exc:
            print(f"{name}: cannot read: {exc}", file=sys.stderr)
            return 2
        errors = check_text(name, text)
        for error in errors:
            print(f"{name}: {error}", file=sys.stderr)
        failed = failed or bool(errors)
        if not errors:
            print(f"{name}: OK (structure only)")
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
