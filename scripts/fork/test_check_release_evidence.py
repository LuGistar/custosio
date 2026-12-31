"""Synthetic fixture tests for the evidence validator; no real Panopticon test."""
import copy
import hashlib
import json
from pathlib import Path
import tempfile
import unittest

from check_release_evidence import validate


class ValidatorTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.commit = "a" * 40
        self.policy = json.loads((Path(__file__).resolve().parents[2] /
                                  "templates/fork/gate-policy.json").read_text())
        def file(name, content="synthetic test fixture\n"):
            p = self.root / name
            p.write_text(content)
            return hashlib.sha256(p.read_bytes()).hexdigest()
        self.file = file
        def entry(name):
            return dict(status="PASS", commit=self.commit, command="synthetic-command",
                        exit_code=0, log=name, sha256=file(name))
        self.evidence = {
            "schema_version": 1,
            "candidate_commit": self.commit,
            "implementers": ["implementer-x"],
            "scope": {flag: False for flag in self.policy["scope_flags"]},
            "gates": {key: entry("gate-" + key + ".log") for key in self.policy["required_gates"]},
            "tests": {key: entry("test-" + key + ".log") for key in self.policy["required_tests"]},
            "reviews": {key: dict(status="PASS", commit=self.commit, reviewer="rev-" + key,
                                  log="review-" + key + ".log", sha256=file("review-" + key + ".log"))
                        for key in self.policy["required_reviews"]},
            "artifacts": [dict(type=kind, path=kind + ".fixture", commit=self.commit,
                               sha256=file(kind + ".fixture"))
                          for kind in self.policy["artifact_types"]]
        }

    def check(self):
        return validate(self.evidence, copy.deepcopy(self.policy), self.root)

    def test_valid(self):
        self.assertEqual(self.check(), [])

    def test_missing_required_test(self):
        del self.evidence["tests"]["SEC-02"]
        self.assertTrue(any("SEC-02" in e for e in self.check()))

    def test_not_run_not_pass(self):
        self.evidence["tests"]["SEC-02"]["status"] = "NOT_RUN"
        self.assertTrue(any("status must be PASS" in e for e in self.check()))

    def test_nonzero_and_boolean_exit(self):
        self.evidence["tests"]["SEC-02"]["exit_code"] = 1
        self.evidence["gates"]["G01"]["exit_code"] = False
        self.assertEqual(sum("exit_code" in e for e in self.check()), 2)

    def test_hash_mismatch(self):
        (self.root / self.evidence["tests"]["SEC-02"]["log"]).write_text("changed")
        self.assertTrue(any("SHA256 mismatch" in e for e in self.check()))

    def test_wrong_commit(self):
        self.evidence["reviews"]["security"]["commit"] = "b" * 40
        self.assertTrue(any("commit does not match" in e for e in self.check()))

    def test_review_is_implementer(self):
        self.evidence["reviews"]["security"]["reviewer"] = " IMPLEMENTER-X "
        self.assertTrue(any("implementer" in e for e in self.check()))

    def test_same_reviewer(self):
        self.evidence["reviews"]["qa"]["reviewer"] = self.evidence["reviews"]["security"]["reviewer"]
        self.assertTrue(any("must be distinct" in e for e in self.check()))

    def test_conditional_support(self):
        self.evidence["scope"]["arm64"] = True
        self.assertTrue(any("ENV06" in e for e in self.check()))

    def test_scope_omitted(self):
        del self.evidence["scope"]["wordpress"]
        self.assertTrue(any("scope" in e for e in self.check()))

    def test_missing_artifact(self):
        self.evidence["artifacts"] = self.evidence["artifacts"][1:]
        self.assertTrue(any("missing zip" in e for e in self.check()))

    def test_artifact_wrong_hash(self):
        self.evidence["artifacts"][0]["sha256"] = "b" * 64
        self.assertTrue(any("SHA256 mismatch" in e for e in self.check()))

    def test_relative_traversal(self):
        self.evidence["tests"]["SEC-02"]["log"] = "../outside.log"
        self.assertTrue(any("traversal" in e for e in self.check()))

    def test_empty_file(self):
        name = self.evidence["tests"]["SEC-02"]["log"]
        self.evidence["tests"]["SEC-02"]["sha256"] = self.file(name, "")
        self.assertTrue(any("empty evidence" in e for e in self.check()))

    def test_symlink_escape(self):
        with tempfile.TemporaryDirectory() as external:
            path = Path(external) / "outside.log"
            path.write_text("external")
            link = self.root / "escape.log"
            link.symlink_to(path)
            self.evidence["tests"]["SEC-02"]["log"] = "escape.log"
            self.evidence["tests"]["SEC-02"]["sha256"] = hashlib.sha256(path.read_bytes()).hexdigest()
            self.assertTrue(any("within evidence root" in e for e in self.check()))

    def test_malformed(self):
        self.assertTrue(validate([], self.policy, self.root))
        self.evidence["artifacts"] = [42]
        self.assertTrue(self.check())


if __name__ == "__main__":
    unittest.main()
