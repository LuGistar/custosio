#!/usr/bin/env python3
"""Policy check for .github/workflows/*.yml (P01-04); read-only, stdlib only.

Line-based on purpose (no YAML dependency needed on the runner). If PyYAML is importable the files are
additionally parsed to prove they are syntactically valid YAML; otherwise that part is reported as SKIPPED.

Rules: every 'uses:' pinned to a 40-hex commit SHA with a version comment; workflow-level and job-level
'permissions' present and limited to 'contents: read'; no pull_request_target, secrets, GITHUB_TOKEN,
registry login, release/publish actions, 'push: true' (also quoted), 'permissions: write', the triggers
workflow_run and issue_comment, and untrusted event data (${{ github.event... }}, ${{ github.head_ref }}) inside
'run:' commands (single-line and block scalars; an expression in 'env:' is the safe alternative and is not flagged).
Exit codes: 0 ok, 1 policy violation, 2 usage/read error.
"""
import re
import sys
from pathlib import Path

USES = re.compile(r"^\s*-?\s*uses:\s*(\S+)(.*)$")
PINNED = re.compile(r"^[\w.-]+/[\w./-]+@[0-9a-f]{40}$")
FORBIDDEN = [
    (re.compile(r"pull_request_target"), "pull_request_target is forbidden"),
    (re.compile(r"\bsecrets\s*[.\[]|secrets:\s*inherit"), "secrets are forbidden"),
    (re.compile(r"GITHUB_TOKEN"), "GITHUB_TOKEN is forbidden"),
    (re.compile(r"docker/login-action|docker\s+login|docker\s+push|--push\b"), "registry login or push is forbidden"),
    (re.compile(r"softprops/action-gh-release|actions/upload-release-asset|gh\s+release|actions/create-release"), "release publishing is forbidden"),
    (re.compile(r"^\s*push:\s*[\"']?true[\"']?\s*$"), "push: true is forbidden"),
    (re.compile(r"^\s*(workflow_run|issue_comment)\s*:"), "workflow_run and issue_comment triggers are forbidden"),
    (re.compile(r"^\s*[\w-]+:\s*write\b"), "write permission is forbidden"),
    (re.compile(r"^\s*permissions:\s*write-all"), "write-all is forbidden"),
    (re.compile(r"id-token"), "id-token is forbidden"),
]


RUN_START = re.compile(r"^(\s*)(?:-\s+)?run:\s*(.*)$")
UNTRUSTED = re.compile(r"\$\{\{[^}]*\bgithub\.(event\b|head_ref\b)")


def check(name, text):
    errors = []
    lines = text.splitlines()
    in_perm = False
    perm_blocks = 0
    top_perm = False
    run_indent = None  # indent of the 'run:' key while inside a block scalar
    for number, raw in enumerate(lines, start=1):
        line = raw.split(" #", 1)[0] if not raw.lstrip().startswith("#") else ""
        m = USES.match(raw)
        if m:
            target, rest = m.group(1), m.group(2)
            if not PINNED.match(target):
                errors.append(f"{name}:{number}: action not pinned to a 40-hex commit SHA: {target}")
            if "#" not in rest:
                errors.append(f"{name}:{number}: pinned action without version comment")
        indent = len(raw) - len(raw.lstrip())
        if run_indent is not None and raw.strip() and indent <= run_indent:
            run_indent = None
        run_text = None
        if run_indent is not None:
            run_text = line
        else:
            rm = RUN_START.match(raw)
            if rm:
                value = rm.group(2).split(" #", 1)[0].strip()
                if re.match(r"^[|>][+-]?\d*$", value):
                    run_indent = len(rm.group(1)) + (2 if raw.lstrip().startswith("-") else 0)
                else:
                    run_text = value
        if run_text and UNTRUSTED.search(run_text):
            errors.append(f"{name}:{number}: untrusted event data in a run command (pass it through env: instead)")
        for pattern, message in FORBIDDEN:
            if pattern.search(line):
                errors.append(f"{name}:{number}: {message}")
        if re.match(r"^permissions:\s*$", raw):
            top_perm = True
        if re.match(r"^\s*permissions:\s*$", raw):
            perm_blocks += 1
            in_perm = True
            continue
        if in_perm:
            if re.match(r"^\s+[\w-]+:\s*\S+", raw):
                if not re.match(r"^\s+contents:\s*read\s*$", line):
                    errors.append(f"{name}:{number}: only 'contents: read' is allowed in permissions")
            elif raw.strip() and not raw.lstrip().startswith("#"):
                in_perm = False
    if not top_perm:
        errors.append(f"{name}: workflow-level 'permissions:' block missing")
    jobs = re.findall(r"^  [\w-]+:\s*$", text.split("\njobs:", 1)[1], re.M) if "\njobs:" in text else []
    if perm_blocks < 1 + len(jobs):
        errors.append(f"{name}: expected workflow-level and job-level permissions ({1 + len(jobs)} blocks), found {perm_blocks}")
    return errors


def main(argv):
    root = Path(argv[1]) if len(argv) > 1 else Path(__file__).resolve().parents[3] / ".github" / "workflows"
    files = sorted(root.glob("*.yml")) + sorted(root.glob("*.yaml"))
    if not files:
        print(f"no workflow files in {root}", file=sys.stderr)
        return 2
    try:
        import yaml
    except ImportError:
        yaml = None
    failed = False
    for path in files:
        text = path.read_text(encoding="utf-8")
        errors = check(path.name, text)
        if yaml is not None:
            try:
                doc = yaml.safe_load(text)
                if not isinstance(doc, dict) or "jobs" not in doc:
                    errors.append(f"{path.name}: parsed YAML has no jobs")
            except yaml.YAMLError as exc:
                errors.append(f"{path.name}: invalid YAML: {exc}")
        for error in errors:
            print(error, file=sys.stderr)
        failed = failed or bool(errors)
        print(f"{path.name}: {'FAILED' if errors else 'OK'} (YAML parse {'done' if yaml else 'SKIPPED, PyYAML missing'})")
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
