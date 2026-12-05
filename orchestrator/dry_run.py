"""Fixture contracts for a real Codex run in an isolated Git repository."""
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import unittest

FIXTURE_PATH = re.compile(r"fixtures/[a-zA-Z0-9._-]+\.json\Z")


def check_repo(repo, baseline):
    repo = Path(repo).resolve()
    env = {key: value for key, value in os.environ.items() if not key.startswith("GIT_")}

    def git(*args):
        try:
            return subprocess.check_output(["git", "-C", str(repo), *args], text=True, env=env, stderr=subprocess.PIPE)
        except subprocess.CalledProcessError as exc:
            raise ValueError(f"Unable to validate dry-run repository ({args[0]}).") from exc

    if not (repo / ".git").is_dir() or (repo / ".git").is_symlink() or git("remote").strip():
        raise ValueError("A dry run requires a standalone Git repository without remotes.")
    if "erp-orchestrator.dryrun=true" not in git("config", "--local", "--list").splitlines():
        raise ValueError("The test repository must explicitly allow a dry run.")
    commit = git("rev-parse", "--verify", "--end-of-options", baseline + "^{commit}").strip()
    for entry in filter(None, git("ls-tree", "-r", "-z", commit).split("\0")):
        metadata, path = entry.split("\t", 1)
        if not metadata.startswith("100644 blob ") or not FIXTURE_PATH.fullmatch(path):
            raise ValueError("Only regular JSON fixtures may be tracked in a dry-run baseline.")


def load_fixtures(path):
    from .state import digest, safe_id

    tasks = json.loads(path.read_text())["tasks"]
    for task in tasks:
        safe_id(task["id"])
        contract = task["fixture_contract"]
        if not FIXTURE_PATH.fullmatch(contract["path"]) or not isinstance(contract["contains"], dict) or not contract["contains"]:
            raise ValueError("A fixture requires a JSON path and nonempty key/value assertions.")
    features = [{"id": task["id"], "package_id": task["id"], "kind": "capability",
                 "title": task["id"], "status": "Specified"} for task in tasks]
    return tasks, features, digest(tasks)


def run_contracts(worktree, contracts, timeout):
    result = subprocess.run(
        [sys.executable, "-I", str(Path(__file__).resolve()), str(worktree)],
        input=json.dumps(contracts), text=True, capture_output=True, timeout=timeout,
    )
    if result.returncode:
        failure = next((line for line in result.stderr.splitlines()
                        if line.startswith(("AssertionError:", "json.decoder.JSONDecodeError:"))), "")
        raise RuntimeError(f"Dry-run unittest exited {result.returncode}. {failure}".rstrip())
    return {contract["path"] for contract in contracts}


def test_contract(worktree, contract):
    path = contract["path"]
    candidate = worktree / path
    test = unittest.TestCase()
    test.assertTrue(candidate.is_file() and not candidate.is_symlink(), f"{path} must be a regular file")
    value = json.loads(candidate.read_text())
    test.assertIsInstance(value, dict, f"{path} must contain a JSON object")
    for key, expected in contract["contains"].items():
        test.assertIn(key, value, f"{path} is missing {key}")
        # Compare serialized values to distinguish booleans from integers.
        test.assertEqual(json.dumps(value[key], sort_keys=True), json.dumps(expected, sort_keys=True), f"{path} / {key}")


if __name__ == "__main__":
    worktree = Path(sys.argv[1])
    suite = unittest.TestSuite(
        unittest.FunctionTestCase(lambda item=contract: test_contract(worktree, item), description=contract["path"])
        for contract in json.load(sys.stdin)
    )
    sys.exit(0 if unittest.TextTestRunner(verbosity=2).run(suite).wasSuccessful() else 1)
