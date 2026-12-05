"""Verify GitHub branch rules and admit only GitHub's tested merge commit."""
from __future__ import annotations

import base64
import json
import re
import stat
from pathlib import Path
from urllib.parse import urlencode
from urllib.request import HTTPRedirectHandler, Request, build_opener

from .github_review import REVIEW_CHECK, find_review, review_body

CHECKS = frozenset({"ERP contract gate", "ERP foundation gate", "ERP orchestrator gate", REVIEW_CHECK})
ACTIONS_APP = 15368
SHA = re.compile(r"[0-9a-f]{40}\Z")
REPOSITORY = re.compile(r"[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+\Z")
BASE = "main"


class GitHubPending(RuntimeError):
    """The protected PR or its checks cannot yet be admitted."""


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class GitHubGate:
    def __init__(self, config):
        if not config:
            raise GitHubPending("Configure the GitHub repository and coordinator credential.")
        self.repo = config["repository"]
        path = Path(config["token_file"])
        try:
            if not stat.S_ISREG(path.stat().st_mode) or path.stat().st_mode & 0o077:
                raise ValueError
            self.token = path.read_text().strip()
            if not re.fullmatch(r"[A-Za-z0-9_]{20,300}", self.token):
                raise ValueError
        except (OSError, ValueError):
            raise GitHubPending("The coordinator GitHub credential is unavailable or has unsafe permissions.") from None
        self.opener = build_opener(NoRedirect)

    @classmethod
    def for_actions(cls, repository, token):
        if not REPOSITORY.fullmatch(repository) or not token:
            raise ValueError("Invalid GitHub Actions repository or token.")
        gate = object.__new__(cls)
        gate.repo = repository
        gate.token = token
        gate.opener = build_opener(NoRedirect)
        return gate

    def get(self, path):
        return self.request(path)

    def request(self, path, method="GET", body=None):
        suffix = "/" + path if path else ""
        request = Request(f"https://api.github.com/repos/{self.repo}{suffix}", method=method,
                          data=json.dumps(body).encode() if body is not None else None, headers={
            "Authorization": "Bearer " + self.token,
            "Accept": "application/vnd.github+json",
            "Content-Type": "application/json",
            "X-GitHub-Api-Version": "2022-11-28",
        })
        try:
            with self.opener.open(request, timeout=12) as result:
                raw = result.read(2_000_001)
                if len(raw) > 2_000_000 or 'rel="next"' in result.headers.get("Link", ""):
                    raise ValueError
                return json.loads(raw)
        except (OSError, ValueError):
            raise GitHubPending(f"GitHub {method} failed. Check repository access and API permissions.") from None

    def protected_tip(self):
        branch = self.get("branches/" + BASE)
        tip = branch.get("commit", {}).get("sha", "")
        if branch.get("protected") is not True or not SHA.fullmatch(tip):
            raise GitHubPending("GitHub main is absent or unprotected.")
        rules = self.get("rules/branches/" + BASE)
        for rule_id in {rule.get("ruleset_id") for rule in rules if type(rule.get("ruleset_id")) is int}:
            try:
                ruleset = self.get(f"rulesets/{rule_id}")
            except GitHubPending:
                continue
            active_types = {r["type"] for r in rules if r.get("ruleset_id") == rule_id}
            if self.matches_ruleset(ruleset) and {
                "deletion", "non_fast_forward", "pull_request", "required_status_checks"
            } <= active_types:
                return tip, {"kind":"ruleset","id":rule_id}
        try:
            protection = self.get("branches/" + BASE + "/protection")
        except GitHubPending:
            protection = {}
        if self.matches_branch_protection(protection):
            return tip, {"kind":"classic"}
        raise GitHubPending("GitHub main lacks a verifiable ERP protection policy without bypass.")

    @staticmethod
    def matches_branch_protection(protection):
        reviews=protection.get("required_pull_request_reviews") or {}
        status=protection.get("required_status_checks") or {}
        return (
            all((protection.get(key) or {}).get("enabled") is True
                for key in ("enforce_admins","required_conversation_resolution"))
            and all((protection.get(key) or {}).get("enabled") is False
                    for key in ("allow_force_pushes","allow_deletions"))
            and reviews.get("required_approving_review_count") == 0
            and reviews.get("require_code_owner_reviews") is False
            and reviews.get("require_last_push_approval") is False
            and not any((reviews.get("bypass_pull_request_allowances") or {}).values())
            and status.get("strict") is True
            and {(item["context"],item.get("app_id")) for item in status.get("checks",[])}
                >= {(name,ACTIONS_APP) for name in CHECKS}
        )

    @staticmethod
    def matches_ruleset(ruleset):
        if ruleset.get("enforcement") != "active" or ruleset.get("bypass_actors") != []:
            return False
        rules = {rule["type"]: rule.get("parameters", {}) for rule in ruleset.get("rules", [])}
        pr = rules.get("pull_request", {})
        checks = rules.get("required_status_checks", {})
        return (
            {"deletion", "non_fast_forward"} <= rules.keys()
            and pr.get("required_approving_review_count") == 0
            and pr.get("require_code_owner_review") is False
            and pr.get("require_last_push_approval") is False
            and not pr.get("required_reviewers")
            and pr.get("required_review_thread_resolution") is True
            and pr.get("allowed_merge_methods") == ["merge"]
            and checks.get("strict_required_status_checks_policy") is True
            and {(item["context"], item.get("integration_id")) for item in checks.get("required_status_checks", [])}
                >= {(name, ACTIONS_APP) for name in CHECKS}
        )

    def checked_commit(self, sha, *, allow_missing=False):
        if not SHA.fullmatch(sha):
            raise GitHubPending("GitHub returned an invalid merge commit.")
        result = self.get(f"commits/{sha}/check-runs?filter=latest&per_page=100")
        observed = {}
        for run in result["check_runs"]:
            if run["name"] in CHECKS and (run.get("app") or {}).get("id") == ACTIONS_APP:
                if type(run.get("id")) is not int or run.get("head_sha") != sha:
                    raise GitHubPending("GitHub Actions returned a stale or invalid check.")
                previous = observed.get(run["name"])
                if previous is None or run["id"] > previous["id"]:
                    observed[run["name"]] = run
        if allow_missing and not observed:
            return None
        if set(observed) != CHECKS:
            raise GitHubPending("The exact commit is missing required successful GitHub Actions checks.")
        if any(run.get("status") != "completed" or run.get("conclusion") != "success" for run in observed.values()):
            raise GitHubPending("A GitHub Actions required check is failed, incomplete or stale.")
        return {name: [run["id"]] for name, run in observed.items()}

    def find_candidate_pr(self, branch):
        owner = self.repo.split("/", 1)[0]
        query = urlencode({"head": owner + ":" + branch, "base": BASE, "state": "open", "per_page": 100})
        matches = [row for row in self.get("pulls?" + query)
                   if row.get("head", {}).get("ref") == branch
                   and (row["head"].get("repo") or {}).get("full_name") == self.repo]
        if len(matches) > 1:
            raise GitHubPending("There must be only one open PR for this candidate branch.")
        return matches[0]["number"] if matches else None

    def create_candidate_pr(self, branch):
        result = self.request("pulls", "POST", {
            "head": branch, "base": BASE, "title": "Reviewed ERP candidate " + branch.rsplit("/", 1)[-1],
        })
        return result["number"]

    def candidate_pr(self, number, candidate):
        pr = self.get(f"pulls/{number}")
        if (pr.get("base", {}).get("ref") != BASE or (pr["base"].get("repo") or {}).get("full_name") != self.repo
            or pr.get("head", {}).get("sha") != candidate or (pr["head"].get("repo") or {}).get("full_name") != self.repo):
            raise GitHubPending("GitHub PR base or exact reviewed candidate does not match the queue.")
        return pr

    def review_receipt(self, pr, base, phase, *, publish=False):
        owner = self.get("")["owner"]["id"]
        path = f"pulls/{pr['number']}/reviews"
        review = find_review(self.get(path + "?per_page=100"), pr, base, owner, phase)
        if review is None and publish:
            candidate = pr["head"]["sha"]
            posted = self.request(path, "POST", {
                "event": "COMMENT", "commit_id": candidate,
                "body": review_body(self.repo, pr["number"], candidate, base, phase),
            })
            review = find_review([posted], pr, base, owner, phase)
        if review is None:
            raise GitHubPending("GitHub has no authenticated receipt for this exact independent review.")
        return review

    def merge_when_checked(self, pr, base, phase):
        candidate = pr["head"]["sha"]
        if pr["base"]["sha"] != base or pr.get("state") != "open" or pr.get("draft"):
            raise GitHubPending("GitHub PR must be open and based on the exact current integration commit.")
        self.review_receipt(pr, base, phase)
        # GitHub repeats its strict required-check decision at the merge boundary.
        check_sha = pr.get("merge_commit_sha")
        if not check_sha or check_sha == candidate or self.checked_commit(check_sha, allow_missing=True) is None:
            self.checked_commit(candidate)
        merged = self.request(f"pulls/{pr['number']}/merge", "PUT", {"sha": candidate, "merge_method": "merge"})
        if merged.get("merged") is not True:
            raise GitHubPending("GitHub has not merged the protected PR.")

    def merged_candidate(self, number, candidate, base, phase):
        tip, protection = self.protected_tip()
        pr = self.candidate_pr(number, candidate)
        if pr.get("merged") is not True or pr.get("merge_commit_sha") != tip:
            raise GitHubPending("The requested PR must be the current GitHub main merge.")
        if not pr.get("merged_at"):
            raise GitHubPending("GitHub PR lacks a verifiable merge timestamp.")
        review = self.review_receipt(pr, base, phase)
        return {"repository": self.repo, "branch": BASE, "pull_request": number, "candidate": candidate,
                "base": base, "phase": phase, "merge": tip, "protection": protection,
                "checks": self.checked_commit(tip), "reviews": [review]}

    def git_auth(self):
        basic = base64.b64encode(("x-access-token:" + self.token).encode()).decode()
        return {"GIT_CONFIG_COUNT": "2", "GIT_CONFIG_KEY_0": "http.https://github.com/.extraHeader",
                "GIT_CONFIG_VALUE_0": "Authorization: Basic " + basic,
                "GIT_CONFIG_KEY_1": "credential.helper", "GIT_CONFIG_VALUE_1": ""}
