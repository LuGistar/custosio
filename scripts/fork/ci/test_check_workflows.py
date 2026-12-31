"""Tests for check-workflows.py with synthetic workflow text."""
import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location("cw", Path(__file__).with_name("check-workflows.py"))
cw = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cw)

GOOD = """name: x
on:
  pull_request:
permissions:
  contents: read
jobs:
  a:
    runs-on: ubuntu-latest
    permissions:
      contents: read
    steps:
      - uses: actions/checkout@d23441a48e516b6c34aea4fa41551a30e30af803 # v6.1.0
"""


class T(unittest.TestCase):
    def test_good(self):
        self.assertEqual(cw.check("g.yml", GOOD), [])

    def bad(self, old, new):
        return cw.check("b.yml", GOOD.replace(old, new))

    def test_tag_not_sha(self):
        self.assertTrue(self.bad("@d23441a48e516b6c34aea4fa41551a30e30af803 # v6.1.0", "@v6 # v6"))

    def test_missing_comment(self):
        self.assertTrue(self.bad(" # v6.1.0", ""))

    def test_write_permission(self):
        self.assertTrue(self.bad("    permissions:\n      contents: read", "    permissions:\n      contents: write"))

    def test_extra_permission(self):
        self.assertTrue(self.bad("      contents: read\n    steps", "      contents: read\n      packages: read\n    steps"))

    def test_missing_job_permissions(self):
        self.assertTrue(self.bad("    permissions:\n      contents: read\n    steps", "    steps"))

    def test_pull_request_target(self):
        self.assertTrue(self.bad("  pull_request:", "  pull_request_target:"))

    def test_secret_and_push(self):
        self.assertTrue(self.bad("steps:", "steps:\n      - run: echo ${{ secrets.X }}"))
        self.assertTrue(self.bad("steps:", "steps:\n      - run: docker login"))

    def test_untrusted_expression_in_run(self):
        self.assertTrue(self.bad("steps:", "steps:\n      - run: echo ${{ github.event.pull_request.title }}"))
        self.assertTrue(self.bad("steps:", "steps:\n      - run: echo ${{ github.head_ref }}"))
        self.assertTrue(self.bad("steps:", "steps:\n      - name: x\n        run: echo ${{github.event.head_commit.message}}"))

    def test_untrusted_expression_in_run_block(self):
        block = "steps:\n      - name: x\n        run: |\n          set -e\n          echo ${{ github.event.issue.title }}"
        self.assertTrue(self.bad("steps:", block))
        block = "steps:\n      - name: x\n        run: >-\n          echo ${{ github.head_ref }}"
        self.assertTrue(self.bad("steps:", block))

    def test_untrusted_expression_outside_run_is_not_flagged(self):
        env = "steps:\n      - name: x\n        env:\n          T: ${{ github.event.pull_request.title }}\n        run: echo \"$T\""
        self.assertEqual(self.bad("steps:", env), [])
        after = "steps:\n      - name: x\n        run: |\n          echo ok\n      - name: y\n        if: github.event_name == 'push'\n        with:\n          t: ${{ github.event.number }}"
        self.assertEqual(self.bad("steps:", after), [])

    def test_quoted_push_true(self):
        for value in ("true", '"true"', "'true'"):
            self.assertTrue(self.bad("steps:", f"steps:\n      - uses: x/y@d23441a48e516b6c34aea4fa41551a30e30af803 # v1\n        with:\n          push: {value}"), value)

    def test_forbidden_triggers(self):
        self.assertTrue(self.bad("  pull_request:", "  workflow_run:"))
        self.assertTrue(self.bad("  pull_request:", "  issue_comment:"))

    def test_repository_workflows(self):
        self.assertEqual(cw.main(["x", str(Path(__file__).resolve().parents[3] / ".github" / "workflows")]), 0)


if __name__ == "__main__":
    unittest.main()
