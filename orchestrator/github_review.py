"""Verify the coordinator's commit-bound review as an authenticated GitHub record."""
from __future__ import annotations

import json
import os
import time
from pathlib import Path


REVIEW_CHECK = "ERP independent review gate"
REVIEW_WORKFLOW = ".github/workflows/erp-review.yml"
REVIEW_BASES = {"main", "erp-orchestrator/integration"}


def review_body(repository, number, candidate, base, phase):
    return json.dumps({
        "type": "erp-independent-review/v1", "repository": repository,
        "pull_request": number, "candidate": candidate, "base": base, "phase": phase,
    }, sort_keys=True, separators=(",", ":"))


def find_review(reviews, pull, base, owner, phase=None):
    repository = pull["base"]["repo"]["full_name"]
    candidate = pull["head"]["sha"]
    merged_at = pull.get("merged_at")
    if type(owner) is not int:
        return None
    for review in sorted(reviews, key=lambda row: row["id"], reverse=True):
        submitted = review.get("submitted_at")
        if (
            review.get("state") != "COMMENTED" or review.get("commit_id") != candidate
            or (review.get("user") or {}).get("id") != owner
            or review.get("author_association") != "OWNER" or not submitted
            or (merged_at and submitted > merged_at)
        ):
            continue
        try:
            body = json.loads(review.get("body") or "")
        except ValueError:
            continue
        if not isinstance(body, dict) or type(body.get("phase")) is not int or body["phase"] <= 0:
            continue
        if phase is not None and phase != body["phase"]:
            continue
        expected = review_body(repository, pull["number"], candidate, base, body["phase"])
        if review["body"] == expected:
            return review
    return None


def verify_workflow(gate, event, sha):
    if "pull_request" in event:
        pull = gate.get(f"pulls/{event['pull_request']['number']}")
        if pull["state"] != "open" or pull["head"]["sha"] != event["pull_request"]["head"]["sha"]:
            raise ValueError("The review workflow does not match the current PR head.")
        base = pull["base"]["sha"]
        if base != event["pull_request"]["base"]["sha"]:
            raise ValueError("The review workflow does not match the current PR base.")
    else:
        commit = gate.get(f"git/commits/{sha}")
        parents = [parent["sha"] for parent in commit["parents"]]
        if len(parents) != 2:
            raise ValueError("The main commit must be a two-parent pull request merge.")
        base, candidate = parents
        associated = gate.get(f"commits/{sha}/pulls?per_page=100")
        pulls = [pull for pull in associated if pull.get("merge_commit_sha") == sha
                 and pull.get("head", {}).get("sha") == candidate]
        if len(pulls) != 1:
            raise ValueError("The main commit must identify exactly one merged pull request.")
        pull = gate.get(f"pulls/{pulls[0]['number']}")
        if not pull.get("merged_at") or pull.get("merged") is not True or pull.get("merge_commit_sha") != sha:
            raise ValueError("GitHub has no matching merge record.")
    branch = pull["base"]["ref"]
    if (branch not in REVIEW_BASES or pull["base"]["repo"]["full_name"] != gate.repo
        or (pull["head"].get("repo") or {}).get("full_name") != gate.repo):
        raise ValueError("The review gate requires a same-repository pull request targeting a protected ERP branch.")
    if "pull_request" not in event and event.get("ref") != "refs/heads/" + branch:
        raise ValueError("The push event does not match the reviewed merge branch.")
    gate.review_receipt(pull, base)


if __name__ == "__main__":
    from .github_gate import GitHubGate, GitHubPending

    gate = GitHubGate.for_actions(os.environ["GITHUB_REPOSITORY"], os.environ["GITHUB_TOKEN"])
    event = json.loads(Path(os.environ["GITHUB_EVENT_PATH"]).read_text())
    # A required workflow can start as soon as GitHub opens the PR, just before the coordinator submits its receipt.
    deadline = time.monotonic() + (60 if os.environ.get("GITHUB_EVENT_NAME") == "pull_request" else 0)
    while True:
        try:
            verify_workflow(gate, event, os.environ["GITHUB_SHA"])
            break
        except GitHubPending:
            if time.monotonic() >= deadline:
                raise
            time.sleep(5)
