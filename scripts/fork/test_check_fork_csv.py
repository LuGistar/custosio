"""Tests for check_fork_csv.py (synthetic fixtures)."""
import unittest

from check_fork_csv import SPECS, check_text, main
from pathlib import Path

H = SPECS["TEST_MATRIX.csv"]["header"]


def row(**kw):
    cols = H.split(";")
    values = {c: "" for c in cols}
    values.update(id="X-01", status="NOT_RUN")
    values.update(kw)
    return ";".join(_q(values[c]) for c in cols)


def _q(v):
    return '"' + v.replace('"', '""') + '"' if (";" in v or '"' in v or "\n" in v) else v


class CsvTests(unittest.TestCase):
    def check(self, *rows, bom=True, eol="\n"):
        text = eol.join([H, *rows]) + eol
        return check_text("TEST_MATRIX.csv", ("\ufeff" if bom else "") + text)

    def test_valid_with_and_without_bom(self):
        self.assertEqual(self.check(row()), [])
        self.assertEqual(self.check(row(), bom=False), [])
        self.assertEqual(self.check(row(), eol="\r\n"), [])

    def test_quoted_semicolons_and_quotes_count_as_one_field(self):
        self.assertEqual(self.check(row(procedure="a; b; \"c\"; d", notes="x;y")), [])

    def test_unquoted_semicolon_is_rejected(self):
        bad = row().replace("NOT_RUN", "NOT_RUN;extra")
        self.assertTrue(any("fields" in e for e in self.check(bad)))

    def test_duplicate_id_and_unknown_status(self):
        errors = self.check(row(), row(status="MAYBE"))
        self.assertTrue(any("duplicate id" in e for e in errors))
        self.assertTrue(any("unknown status" in e for e in errors))

    def test_pass_needs_commit_and_evidence(self):
        self.assertEqual(len(self.check(row(status="PASS"))), 2)
        self.assertEqual(self.check(row(status="PASS", commit="a" * 40, evidence="docs/x.md")), [])

    def test_wrong_header(self):
        self.assertTrue(check_text("TEST_MATRIX.csv", "id;x\n"))

    def test_repository_files(self):
        root = Path(__file__).resolve().parents[2] / "docs" / "fork"
        self.assertEqual(main(["check", str(root)]), 0)


if __name__ == "__main__":
    unittest.main()
