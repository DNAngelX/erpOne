"""Verify GitHub branch rules and admit only GitHub's tested merge commit."""
from __future__ import annotations

import base64
import json
import re
import stat
from pathlib import Path
from urllib.request import HTTPRedirectHandler, Request, build_opener


CHECKS = frozenset({"ERP contract gate", "ERP foundation gate", "ERP orchestrator gate"})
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
            raise GitHubPending("Configure the GitHub repository and a coordinator read credential.")
        self.repo = config["repository"]
        path = Path(config["token_file"])
        try:
            if not stat.S_ISREG(path.stat().st_mode) or path.stat().st_mode & 0o077:
                raise ValueError
            self.token = path.read_text().strip()
            if not re.fullmatch(r"[A-Za-z0-9_]{20,300}", self.token):
                raise ValueError
        except (OSError, ValueError):
            raise GitHubPending("The coordinator GitHub read credential is unavailable or has unsafe permissions.") from None
        self.opener = build_opener(NoRedirect)

    def get(self, path):
        request = Request(f"https://api.github.com/repos/{self.repo}/{path}", headers={
            "Authorization": "Bearer " + self.token,
            "Accept": "application/vnd.github+json",
            "X-GitHub-Api-Version": "2022-11-28",
        })
        try:
            with self.opener.open(request, timeout=12) as result:
                raw = result.read(2_000_001)
                if len(raw) > 2_000_000 or 'rel="next"' in result.headers.get("Link", ""):
                    raise ValueError
                return json.loads(raw)
        except (OSError, ValueError):
            raise GitHubPending("GitHub readback failed. Check repository access and API permissions.") from None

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
            and reviews.get("required_approving_review_count",0)>=1
            and reviews.get("dismiss_stale_reviews") is True
            and reviews.get("require_last_push_approval") is True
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
            and pr.get("required_approving_review_count", 0) >= 1
            and all(pr.get(key) is True for key in ("dismiss_stale_reviews_on_push",
                "require_last_push_approval", "required_review_thread_resolution"))
            and checks.get("strict_required_status_checks_policy") is True
            and {(item["context"], item.get("integration_id")) for item in checks.get("required_status_checks", [])}
                >= {(name, ACTIONS_APP) for name in CHECKS}
        )

    def checked_commit(self, sha):
        if not SHA.fullmatch(sha):
            raise GitHubPending("GitHub returned an invalid merge commit.")
        result = self.get(f"commits/{sha}/check-runs?filter=latest&per_page=100")
        observed = {name: [] for name in CHECKS}
        for run in result["check_runs"]:
            if run["name"] in CHECKS and (run.get("app") or {}).get("id") == ACTIONS_APP:
                if (run.get("head_sha") == sha and run.get("status") == "completed"
                    and run.get("conclusion") == "success" and type(run.get("id")) is int):
                    observed[run["name"]].append(run["id"])
                else:
                    raise GitHubPending("A GitHub Actions required check is failed, incomplete or stale.")
        if not all(observed.values()):
            raise GitHubPending("The exact commit is missing required successful GitHub Actions checks.")
        return observed

    def merged_candidate(self, number, candidate):
        tip, protection = self.protected_tip()
        pr = self.get(f"pulls/{number}")
        if pr.get("merged") is not True or pr.get("merge_commit_sha") != tip:
            raise GitHubPending("The requested PR must be the current GitHub main merge.")
        if (pr.get("base", {}).get("ref") != BASE or (pr["base"].get("repo") or {}).get("full_name") != self.repo
            or pr.get("head", {}).get("sha") != candidate):
            raise GitHubPending("GitHub PR base or exact reviewed candidate does not match the queue.")
        merged_at = pr.get("merged_at") or ""
        owner = (pr.get("user") or {}).get("id")
        if type(owner) is not int or not merged_at:
            raise GitHubPending("GitHub PR lacks a verifiable author or merge timestamp.")
        decisions = {}
        for review in sorted(self.get(f"pulls/{number}/reviews?per_page=100"), key=lambda row: row["id"]):
            reviewer = (review.get("user") or {}).get("id")
            submitted=review.get("submitted_at")
            if (type(reviewer) is int and reviewer != owner and isinstance(submitted,str) and submitted <= merged_at
                and review.get("state") in {"APPROVED", "CHANGES_REQUESTED", "DISMISSED"}):
                decisions[reviewer] = review
        reviews = [row["id"] for row in decisions.values()
                   if row["state"] == "APPROVED" and row.get("commit_id") == candidate
                   and row.get("author_association") in {"OWNER", "MEMBER", "COLLABORATOR"}]
        if not reviews:
            raise GitHubPending("GitHub has no independent approval for this exact PR head.")
        return {"repository": self.repo, "branch": BASE, "pull_request": number, "candidate": candidate,
                "merge": tip, "protection": protection, "checks": self.checked_commit(tip), "reviews": reviews}

    def git_auth(self):
        basic = base64.b64encode(("x-access-token:" + self.token).encode()).decode()
        return {"GIT_CONFIG_COUNT": "2", "GIT_CONFIG_KEY_0": "http.https://github.com/.extraHeader",
                "GIT_CONFIG_VALUE_0": "Authorization: Basic " + basic,
                "GIT_CONFIG_KEY_1": "credential.helper", "GIT_CONFIG_VALUE_1": ""}
