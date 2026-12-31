#!/usr/bin/env python3
"""Check evidence completeness and byte hashes; never runs a test or publishes."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import sys

SHA1 = re.compile(r"^[0-9a-f]{40}$")
SHA256 = re.compile(r"^[0-9a-f]{64}$")


def validate(evidence, policy, root):
    """Return all validation errors. The evidence is untrusted data."""
    errors = []
    root = Path(root).resolve()

    def obj(value, label):
        if not isinstance(value, dict):
            errors.append(f"{label}: expected object")
            return {}
        return value

    def nonempty(value, label):
        if not isinstance(value, str) or not value.strip():
            errors.append(f"{label}: non-empty string required")
            return False
        return True

    def string_list(value, label):
        if (not isinstance(value, list) or not value or
                any(not isinstance(x, str) or not x.strip() for x in value)):
            errors.append(f"{label}: non-empty list of strings required")
            return []
        if len(set(value)) != len(value):
            errors.append(f"{label}: duplicate values")
        return value

    def checked_file(relative, digest, label):
        if not nonempty(relative, label + ".path"):
            return
        if not isinstance(digest, str) or not SHA256.fullmatch(digest):
            errors.append(f"{label}: valid lowercase SHA256 required")
            return
        # Resolve against evidence root; forbid path traversal and external files.
        try:
            candidate = Path(relative)
            if candidate.is_absolute() or ".." in candidate.parts:
                raise ValueError("relative path without traversal required")
            path = (root / candidate).resolve(strict=True)
            if not path.is_relative_to(root) or not path.is_file():
                raise ValueError("file must be within evidence root")
            if path.stat().st_size == 0:
                raise ValueError("empty evidence file")
            h = hashlib.sha256()
            with path.open("rb") as stream:
                for block in iter(lambda: stream.read(1024 * 1024), b""):
                    h.update(block)
            if h.hexdigest() != digest:
                errors.append(f"{label}: SHA256 mismatch")
        except (OSError, RuntimeError, ValueError) as exc:
            errors.append(f"{label}: {exc}")

    def result(entry, label, with_command):
        item = obj(entry, label)
        if item.get("status") != "PASS":
            errors.append(f"{label}: status must be PASS")
        if item.get("commit") != commit:
            errors.append(f"{label}: commit does not match candidate")
        if with_command:
            nonempty(item.get("command"), label + ".command")
            if type(item.get("exit_code")) is not int or item["exit_code"] != 0:
                errors.append(f"{label}: exit_code must be integer 0")
        checked_file(item.get("log"), item.get("sha256"), label)

    evidence = obj(evidence, "evidence")
    policy = obj(policy, "policy")
    if type(evidence.get("schema_version")) is not int or evidence.get("schema_version") != 1:
        errors.append("evidence: unsupported schema_version")
    if type(policy.get("version")) is not int or policy.get("version") != 1:
        errors.append("policy: unsupported version")
    commit = evidence.get("candidate_commit")
    if not isinstance(commit, str) or not SHA1.fullmatch(commit):
        errors.append("candidate_commit: full lowercase 40-char Git SHA required")
    implementers = string_list(evidence.get("implementers"), "implementers")
    scope = obj(evidence.get("scope"), "scope")
    scope_flags = string_list(policy.get("scope_flags"), "policy.scope_flags")
    if set(scope) != set(scope_flags):
        errors.append("scope: must contain exactly the configured flags")
    for flag in scope_flags:
        if type(scope.get(flag)) is not bool:
            errors.append(f"scope.{flag}: boolean required")
    required_tests = string_list(policy.get("required_tests"), "policy.required_tests")
    conditional = obj(policy.get("conditional_tests"), "policy.conditional_tests")
    if set(conditional) != set(scope_flags):
        errors.append("policy: scope and conditional tests differ")
    for flag in scope_flags:
        cases = string_list(conditional.get(flag), "policy.conditional_tests." + flag)
        if scope.get(flag) is True:
            required_tests += cases
    if len(set(required_tests)) != len(required_tests):
        errors.append("policy: duplicate required test IDs")
    for field, names in [
        ("gates", string_list(policy.get("required_gates"), "policy.required_gates")),
        ("tests", required_tests),
    ]:
        values = obj(evidence.get(field), field)
        for key in names:
            result(values.get(key), field + "." + key, True)

    reviews = obj(evidence.get("reviews"), "reviews")
    people = []
    for key in string_list(policy.get("required_reviews"), "policy.required_reviews"):
        item = obj(reviews.get(key), "reviews." + key)
        result(item, "reviews." + key, False)
        person = item.get("reviewer")
        if nonempty(person, "reviews." + key + ".reviewer"):
            normalized = person.strip().casefold()
            if normalized in {s.strip().casefold() for s in implementers}:
                errors.append(f"reviews.{key}: reviewer is an implementer")
            people.append(normalized)
    if len(set(people)) != len(people):
        errors.append("reviews: QA and security reviewers must be distinct")

    artifacts = evidence.get("artifacts")
    if not isinstance(artifacts, list):
        errors.append("artifacts: expected list")
        artifacts = []
    objects = {}
    seen_paths = set()
    for i, raw in enumerate(artifacts):
        label = f"artifacts[{i}]"
        item = obj(raw, label)
        kind = item.get("type")
        if not nonempty(kind, label + ".type"):
            continue
        if kind in objects:
            errors.append(f"{label}: duplicate artifact type")
        objects[kind] = item
        if item.get("commit") != commit:
            errors.append(f"{label}: commit does not match candidate")
        path = item.get("path")
        if isinstance(path, str):
            if path in seen_paths:
                errors.append(f"{label}: same artifact path reused")
            seen_paths.add(path)
        checked_file(path, item.get("sha256"), label)
    for kind in string_list(policy.get("artifact_types"), "policy.artifact_types"):
        if kind not in objects:
            errors.append(f"artifacts: missing {kind}")
    return errors


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("evidence", type=Path)
    parser.add_argument("--policy", type=Path, required=True)
    parser.add_argument("--root", type=Path, required=True, help="directory containing sanitized logs and artifacts")
    args = parser.parse_args()
    try:
        if not args.root.is_dir():
            raise ValueError("evidence root must exist")
        evidence = json.loads(args.evidence.read_text(encoding="utf-8"))
        policy = json.loads(args.policy.read_text(encoding="utf-8"))
        errors = validate(evidence, policy, args.root)
    except (OSError, ValueError, UnicodeError) as exc:
        print(f"Evidence input error: {exc}", file=sys.stderr)
        return 2
    if errors:
        print("BLOCKED: evidence incomplete or invalid", file=sys.stderr)
        for error in errors:
            print(f" - {error}", file=sys.stderr)
        return 1
    print("PASS: evidence structure, required entries, recorded exit codes, hashes and reviewer separation checked.")
    print("NOT a runtime test, identity verification, security certification or permission to publish.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
