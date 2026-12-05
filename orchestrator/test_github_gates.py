import json
from pathlib import Path
import re
import unittest
from unittest.mock import patch

from .github_gate import ACTIONS_APP, CHECKS, GitHubGate, GitHubPending
from .github_review import REVIEW_CHECK, find_review, review_body, verify_workflow


ROOT=Path(__file__).resolve().parents[1]


class GitHubGateTests(unittest.TestCase):
    def test_release_branches_require_review_and_real_ci_jobs(self):
        policy=json.loads((ROOT/".github/erp-branch-ruleset.json").read_text())
        self.assertEqual(policy["target"],"branch")
        self.assertEqual(policy["enforcement"],"active")
        self.assertEqual(policy["bypass_actors"],[])
        self.assertEqual(set(policy["conditions"]["ref_name"]["include"]),
                         {"refs/heads/main","refs/heads/erp-orchestrator/integration"})
        self.assertEqual(policy["conditions"]["ref_name"]["exclude"],[])
        rules={rule["type"]:rule.get("parameters",{}) for rule in policy["rules"]}
        self.assertIn("non_fast_forward",rules)
        self.assertIn("deletion",rules)
        self.assertFalse(rules["pull_request"]["require_last_push_approval"])
        self.assertTrue(rules["pull_request"]["required_review_thread_resolution"])
        self.assertEqual(rules["pull_request"]["required_approving_review_count"],0)
        self.assertEqual(rules["pull_request"]["allowed_merge_methods"],["merge"])
        checks=rules["required_status_checks"]
        self.assertTrue(checks["strict_required_status_checks_policy"])
        self.assertFalse(checks["do_not_enforce_on_create"])
        expected={"ERP contract gate","ERP foundation gate","ERP orchestrator gate",REVIEW_CHECK}
        self.assertEqual({check["context"] for check in checks["required_status_checks"]},expected)
        self.assertTrue(all(check["integration_id"]==15368 for check in checks["required_status_checks"]))
        workflows=[path.read_text() for path in (ROOT/".github/workflows").glob("*.yml")]
        for check in expected:
            self.assertEqual(sum(f"    name: {check}\n" in workflow for workflow in workflows),1)
        for workflow in workflows:
            self.assertIn("\n  pull_request:\n",workflow)
            if REVIEW_CHECK in workflow:
                self.assertIn("\n  pull_request_review:\n",workflow)
            else:
                self.assertIn("\n  merge_group:\n",workflow)
            self.assertNotIn("continue-on-error",workflow)
            for action_ref in re.findall(r"^\s*(?:-\s+)?uses: \S+@([^\s]+)",workflow,re.M):
                self.assertRegex(action_ref,r"^[0-9a-f]{40}$")

    def test_compose_and_build_images_are_pinned(self):
        for source,pattern in (("Dockerfile",r"^FROM (\S+)"),("compose.yaml",r"^\s*image: (\S+)")):
            references=re.findall(pattern,(ROOT/source).read_text(),re.M)
            self.assertGreaterEqual(len(references),2)
            for reference in set(references)-{"erp-foundation:dev"}:
                self.assertRegex(reference,r"@sha256:[0-9a-f]{64}$")

    def test_exact_merge_checks_reject_failure_skip_stale_sha_and_foreign_app(self):
        gate=object.__new__(GitHubGate)
        commit="b"*40
        valid=[{"name":name,"id":n,"head_sha":commit,"app":{"id":ACTIONS_APP},
                "status":"completed","conclusion":"success"} for n,name in enumerate(sorted(CHECKS),1)]
        for variant in ({"conclusion":"failure"},{"conclusion":"skipped"},{"head_sha":"c"*40},{"app":{"id":1}}):
            with self.subTest(variant=variant):
                changed=[{**valid[0],**variant},*valid[1:]]
                with patch.object(gate,"get",return_value={"check_runs":changed}), self.assertRaises(GitHubPending):
                    gate.checked_commit(commit)
        with patch.object(gate,"get",return_value={"check_runs":valid}):
            self.assertEqual(set(gate.checked_commit(commit)),CHECKS)
        first = valid[0]
        with patch.object(gate,"get",return_value={"check_runs":[{**first,"id":0,"conclusion":"failure"},*valid]}):
            self.assertEqual(gate.checked_commit(commit)[first["name"]], [first["id"]])

    def test_protected_branch_requires_effective_ruleset_with_visible_empty_bypass_list(self):
        gate=object.__new__(GitHubGate)
        tip="e"*40
        policy=json.loads((ROOT/".github/erp-branch-ruleset.json").read_text())
        effective=[{"type":row["type"],"ruleset_id":12} for row in policy["rules"]]
        with patch.object(gate,"get",side_effect=[{"protected":True,"commit":{"sha":tip}},effective,policy]):
            self.assertEqual(gate.protected_tip(),(tip,{"kind":"ruleset","id":12}))
        for bypass in (None,[{"actor_id":1}]):
            with (patch.object(gate,"get",side_effect=[{"protected":True,"commit":{"sha":tip}},
                     effective,{**policy,"bypass_actors":bypass},{}]), self.assertRaises(GitHubPending)):
                gate.protected_tip()

    def test_classic_protection_is_verifiable_without_ruleset_write_access(self):
        gate=object.__new__(GitHubGate)
        main="e"*40
        protection={"enforce_admins":{"enabled":True},"required_conversation_resolution":{"enabled":True},
                    "allow_force_pushes":{"enabled":False},"allow_deletions":{"enabled":False},
                    "required_pull_request_reviews":{"required_approving_review_count":0,"require_code_owner_reviews":False,
                                                     "require_last_push_approval":False},
                    "required_status_checks":{"strict":True,"checks":[{"context":name,"app_id":ACTIONS_APP}
                                                                      for name in CHECKS]}}
        with patch.object(gate,"get",side_effect=[{"protected":True,"commit":{"sha":main}},[],protection]):
            self.assertEqual(gate.protected_tip(),(main,{"kind":"classic"}))
        with patch.object(gate,"get",side_effect=[{"protected":True,"commit":{"sha":main}},[],
                                                {**protection,"enforce_admins":{"enabled":False}}]):
            with self.assertRaises(GitHubPending):
                gate.protected_tip()

    def test_exact_owner_receipt_gates_pr_merge_and_post_merge_ci(self):
        gate = object.__new__(GitHubGate)
        gate.repo = "fixture/erp"
        base, candidate, merged = "a" * 40, "b" * 40, "c" * 40
        pr = {"number": 1, "state": "open", "base": {"ref": "main", "sha": base, "repo": {"full_name": gate.repo}},
              "head": {"sha": candidate, "repo": {"full_name": gate.repo}}}
        receipt = {"id": 9, "state": "COMMENTED", "commit_id": candidate, "user": {"id": 5},
                   "author_association": "OWNER", "submitted_at": "2026-01-01T00:00:00Z",
                   "body": review_body(gate.repo, 1, candidate, base, 42)}
        entries = {"": {"owner": {"id": 5}}, "pulls/1": pr, "pulls/1/reviews?per_page=100": [receipt]}
        with patch.object(gate,"get",side_effect=entries.__getitem__):
            self.assertEqual(gate.review_receipt(pr,base,42),9)
            with patch.object(gate,"checked_commit",side_effect=GitHubPending("CI failed")), patch.object(gate,"request") as write:
                with self.assertRaises(GitHubPending):
                    gate.merge_when_checked(pr,base,42)
                write.assert_not_called()
            with patch.object(gate,"checked_commit") as checks, patch.object(gate,"request",return_value={"merged":True}) as write:
                gate.merge_when_checked(pr,base,42)
                checks.assert_called_once_with(candidate)
                write.assert_called_once_with("pulls/1/merge","PUT",{"sha":candidate,"merge_method":"merge"})
            verify_workflow(gate,{"pull_request":pr},candidate)
        for forged in ({"user":{"id":6}}, {"commit_id":"d" * 40}, {"state":"DISMISSED"},
                       {"body":review_body(gate.repo,1,candidate,"d" * 40,42)}):
            self.assertIsNone(find_review([{**receipt,**forged}],pr,base,5,42))
        self.assertIsNone(find_review([receipt],pr,base,5,43))
        entries["pulls/1/reviews?per_page=100"] = [{**receipt,"user":{"id":6}}]
        with patch.object(gate,"get",side_effect=entries.__getitem__):
            with patch.object(gate,"request") as write, self.assertRaises(GitHubPending):
                gate.merge_when_checked(pr,base,42)
            write.assert_not_called()
            with self.assertRaisesRegex(ValueError,"Missing authenticated independent review"):
                verify_workflow(gate,{"pull_request":pr},candidate)
        entries.update({"pulls/1": {**pr,"merged":True,"merged_at":"2026-01-01T00:01:00Z","merge_commit_sha":merged},
                        "pulls/1/reviews?per_page=100": [receipt],
                        f"git/commits/{merged}": {"parents":[{"sha":base},{"sha":candidate}]},
                        f"commits/{merged}/pulls?per_page=100": [{**pr,"merge_commit_sha":merged}]})
        with patch.object(gate,"get",side_effect=entries.__getitem__):
            verify_workflow(gate,{"ref":"refs/heads/main"},merged)
