"""Offline behavior checks for persistence, integration and failure boundaries."""
import json
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import subprocess
import tempfile
from threading import Barrier, Event
import time
import unittest
from unittest.mock import patch

from . import planning
from .__main__ import configuration, demo, merge, sim_data
from .codex import choose
from .dry_run import check_repo, run_contracts
from .release_gate import passing_tests
from .runner import Coordinator, Git, PhaseError, execution_profile, inferred_routing
from .state import BudgetUnavailable, LeaseLost, State, digest, waves

def task(key="one", dependencies=None, **extra):
    return dict(id=key,module="sample",domain="sample",priority=1,dependencies=dependencies or [],
                requirements=["Synthetic action: "+key],acceptance=["Reproduce a synthetic behavior."],**extra)

class RunnerTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root=Path(self.temp.name)
        cfg=merge(configuration(None),{"auto_integrate":True,"retry_delay":0,"max_attempts":2})
        self.state=State(self.root/"state"/"queue.sqlite3",cfg)
        self.repo=self.root/"repo"
        self.repo.mkdir()
        self.git("init","-q")
        self.git("commit","--allow-empty","-qm","Clean baseline")

    def git(self,*args):
        return subprocess.check_output(["git","-C",str(self.repo),"-c","user.name=Test","-c","user.email=test@example.test",*args],
                                       text=True,stderr=subprocess.DEVNULL).strip()

    def init(self,*tasks):
        self.state.initialize(tasks,[dict(id="capability."+t["id"],package_id=t["id"],kind="capability",title=t["id"],status="Specified") for t in tasks],digest(tasks))

    def test_compact_workflow_is_operator_bound_and_risk_checked(self):
        package=task("native.reference", kind="implementation", risk="normal", capabilities=["backend"],
                     complexity={"tables":0,"endpoints":1}, api_endpoints=["GET /api/v1/entries"],
                     tests=["tests/Feature/ReferenceApiTest.php"])
        policy={"routine_packages":["native.reference"],"standard_packages":[]}
        self.assertEqual(execution_profile(package, policy),"routine")
        self.assertEqual(execution_profile(package, {}),"standard")
        self.assertEqual(execution_profile(dict(package, tests=[]), policy),"standard")
        self.assertEqual(execution_profile(dict(package, unresolved_fact_count=1), policy),"standard")
        self.assertEqual(execution_profile(dict(package, complexity={"tables":1,"endpoints":1}), policy),"standard")
        self.assertEqual(execution_profile(dict(package, risk="critical"), policy),"critical")
        self.assertEqual(execution_profile(dict(package, id="settings.vat"), policy),"complex")
        self.assertEqual(execution_profile(dict(package, capabilities=["backend","frontend"]), policy),"complex")

    def test_approved_routine_workflow_keeps_the_gates_and_independent_review(self):
        key="native.reference"
        package=task(key,kind="implementation",risk="normal",tests=["tests/Feature/ReferenceApiTest.php"],
                     complexity={"tables":0,"endpoints":1},api_endpoints=["GET /api/v1/entries"])
        self.state.config.update(backend="codex",workflow={"routine_packages":[key],"standard_packages":[]})
        self.state.initialize([package],[],"reviewed-plan",queue_kind="project")
        self.state.record_provider_limits({"primary":{"used_percent":0,"window_minutes":10080,
                                                      "resets_at":time.time()+3600}})
        self.state.control("pilot",{"task_ids":[key]})
        claim=self.state.claim("worker-1","pilot")
        coordinator=Coordinator(self.state,self.repo)
        base=coordinator.git.initialize()
        phases=[]

        def invoke(claim,role,worktree,context):
            phases.append((role,worktree))
            return {"outcome":"completed","decision":"approve" if role=="review" else None}

        with patch.object(coordinator,"invoke",side_effect=invoke), \
                patch.object(coordinator.git,"seal",return_value=(base,[])), \
                patch.object(coordinator,"gates",return_value=[]) as gate:
            coordinator.handle(claim)
        self.assertEqual([role for role,_ in phases],["implementation","review"])
        self.assertNotEqual(phases[0][1],phases[1][1])
        self.assertEqual(gate.call_args.args[1],"candidate")

    def test_reasoning_usage_is_persisted_without_counting_it_twice(self):
        self.init(task())
        self.state.control("start",{})
        claim=self.state.claim("worker-1","running")
        phase=self.state.phase(claim,"implementation",{})
        self.state.phase_result(phase,{"outcome":"completed","usage":{
            "input_tokens":100,"cached_input_tokens":40,"output_tokens":30,"reasoning_output_tokens":18}})
        missing=self.state.phase(claim,"review",{})
        self.state.phase_result(missing,{"outcome":"completed"})
        snapshot=self.state.snapshot()
        self.assertEqual([a["reasoning_output_tokens"] for a in snapshot["attempts"]],[None,18])
        self.assertEqual(snapshot["settings"]["total"]["tokens"],130)
        self.assertEqual(snapshot["settings"]["total"]["unknown_token_turns"],1)
        self.assertEqual(snapshot["settings"]["total"]["token_observations"],1)
        self.assertIsNone(snapshot["settings"]["total"]["cost"])

    def test_end_to_end_decision_retry_and_resume(self):
        result=demo()
        self.assertEqual(result["tasks"],{"done":4})
        self.assertEqual(result["review_sessions"],4)
        self.assertEqual(result["coverage"],{"Tested":4}) # code and tests alone are not parity

    def test_multi_worker_claim_and_lease_fence(self):
        self.init(task())
        self.state.control("start",{})
        with ThreadPoolExecutor(max_workers=8) as pool:
            claims=list(pool.map(lambda i:self.state.claim(f"worker-{i}","running"),range(1,9)))
        old,=[claim for claim in claims if claim]
        with self.state.connect(True) as db:
            db.execute("UPDATE tasks SET lease_until=0")
        fresh=self.state.claim("worker-1","running")
        self.assertNotEqual(old["attempt_id"],fresh["attempt_id"])
        with self.assertRaises(LeaseLost):
            self.state.success(old,"stale","must never be integrated")
        self.state.success(fresh,"fresh","valid")
        self.assertEqual(self.state.snapshot()["tasks"][0]["sha"],"fresh")

    def test_initial_graph_refuses_missing_and_cycle(self):
        for graph in ({"a":["b"]},{"a":["b"],"b":["a"]}):
            with self.assertRaises(ValueError):
                waves(graph)

    def test_module_evidence_is_persistent_and_tested_alone_does_not_release_consumer(self):
        packages=[task("old"),task("consumer",["old"])]
        features=[{"id":"coverage.old","package_id":"old","kind":"capability","title":"Old","status":"Verified"}]
        self.state.initialize(packages,features,"reviewed-plan","project")
        followup=task("followup",["old"],initial_status="queued",evidence=["pilot evidence"],limitation="native contract")
        external=task("external",["old"],initial_status="awaiting_scope",evidence=["shape only"],
                      external_evidence_required=True,limitation="missing provider behavior")
        plan={"schema_version":1,"baseline":"baseline","packages":[followup,external],
              "requires_verified":{"consumer":["followup"]},
              "reclassifications":{"old":{"status":"Tested","limitation":"native tests only"}}}
        with self.state.connect(True) as db:
            self.state.put(db,"integration_head","baseline")
            db.execute("UPDATE tasks SET status='done' WHERE id='old'")
        self.assertTrue(self.state.apply_module_readiness(plan)["changed"])
        restarted=State(self.state.path,self.state.config)
        self.assertFalse(restarted.apply_module_readiness(plan)["changed"])
        with self.assertRaisesRegex(ValueError,"authorized external evidence"):
            restarted.control("approve_scope",{"task_id":"external"})
        with restarted.connect(True) as db:
            db.execute("UPDATE tasks SET status='done' WHERE id='followup'")
            db.execute("UPDATE coverage SET status='Tested' WHERE id='capability.followup'")
        self.assertEqual(restarted.control("dry_run",{})["ready"],[])
        with restarted.connect(True) as db:
            db.execute("UPDATE coverage SET status='Verified' WHERE id='capability.followup'")
        self.assertEqual(restarted.control("dry_run",{})["ready"],["consumer"])

    def test_project_queue_cannot_be_executed_by_fixture_workers(self):
        self.state.initialize([task()], [], "reviewed-plan", queue_kind="project")
        self.assertEqual(self.state.control("dry_run", {})["ready"], ["one"])
        for action in ("start", "resume", "pilot"):
            with self.assertRaisesRegex(ValueError, "must match"):
                self.state.control(action, {})
        with self.state.connect(True) as db:
            self.state.put(db, "mode", "running")
        self.assertIsNone(self.state.claim("worker-1", "running"))
        with self.assertRaisesRegex(ValueError, "must match"):
            Coordinator(self.state,self.repo).run()

    def test_dry_run_requires_an_isolated_repository_and_executes_contract(self):
        baseline=self.repo/"fixtures"
        baseline.mkdir()
        contract={"path":"fixtures/example.json","contains":{"id":"fixture"}}
        fixture=self.repo/contract["path"]
        fixture.write_text('{"id":"wrong"}')
        self.git("add","fixtures")
        self.git("commit","-qm","Fixture input")
        self.git("config","--local","erp-orchestrator.dryRun","true")
        check_repo(self.repo,"HEAD")
        with self.assertRaisesRegex(RuntimeError,"unittest exited 1"):
            run_contracts(self.repo,[contract],5)
        fixture.write_text('{"id":"fixture"}')
        self.assertEqual(run_contracts(self.repo,[contract],5),{contract["path"]})
        self.git("remote","add","origin","https://example.test/fixture.git")
        with self.assertRaisesRegex(ValueError,"without remotes"):
            check_repo(self.repo,"HEAD")

    def test_budget_deferred_review_reuses_the_tested_candidate(self):
        self.init(task())
        self.state.config["limits"]["max_turns"]=1
        self.state.control("start",{})
        Coordinator(self.state,self.repo).run()
        initial=self.state.snapshot()
        self.assertEqual(initial["counts"],{"queued":1})
        self.assertEqual([a["role"] for a in initial["attempts"]],["implementation"])
        self.assertEqual(len(initial["test_runs"]),1)
        restarted=State(self.state.path,self.state.config)
        restarted.config["limits"]["max_turns"]=2
        time.sleep(1.05)
        Coordinator(restarted,self.repo).run()
        final=restarted.snapshot()
        self.assertEqual(final["counts"],{"done":1})
        self.assertEqual([a["role"] for a in final["attempts"]],["review","implementation"])
        self.assertEqual([t["stage"] for t in final["test_runs"]],["integration","candidate"])

    def test_invalid_review_retries_only_the_same_tested_candidate(self):
        self.init(task())
        self.state.control("start",{})
        runner=Coordinator(self.state,self.repo)
        fake=runner.fake
        reviewed=[]

        def malformed_first_review(claim, role, worktree, context, phase):
            if role=="review":
                reviewed.append(context["candidate_commit"])
                if len(reviewed)==1:
                    return {"outcome":"failed","error_type":"invalid_output","summary":"Synthetic malformed review."}
            return fake(claim,role,worktree,context,phase)

        runner.fake=malformed_first_review
        runner.run()
        result=self.state.snapshot()
        self.assertEqual(result["counts"],{"done":1})
        self.assertEqual([row["role"] for row in reversed(result["attempts"])],
                         ["implementation","review","review"])
        self.assertEqual([run["stage"] for run in result["test_runs"]],["integration","candidate"])
        self.assertEqual(reviewed,[result["test_runs"][1]["sha"]]*2)

    def test_event_history_can_be_read_past_the_newest_hundred(self):
        self.init(task())
        with self.state.connect(True) as db:
            for index in range(125):
                self.state.event(db,"fixture",str(index))
        latest=self.state.snapshot()
        previous=self.state.snapshot(events_before=latest["event_pagination"]["older"])
        ids=[event["id"] for page in [latest,previous] for event in page["events"]]
        self.assertEqual(ids,list(range(126,0,-1)))
        self.assertIsNone(previous["event_pagination"]["older"])

    def test_coordinator_reconciles_concurrency_with_a_lowered_limit(self):
        self.init(task())
        self.state.control("set_concurrency",{"concurrency":5})
        config=merge(self.state.config,{"workers":3,"max_workers":3})
        restarted=State(self.state.path,config)
        Coordinator(restarted,self.repo).run()
        snapshot=restarted.snapshot()
        self.assertEqual(snapshot["settings"]["concurrency"],3)
        self.assertEqual(snapshot["settings"]["mode"],"stopped")
        event=next(e for e in snapshot["events"] if e["kind"]=="concurrency_reconciled")
        self.assertEqual(event["details"],{"current":3,"previous":5})

    def test_candidate_gate_and_review_prevent_integration(self):
        self.init(task("bad-gate",fail_gate=True),task("bad-review",reject_review=True),task("downstream",["bad-gate"]))
        ref=self.git("rev-parse","HEAD")
        self.state.control("start",{})
        runner=Coordinator(self.state,self.repo)
        runner.run()
        self.assertEqual(runner.git.current(),ref)
        self.assertEqual(self.state.snapshot()["counts"],{"failed":2,"queued":1})

    def test_codex_dependencies_wait_for_exact_github_merge_and_passing_integration(self):
        from .github_gate import CHECKS, GitHubPending
        self.state.config.update(backend="codex",github={"repository":"fixture/repo"})
        self.state.initialize([task("one"),task("next",["one"])],[],"fixture","project")
        self.state.record_provider_limits({"primary":{"used_percent":0,"window_minutes":10080,
                                                      "resets_at":time.time()+900}})
        self.state.control("pilot",{"task_ids":["one","next"]})
        runner=Coordinator(self.state,self.repo)
        base=runner.git.initialize()
        claim=self.state.claim("worker-1","pilot")
        with runner.git.checkout("github-fixture",base) as work:
            (work/"fixture.txt").write_text("synthetic\n")
            runner.git.git("add","fixture.txt",cwd=work)
            runner.git.git("commit","-m","Synthetic candidate",cwd=work)
            candidate=runner.git.git("rev-parse","HEAD",cwd=work).stdout.strip()
            runner.git.git("checkout","--detach",base,cwd=work)
            runner.git.git("merge","--no-ff","--no-edit",candidate,cwd=work)
            merged=runner.git.git("rev-parse","HEAD",cwd=work).stdout.strip()
        phase=self.state.phase(claim,"review",{})
        self.state.phase_result(phase,{"outcome":"completed","decision":"approve","session_id":"independent"},
                                candidate=candidate)
        self.state.record_test_run("one","candidate",candidate,time.time(),"passed",[],"fixture")
        self.state.set_pending_integration(claim,candidate,"fixture",{"base":base,"review":phase,"touched":["fixture.txt"]})
        with self.assertRaisesRegex(ValueError,"pull request number"):
            self.state.control("integrate",{"task_id":"one"})
        self.state.config["auto_integrate"]=True
        admitted,=self.state.requested_integration()
        evidence={"repository":"fixture/repo","branch":"main","pull_request":3,"candidate":candidate,
                  "base":base,"phase":phase,"merge":merged,"protection":{"kind":"ruleset","id":4},
                  "checks":{key:[1] for key in CHECKS},"reviews":[2]}
        with patch("orchestrator.runner.GitHubGate") as github:
            remote=github.return_value
            remote.protected_tip.return_value=(base,{"kind":"ruleset","id":4})
            remote.find_candidate_pr.return_value=None
            remote.create_candidate_pr.return_value=3
            remote.candidate_pr.return_value={"number":3,"state":"open","base":{"sha":base}}
            remote.merge_when_checked.side_effect=GitHubPending("Required check failed.")
            with patch.object(runner.git,"publish_candidate") as publish:
                runner.integrate(*admitted)
                publish.assert_called_once_with(remote,candidate)
            remote.create_candidate_pr.assert_called_once_with("erp-candidate/"+candidate)
            remote.review_receipt.assert_called_once_with(remote.candidate_pr.return_value,base,phase,publish=True)
            remote.merged_candidate.assert_not_called()
            self.assertEqual(runner.git.current(),base)
            self.assertIsNone(self.state.claim("worker-2","pilot"))
            runner.github_retry.clear()
            registered,=self.state.requested_integration()
            self.assertEqual(registered[1]["pull_request"],3)
            with self.state.connect(True) as db:
                self.state.put(db,"mode","stopped")
            with self.assertRaises(GitHubPending):
                self.state.dispatch_github_merge(registered[0],3,phase,lambda:self.fail("Merge dispatched after stop"))
            with self.state.connect(True) as db:
                self.state.put(db,"mode","pilot")
            remote.merge_when_checked.side_effect=None
            remote.merged_candidate.side_effect=GitHubPending("Post-merge checks pending.")
            runner.integrate(*registered)
            self.assertEqual(runner.git.current(),base)
            self.assertIsNone(self.state.claim("worker-2","pilot"))
            runner.github_retry.clear()
            remote.candidate_pr.return_value={"merged":True}
            remote.merged_candidate.side_effect=None
            remote.merged_candidate.return_value=evidence
            with patch.object(runner.git,"fetch_github_main"), patch.object(runner,"gates",side_effect=RuntimeError("local gate failed")):
                runner.integrate(*registered)
            self.assertEqual(runner.git.current(),base)
            self.assertIsNone(self.state.claim("worker-2","pilot"))
            self.assertEqual(self.state.requested_integration()[0][0]["sha"],candidate)
            runner.github_retry.clear()
            with patch.object(runner.git,"fetch_github_main"), patch.object(runner,"gates") as gate:
                gate.side_effect=lambda *args,**kwargs: self.state.record_test_run(
                    "one","integration",merged,time.time(),"passed",[],"fixture")
                runner.integrate(*registered)
            remote.merged_candidate.assert_called_with(3,candidate,base,phase)
        self.assertEqual(runner.git.current(),merged)
        self.assertEqual(self.state.claim("worker-2","pilot")["id"],"next")
        self.assertIn("github_integration_verified",{row["kind"] for row in self.state.snapshot()["events"]})

    def test_integration_gate_fails_without_moving_ref(self):
        self.init(task())
        self.state.config["max_attempts"]=1
        self.state.control("start",{})
        runner=Coordinator(self.state,self.repo)
        real=runner.gates
        def fail_integration(where,phase,*args,**kwargs):
            if phase=="integration":
                raise PhaseError("integration","cross-module regression")
            return real(where,phase,*args,**kwargs)
        runner.gates=fail_integration
        runner.run()
        self.assertEqual(runner.git.current(),self.git("rev-parse","HEAD"))
        self.assertEqual(self.state.snapshot()["counts"],{"failed":1})
        self.assertEqual(self.git("status","--porcelain"),"")

    def test_bad_optional_review_coverage_keeps_approval_at_the_tested_sha(self):
        self.init(task())
        self.state.control("start",{})
        runner=Coordinator(self.state,self.repo)
        fake=runner.fake

        def malformed_coverage(claim, role, worktree, context, phase):
            result=fake(claim,role,worktree,context,phase)
            return {**result,"verification":[{"feature_id":"unknown"}]} if role=="review" else result

        runner.fake=malformed_coverage
        runner.run()
        snapshot=self.state.snapshot()
        review=snapshot["attempts"][0]
        self.assertEqual(review["review_decision"],"approve")
        self.assertEqual(review["candidate_commit"],snapshot["test_runs"][1]["sha"])
        self.assertEqual(snapshot["coverage_counts"],{"Tested":1})
        self.assertTrue(any(event["kind"]=="coverage_metadata_rejected" for event in snapshot["events"]))

    def test_admission_rejects_an_approval_from_a_different_sha_or_shared_session(self):
        self.init(task())
        self.state.control("start",{})
        claim=self.state.claim("worker-1","running")
        phase=self.state.phase(claim,"implementation",{})
        self.state.phase_result(phase,{"outcome":"completed","session_id":"implementation"})
        for candidate,reviewed,session in (("current","old","independent"),("current","current","implementation")):
            review=self.state.phase(claim,"review",{})
            self.state.phase_result(review,{"outcome":"completed","decision":"approve","session_id":session},
                                    candidate=reviewed)
            self.state.record_test_run(claim["id"],"candidate",candidate,time.time(),"passed",[],"fixture")
            with self.assertRaisesRegex(ValueError,"No independent approval"):
                self.state.set_pending_integration(claim,candidate,"fixture",{"review":review})

    def test_approval_and_revision_fencing(self):
        self.init(task())
        self.state.config["auto_integrate"]=False
        self.state.control("start",{})
        run=Coordinator(self.state,self.repo)
        run.run()
        self.assertEqual(self.state.snapshot()["counts"],{"awaiting_integration":1})
        self.assertEqual(run.git.current(),self.git("rev-parse","HEAD"))
        self.state.control("integrate",{"task_id":"one"})
        run.run()
        self.assertEqual(self.state.snapshot()["counts"],{"done":1})
        self.assertNotEqual(run.git.current(),self.git("rev-parse","HEAD"))
        self.assertEqual(self.git("status","--porcelain"),"")

    def test_promotion_recovery_from_git_ref(self):
        self.init(task())
        self.state.control("start",{})
        claim=self.state.claim("worker-1","running")
        phase=self.state.phase(claim,"review",{})
        self.state.phase_result(phase,{"outcome":"completed","decision":"approve","session_id":"independent"},
                                candidate="candidate")
        for stage,sha in (("candidate","candidate"),("integration","after")):
            self.state.record_test_run("one",stage,sha,time.time(),"passed",[],"fixture")
        meta={"review":phase}
        self.state.set_pending_integration(claim,"candidate","candidate",meta)
        with self.state.connect(True) as db:
            self.state.put(db,"integration_head","before")
            self.state.put(db,"promotion_intent",{"task":"one","candidate":"candidate","base":"before","sha":"after","meta":meta})
        self.state.recover_promotion("after")
        self.assertEqual(self.state.snapshot()["counts"],{"done":1})
        self.assertEqual(self.state.snapshot()["settings"]["integration_head"],"after")

    def test_decision_correction_generates_regression_work(self):
        self.init(task("one",decision="How should the test duplicate be processed?"),task("two",["one"]))
        self.state.control("start",{})
        run=Coordinator(self.state,self.repo)
        run.run()
        decision=self.state.snapshot()["decisions"][0]["id"]
        self.state.decision(decision,"answer","Reject duplicates in the fixture.")
        run.run()
        self.state.decision(decision,"correct","Retain the first fixture.")
        s=self.state.snapshot()
        self.assertEqual(s["counts"],{"done":2,"queued":2})
        self.assertEqual(len(s["decisions"][0]["history"]),2)
        repairs=[t for t in s["tasks"] if t["id"].startswith("repair.")]
        self.assertTrue(any(set(t["dependencies"]) & {r["id"] for r in repairs} for t in repairs))

    def test_pause_resume_stop_and_budget(self):
        self.init(task())
        self.state.control("pause",{})
        self.assertIsNone(self.state.claim("worker-1","running"))
        self.state.control("resume",{})
        self.state.control("worker",{"worker_id":"worker-1","operation":"pause"})
        self.assertIsNone(self.state.claim("worker-1","running"))
        self.state.config["limits"]["total_tokens"]=1
        self.assertIsNone(self.state.claim("worker-2","running"))
        self.state.control("stop",{})
        self.assertIsNone(self.state.claim("worker-2","running"))

    def test_backup_restore(self):
        self.init(task())
        name=self.state.backup()["backup_id"]
        self.state.control("priority",{"task_id":"one","priority":0})
        self.state.restore(name)
        result=self.state.snapshot()
        self.assertEqual(result["tasks"][0]["priority"],1)
        self.assertEqual(result["settings"]["mode"],"stopped")

    def test_dynamic_split_updates_graph_and_rejects_bad_edges(self):
        root=task("parent")
        child=task("child", evidence=["synthetic documentation"])
        self.init(root,task("consumer",["parent"]))
        self.state.control("start",{})
        claim=self.state.claim("worker-1","running")
        self.assertEqual(claim["id"],"parent")
        with self.assertRaises(ValueError):self.state.plan(claim,{"tasks":[dict(child,dependencies=["consumer"])],"split":["child"]})
        self.assertTrue(self.state.plan(claim,{"tasks":[child],"split":["child"]}))
        self.assertEqual(self.state.snapshot()["counts"],{"queued":3})
        self.assertEqual(self.state.claim("worker-2","running")["id"],"child")

    def test_context_does_not_leak_frontend_skill_into_later_workers(self):
        self.init(task("one"),task("two"))
        for skill in ("erp-frontend-implementation","erp-module-specification"):
            f=self.repo/".agents"/"skills"/skill/"SKILL.md"
            f.parent.mkdir(parents=True)
            f.write_text(skill)
        self.git("add",".")
        self.git("commit","-qm","Synthetic instructions")
        base=self.git("rev-parse","HEAD")
        def context(key, skills):
            return planning.bundle(self.state,dict(id=key,module="sample",domain="sample",payload=dict(skills=skills)),
                                   self.repo,"implementation",base)["task"]["worker_guidance"]
        self.assertIn("erp-frontend-implementation",context("one",["erp-frontend-implementation"]))
        self.assertNotIn("erp-frontend-implementation",context("two",[]))

    def test_verification_requires_scope_evidence_and_feature_test(self):
        self.init(task())
        claim={"id":"one"}
        runner=Coordinator(self.state,self.repo)
        result={"verification":[{"feature_id":"capability.one","test_path":"tests/Feature/ScenarioTest.php",
                                 "contract_evidence":"Synthetic independent result"}]}
        self.assertEqual(len(runner.verification_proofs(claim,result,["tests/Feature/ScenarioTest.php"])),1)
        with self.assertRaises(PhaseError):
            runner.verification_proofs(claim,result,[])
        with self.assertRaises(PhaseError):
            runner.verification_proofs({"id":"other"},result,["tests/Feature/ScenarioTest.php"])

    def test_existing_decision_is_applied_to_another_task(self):
        self.init(task("one"),task("two"))
        self.state.config["max_attempts"]=1
        self.state.control("start",{})
        info={"question":"How should the synthetic records match?", "evidence":["fixture"]}
        first=self.state.claim("worker-1","running")
        key,notify=self.state.block(first,info)
        self.assertTrue(notify)
        self.state.decision(key,"answer","Match the synthetic identifier.")
        first=self.state.claim("worker-1","running")
        self.state.success(first,"first","completed")
        second=self.state.claim("worker-1","running")
        self.assertEqual(self.state.block(second,info),(key,False))
        reused=self.state.approved_decisions("two")
        self.assertEqual(reused[0]["id"],key)
        self.assertIn("Match the synthetic identifier.",reused[0]["specification"])
        second=self.state.claim("worker-1","running")
        self.assertEqual((second["id"],second["attempts"]),("two",1))

    def test_read_only_research_adds_reviewed_evidence_without_releasing_task(self):
        self.init(task(decision="Which fixture rule applies?"))
        self.state.control("start",{})
        runner=Coordinator(self.state,self.repo)
        runner.run()
        key=self.state.snapshot()["decisions"][0]["id"]
        self.state.decision(key,"research","Check the fixture evidence again.")
        real=runner.fake
        def malformed_research(claim,role,*args):
            if role=="research":
                return {"outcome":"blocked","question":"An unrelated second decision?"}
            return real(claim,role,*args)
        runner.fake=malformed_research
        runner.run()
        rejected=self.state.snapshot()
        self.assertEqual(len(rejected["decisions"]),1)
        self.assertEqual(rejected["counts"],{"blocked":2})
        research,=[row for row in rejected["tasks"] if row["details"].get("kind")=="research"]
        self.state.control("retry",{"task_id":research["id"]})
        runner.fake=real
        runner.run()
        result=self.state.snapshot()
        self.assertEqual(result["counts"],{"blocked":1,"done":1})
        self.assertTrue(any(event["operation"]=="research_evidence" for event in result["decisions"][0]["history"]))
        self.assertEqual(runner.git.current(),self.git("rev-parse","HEAD"))
        self.state.decision(key,"answer","Use the documented fixture rule.")
        runner.run()
        self.assertEqual(self.state.snapshot()["counts"],{"done":2})

    def test_periodic_coverage_bundle_reads_a_rotating_global_slice(self):
        marker=task("coverage.test",kind="coverage",coverage_page=1)
        rows=[dict(id=f"docs.{i:02}",package_id="ordinary",kind="documentation",
                   title=f"Evidence {i}",status="Discovered",details={"evidence":"Synthetic handbook"}) for i in range(28)]
        self.state.initialize([marker,task("ordinary")],rows,"coverage")
        coverage=planning.bundle(self.state,marker|{"payload":marker},self.repo,"coverage",
                                 self.git("rev-parse","HEAD"))["task"]["coverage_slice"]
        self.assertEqual((coverage["page"],coverage["pages"]),(1,2))
        self.assertEqual(coverage["groups"][0]["total"],28)
        self.assertEqual([row["id"] for row in coverage["entries"]],[f"docs.{i}" for i in range(24,28)])

    def test_regression_reverification_crosses_multiple_dependency_levels(self):
        self.init(task("origin"),task("bridge",["origin"]),task("consumer",["bridge"]))
        self.state.control("start",{})
        for key in ("origin","bridge","consumer"):
            claim=self.state.claim("worker-1","running")
            self.assertEqual(claim["id"],key)
            self.state.success(claim,key,"fixture passed")
        self.state.control("regression",{"task_id":"origin","reason":"Fixture changes a calculation."})
        repairs={row["details"]["replaces"]:row for row in self.state.snapshot()["tasks"] if row["id"].startswith("repair.")}
        self.assertEqual(set(repairs),{"origin","bridge","consumer"})
        self.assertIn(repairs["origin"]["id"],repairs["bridge"]["dependencies"])
        self.assertIn(repairs["bridge"]["id"],repairs["consumer"]["dependencies"])

    def test_dynamic_model_tiers_work_without_embedded_model_ids(self):
        catalog=[dict(id="sample-luna",efforts=["low"],default_effort="low"),
                 dict(id="sample-sol",efforts=["medium","high"],default_effort="medium"),
                 dict(id="sample-astra",efforts=["high","xhigh"],default_effort="high")]
        self.assertEqual(inferred_routing(catalog,{},{},"implementation")["default"]["model"],"sample-luna")
        self.assertEqual(inferred_routing(catalog,{},{"risk":"critical"},"implementation")["default"]["model"],"sample-astra")
        self.assertEqual(inferred_routing(catalog,{},{},"review")["default"]["effort"],"high")

    def test_deployment_profiles_escalate_and_accept_manual_overrides(self):
        config=configuration(Path(__file__).parent/"deployment"/"runtime.json")
        catalog=[dict(id=model,efforts=efforts) for model,efforts in {
            "gpt-6.1-terra":["low"], "gpt-6.2-sol":["medium","high"], "gpt-6.2-astra":["high","xhigh","max"],
        }.items()]
        examples=[
            ({}, "implementation", "gpt-6.2-sol", "medium"),
            ({"id":"settings.tenant"}, "implementation", "gpt-6.2-sol", "medium"),
            ({"id":"settings.vat"}, "implementation", "gpt-6.2-sol", "high"),
            ({"complexity":{"tables":8}}, "implementation", "gpt-6.2-sol", "medium"),
            ({}, "review", "gpt-6.2-sol", "high"),
            ({"risk":"critical"}, "implementation", "gpt-6.2-astra", "high"),
        ]
        for task_details,role,model,effort in examples:
            routing=inferred_routing(catalog,config["routing"],task_details,role)
            self.assertEqual(choose(catalog,{"routing":routing},None,None,role,1),{"model":model,"effort":effort})
        routing=inferred_routing(catalog,config["routing"],{},"implementation")
        self.assertEqual(choose(catalog,{"routing":routing},None,None,"implementation",2),
                         {"model":"gpt-6.2-sol","effort":"high"})
        self.assertEqual(choose(catalog,{"routing":routing},None,None,"implementation",3),
                         {"model":"gpt-6.2-astra","effort":"high"})
        routing["workers"]={"worker-2":{"model":"gpt-6.2-astra","effort":"xhigh"}}
        self.assertEqual(choose(catalog,{"routing":routing},None,"worker-2","implementation",1)["effort"],"xhigh")

    def test_routing_escalates_only_after_an_incomplete_implementation(self):
        self.state.config.update(backend="codex")
        self.state.initialize([task()],[],"project",queue_kind="project")
        self.state.record_provider_limits({"primary":{"used_percent":0,"window_minutes":10080,
                                                      "resets_at":time.time()+3600}})
        self.state.control("pilot",{"task_ids":["one"]})
        claim=self.state.claim("worker-1","pilot")
        runner=Coordinator(self.state,self.repo)
        catalog=[{"id":"fixture-luna","efforts":["low"],"default_effort":"low"},
                 {"id":"fixture-sol","efforts":["medium","high"],"default_effort":"medium"},
                 {"id":"fixture-astra","efforts":["high"],"default_effort":"high"}]
        with patch("orchestrator.codex.discover",return_value=catalog), patch.object(runner,"refresh_provider_quota"):
            standard={"model":"fixture-sol","effort":"medium"}
            self.assertEqual(runner.route(claim,"implementation"),standard)
            for role,error in (("implementation","timeout"),("implementation","invalid_output"),
                               ("analysis","worker_report"),("review","review_changes_requested")):
                phase=self.state.phase(claim,role,{})
                self.state.phase_result(phase,{"outcome":"failed","error_type":error})
                self.assertEqual(runner.route(claim,"implementation"),standard)
            phase=self.state.phase(claim,"implementation",{})
            self.state.phase_result(phase,{"outcome":"blocked","error_type":"worker_report"})
            self.assertEqual(runner.route(claim,"implementation"),standard)
            phase=self.state.phase(claim,"implementation",{})
            self.state.phase_result(phase,{"outcome":"failed","error_type":"worker_report"})
            self.assertEqual(runner.route(claim,"implementation"),{"model":"fixture-sol","effort":"high"})
            self.assertEqual(runner.route(claim,"review"),{"model":"fixture-astra","effort":"high"})

    def test_budget_reserves_each_turn_at_the_launch_boundary(self):
        self.init(task("one"),task("two"))
        self.state.config["limits"].update(reserve_tokens=10,total_tokens=10,daily_tokens=10)
        self.state.control("start",{})
        first=self.state.claim("worker-1","running")
        second=self.state.claim("worker-2","running")
        phase=self.state.phase(first,"implementation",{})
        with self.assertRaisesRegex(BudgetUnavailable,"token limit"):
            self.state.phase(second,"implementation",{})
        self.state.phase_result(phase,{"outcome":"completed","usage":{"input_tokens":8,"output_tokens":2}})
        with self.assertRaisesRegex(BudgetUnavailable,"token limit"):
            self.state.phase(first,"review",{})
        self.state.defer(second,"budget")
        saved=self.state.snapshot()
        self.assertEqual(saved["settings"]["total"]["tokens"],10)
        self.assertEqual(next(row for row in saved["tasks"] if row["id"]=="two")["attempts"],0)

    def test_codex_pilot_uses_persistent_weekly_reserve_instead_of_token_caps(self):
        config=self.state.config
        config.update(backend="codex",erp_enabled=True)
        config["limits"].update(reserve_tokens=10,total_tokens=50,max_turns=1,run_seconds=1)
        self.state.initialize([task("one"),task("two",["one"])],[],"reviewed",queue_kind="project")
        now=2_000_000_000
        reset=now+1000
        with patch("orchestrator.state.time.time",side_effect=lambda: now):
            self.state.control("pilot",{"count":2})
            self.assertIsNone(self.state.claim("worker-1","pilot"))
            self.assertEqual(self.state.snapshot()["settings"]["budget_status"],"weekly quota unavailable")
            def reported(percent):
                self.state.record_provider_limits({
                    "primary":{"used_percent":10,"window_minutes":300,"resets_at":reset},
                    "secondary":{"used_percent":percent,"window_minutes":10080,"resets_at":reset},
                })
            reported(88)
            claim=self.state.claim("worker-1","pilot")
            phase=self.state.phase(claim,"implementation",{})
            self.state.phase_result(phase,{"outcome":"completed","usage":{"input_tokens":400,"cached_input_tokens":360,"output_tokens":20}})
            now+=10
            reported(90)
            with self.assertRaisesRegex(BudgetUnavailable,"weekly reserve"):
                self.state.phase(claim,"review",{})
            self.state.defer(claim,"weekly reserve")
            self.assertEqual(self.state.snapshot()["settings"]["budget_retry_at"],reset)
            self.state.control("set_weekly_reserve",{"percent":2})
            restarted=State(self.state.path,config)
            now+=1
            claim=restarted.claim("worker-1","pilot")
            self.assertEqual(claim["id"],"one")
            self.assertIsNotNone(restarted.phase(claim,"review",{}))
            self.assertEqual(restarted.snapshot()["settings"]["total"]["tokens"],420)
            reported(98)
            self.assertEqual(restarted.snapshot()["settings"]["budget_status"],"weekly reserve")
            reported(0)
            self.assertIsNone(restarted.snapshot()["settings"]["budget_status"])
            now+=181
            self.assertEqual(restarted.snapshot()["settings"]["budget_status"],"weekly quota unavailable")

    def test_codex_pilot_limits_stop_new_turns_and_reset_for_a_new_scope(self):
        self.state.config.update(backend="codex",pilot_limits={"max_turns":1,"run_seconds":5})
        self.state.initialize([task("one"),task("two")],[],"project",queue_kind="project")
        now=2_000_000_000
        with patch("orchestrator.state.time.time",side_effect=lambda: now):
            self.state.record_provider_limits({"primary":{"used_percent":0,"window_minutes":10080,
                                                          "resets_at":now+1000}})
            self.state.control("pilot",{"task_ids":["one","two"]})
            first=self.state.claim("worker-1","pilot")
            second=self.state.claim("worker-2","pilot")
            phase=self.state.phase(first,"implementation",{})
            with self.assertRaisesRegex(BudgetUnavailable,"pilot turn limit"):
                self.state.phase(second,"implementation",{})
            now+=5
            self.state.tick(first)
            self.state.phase_result(phase,{"outcome":"completed"})
            self.state.success(first,"test-first-result","Fixture complete.")
            self.state.defer(second,"pilot limit")

            restarted=State(self.state.path,self.state.config)
            self.assertEqual(restarted.snapshot()["settings"]["budget_status"],"pilot runtime limit")
            self.assertIsNone(restarted.claim("worker-1","pilot"))
            now+=1
            restarted.control("pilot",{"task_ids":["two"]})
            next_claim=restarted.claim("worker-1","pilot")
            self.assertEqual(next_claim["id"],"two")
            self.assertIsNotNone(restarted.phase(next_claim,"implementation",{}))

    def test_rest_scope_updates_queued_contracts_and_limits_worker_context(self):
        primary=task("tag-links")
        old="GET /rest/tags/relationships"
        selected="GET /rest/v2/tags/relationships"
        facts=[{"id":key,"kind":"public-api","title":operation,"package_id":"tag-links","status":"Analyzed","details":{}}
               for key,operation in (("old",old),("new",selected))]
        self.state.initialize([primary],facts,"reviewed",queue_kind="project")
        review={old:{"scope":"legacy-review","evidence":["fixture"]},
                selected:{"scope":"selected-current","evidence":["fixture"]}}
        endpoints=["GET /api/v1/tags",selected]
        self.assertTrue(self.state.apply_rest_scope(review,{"tag-links":endpoints},"rest-scope")["changed"])
        self.assertFalse(self.state.apply_rest_scope(review,{"tag-links":endpoints},"rest-scope")["changed"])
        row=self.state.snapshot()["tasks"][0]
        self.assertEqual(row["details"]["api_endpoints"],endpoints)
        claim=row|{"payload":row["details"]}
        base=self.git("rev-parse","HEAD")
        implementation=planning.bundle(self.state,claim,self.repo,"implementation",base)["task"]
        research=planning.bundle(self.state,claim,self.repo,"research",base)["task"]
        self.assertEqual([fact["title"] for fact in implementation["facts"]],[selected])
        self.assertEqual({fact["title"] for fact in research["facts"]},{old,selected})

    def test_order_write_contract_is_visible_to_its_implementation_package(self):
        operation="POST /rest/orders"
        facts=[{"id":"order-create","kind":"public-api","title":operation,"package_id":"orders.headers",
                "status":"Analyzed","details":{}}]
        self.state.initialize([task("orders.headers"),task("orders.intake",["orders.headers"])],
                              facts,"reviewed",queue_kind="project")
        status={operation:{"scope":"selected-current","evidence":["fixture"],"sourcePackageId":"orders.headers",
                           "implementationPackageId":"orders.intake","contractChecks":["Check replay safety."]}}
        self.state.apply_rest_scope(status,{"orders.headers":[],"orders.intake":[operation]},"order-workflows")
        state=self.state.snapshot()
        self.assertEqual(state["coverage"][0]["package_id"],"orders.intake")
        tasks={row["id"]:row|{"payload":row["details"]} for row in state["tasks"]}
        self.assertEqual(tasks["orders.headers"]["payload"]["api_endpoints"],[])
        bundle=planning.bundle(self.state,tasks["orders.intake"],self.repo,"implementation",self.git("rev-parse","HEAD"))
        row,=bundle["task"]["facts"]
        self.assertEqual(row["title"],operation)
        self.assertEqual(row["details"]["contractChecks"],["Check replay safety."])

    def test_waiting_coordinator_restarts_review_after_budget_reset(self):
        self.init(task())
        self.state.config["limits"].update(daily_tokens=150,reserve_tokens=10)
        day=2_000_000_000//86400*86400
        now=day+86400-100
        shutdown=Event()

        def wait_for(predicate):
            deadline=time.monotonic()+5
            while time.monotonic()<deadline:
                if predicate(self.state.snapshot()):
                    return
                time.sleep(0.03)
            self.fail("Coordinator did not reach the expected state.")

        with patch("orchestrator.state.time.time",side_effect=lambda: now), ThreadPoolExecutor(max_workers=1) as pool:
            self.state.control("start",{})
            pending=pool.submit(Coordinator(self.state,self.repo).run,True,shutdown)
            try:
                wait_for(lambda result: {"turn_deferred","budget_stop"}<=
                         {event["kind"] for event in result["events"]})
                now=day+86400+1
                wait_for(lambda result: result["counts"]=={"done":1})
            finally:
                shutdown.set()
                pending.result(timeout=5)

        result=self.state.snapshot()
        self.assertEqual([attempt["role"] for attempt in reversed(result["attempts"])],["implementation","review"])
        self.assertTrue(any(event["kind"]=="budget_reopened" for event in result["events"]))

    def test_provider_cooldown_applies_to_followup_turns(self):
        self.init(task("one"),task("two"))
        self.state.control("start",{})
        one=self.state.claim("worker-1","running")
        two=self.state.claim("worker-2","running")
        self.state.failure(one,"rate_limit","The provider restricted the fixture.")
        with self.assertRaisesRegex(BudgetUnavailable,"provider cooldown"):
            self.state.phase(two,"review",{})
        saved = self.state.snapshot()
        deferred = next(row for row in saved["tasks"] if row["id"]=="one")
        self.assertEqual((deferred["status"],deferred["attempts"],deferred["failures"]),("queued",0,0))

    def test_reported_quota_delays_a_turn_until_reset(self):
        self.init(task())
        self.state.control("start",{})
        claim=self.state.claim("worker-1","running")
        closes=int(time.time())+600
        self.state.record_provider_limits({"primary":{"used_percent":100,"resets_at":closes}})
        with self.assertRaisesRegex(BudgetUnavailable,"provider cooldown"):
            self.state.phase(claim,"implementation",{})
        self.assertEqual(self.state.snapshot()["settings"]["provider_quota"]["windows"]["primary"]["resets_at"],closes)

    def test_money_caps_reserve_per_turn_and_estimate_cached_input(self):
        self.init(task("one"),task("two"))
        self.state.config["limits"].update(total_cost=1,daily_cost=1,reserve_cost=0.6)
        self.state.config["routing"]["prices"]={"fixture":{"input":2,"cached_input":1,"output":5}}
        self.state.control("start",{})
        one=self.state.claim("worker-1","running")
        two=self.state.claim("worker-2","running")
        phase=self.state.phase(one,"implementation",{"model":"fixture"})
        with self.assertRaisesRegex(BudgetUnavailable,"cost limit"):
            self.state.phase(two,"review",{})
        result={"outcome":"completed","usage":{"input_tokens":100,"cached_input_tokens":20,"output_tokens":30,"cost":999}}
        Coordinator(self.state,self.repo).measure(result,{"model":"fixture"})
        self.state.phase_result(phase,result)
        self.assertEqual(self.state.snapshot()["settings"]["total"]["cost"],0.00033)
        self.assertEqual(self.state.snapshot()["attempts"][0]["cost_kind"],"estimated")

    def test_pilot_never_integrates_a_previous_unrelated_candidate(self):
        self.init(task("one"),task("two"))
        self.state.control("start",{})
        old=self.state.claim("worker-1","running")
        self.state.set_pending_integration(old,"old","older candidate",{})
        self.state.control("pilot",{"count":1,"task_id":"two"})
        self.state.control("pause",{})
        self.assertEqual(self.state.control("resume",{})["mode"],"pilot")
        current=self.state.claim("worker-1","pilot")
        self.assertEqual(current["id"],"two")
        self.state.set_pending_integration(current,"new","pilot candidate",{})
        self.assertEqual([row["id"] for row,_ in self.state.requested_integration()],["two"])
        self.assertEqual(self.state.control("stop",{})["mode"],"stopped")
        self.assertEqual(self.state.requested_integration(),[])

    def test_named_pilot_runs_independent_tasks_together_and_waits_for_dependencies(self):
        unrelated=task("unrelated") | {"priority":0}
        self.init(task("left"),task("right"),task("join",["left","right"]),unrelated)
        for invalid in ({"task_ids":["left","left"]},{"task_ids":["missing"]},
                        {"task_ids":["left","right"],"count":1}):
            with self.assertRaises(ValueError):
                self.state.control("pilot",invalid)
            self.assertEqual(self.state.snapshot()["settings"]["mode"],"stopped")
        self.state.control("set_concurrency",{"concurrency":2})
        self.state.control("pilot",{"task_ids":["left","right","join"]})
        runner=Coordinator(self.state,self.repo)
        fake=runner.fake
        overlap=Barrier(2,timeout=10)

        def wait_for_both_workers(claim, role, worktree, context, phase):
            if role=="implementation" and claim["id"] in {"left","right"}:
                overlap.wait()
            return fake(claim,role,worktree,context,phase)

        runner.fake=wait_for_both_workers
        runner.run()
        result=self.state.snapshot()
        self.assertEqual(result["counts"],{"done":3,"queued":1})
        self.assertEqual(result["settings"]["pilot_targets"],["left","right","join"])
        claims={event["entity"]:event for event in result["events"] if event["kind"]=="claimed"}
        completed={event["entity"]:event["id"] for event in result["events"] if event["kind"]=="completed"}
        self.assertEqual(set(claims),{"left","right","join"})
        self.assertNotEqual(claims["left"]["details"]["worker"],claims["right"]["details"]["worker"])
        self.assertGreater(claims["join"]["id"],max(completed["left"],completed["right"]))

    def test_reopened_pilot_retries_an_interrupted_lease_without_expanding_scope(self):
        self.init(task("one"),task("two"))
        self.state.control("pilot",{"count":1,"task_id":"two"})
        first=self.state.claim("worker-1","pilot")
        self.state.phase(first,"analysis",{})
        self.state.control("pause",{})
        with self.state.connect(True) as db:
            db.execute("UPDATE tasks SET lease_until=0 WHERE id='two'")
        restarted=State(self.state.path,self.state.config)
        restarted.control("resume",{})
        retry=restarted.claim("worker-2","pilot")
        self.assertEqual((retry["id"],retry["attempts"],retry["pilot_run"]),("two",2,first["pilot_run"]))
        self.assertEqual(restarted.snapshot()["attempts"][0]["error_type"],"lease_expired")
        with self.assertRaises(LeaseLost):
            restarted.success(first,"stale","must never be integrated")
        restarted.success(retry,"valid","fresh lease")
        self.assertIsNone(restarted.claim("worker-1","pilot"))

    def test_new_candidate_does_not_inherit_approval_for_same_commit(self):
        self.init(task())
        self.state.config["auto_integrate"]=False
        self.state.control("start",{})
        claim=self.state.claim("worker-1","running")
        self.state.set_pending_integration(claim,"same-sha","first",{})
        self.state.control("integrate",{"task_id":"one"})
        candidate,meta=self.state.requested_integration()[0]
        self.state.integration_failure(candidate,"synthetic conflict")
        claim=self.state.claim("worker-1","running")
        self.state.set_pending_integration(claim,"same-sha","second",{})
        self.assertEqual(self.state.requested_integration(),[])
        self.assertIsNone(self.state.promote(candidate,"base","merge",lambda:self.fail("promoted"),meta))

    def test_discovered_owner_requires_operator_scope_confirmation(self):
        coverage=task("coverage.test",kind="coverage")
        self.init(coverage)
        self.state.control("start",{})
        claim=self.state.claim("worker-1","running")
        inside=task("inside",evidence=["synthetic documentation"])
        outside=task("outside",evidence=["synthetic documentation"])|{"module":"elsewhere"}
        self.state.plan(claim,{"tasks":[inside,outside]})
        self.assertEqual(self.state.control("dry_run",{})["ready"],["inside"])
        with self.assertRaises(ValueError):
            self.state.control("retry",{"task_id":"outside"})
        self.state.control("approve_scope",{"task_id":"outside"})
        self.assertCountEqual(self.state.control("dry_run",{})["ready"],["inside","outside"])

    def test_split_parent_releases_successors_after_readonly_acceptance(self):
        parent=task("parent")
        child=task("child",evidence=["synthetic documentation"])
        parent["proposal"]={"tasks":[child],"split":["child"]}
        self.init(parent,task("consumer",["parent"]))
        self.state.control("start",{})
        runner=Coordinator(self.state,self.repo)
        runner.run()
        snapshot=self.state.snapshot()
        self.assertEqual(snapshot["counts"],{"done":3})
        self.assertEqual([a["role"] for a in snapshot["attempts"] if a["task_id"]=="parent"].count("review"),2)
        self.assertNotIn("fixtures/parent.json",self.git("ls-tree","-r","--name-only",runner.git.ref))

    def test_live_analysis_cache_and_noncapability_verification(self):
        package=task()
        feature=dict(id="process.one",package_id="one",kind="business-process",title="synthetic",status="Specified")
        self.state.config.update(backend="codex",erp_enabled=True,github={"repository":"fixture/repo"})
        self.state.initialize([package],[feature],"project",queue_kind="project")
        with self.state.connect(True) as db:
            self.state.put(db,"github_baseline",{"repository":"fixture/repo"})
        self.state.record_provider_limits({"primary":{"used_percent":0,"window_minutes":10080,"resets_at":time.time()+3600}})
        self.state.control("start",{})
        runner=Coordinator(self.state,self.repo)
        base=runner.git.initialize()
        claim=self.state.claim("worker-1","running")
        called=[]
        def invoke(claim,role,work,context):
            called.append(role)
            return {"outcome":"completed","planning":json.dumps({
                "findings":["Synthetic mapped behavior."],"sources":["contract fixture"],"unknowns":[]})}
        runner.invoke=invoke
        self.assertEqual(runner.analyze(claim,base),runner.analyze(claim,base))
        self.assertEqual(called,["analysis"])
        file="tests/Feature/ScenarioTest.php"
        result={"verification":[{"feature_id":"process.one","test_path":file,
                                 "contract_evidence":"Synthetic independent result"}]}
        proof,=runner.verification_proofs(claim,result,[file])
        self.state.success(claim,base,"verified",verified=[proof["feature_id"]])
        self.assertEqual(self.state.snapshot()["coverage_counts"],{"Verified":1})

    def test_analysis_cache_reuses_source_evidence_until_its_inputs_change(self):
        self.init(task())
        self.state.control("pilot",{"task_ids":["one"]})
        runner=Coordinator(self.state,self.repo)
        original=runner.git.initialize()
        claim=self.state.claim("worker-1","pilot")

        def analyzed(claim, role, worktree, context):
            return {"outcome":"completed","planning":json.dumps({
                "findings":["Synthetic mapped behavior."],"sources":["contract fixture"],"unknowns":[]})}

        with patch.object(runner,"invoke",side_effect=analyzed) as invoke:
            evidence=runner.analyze(claim,original)
            with self.state.connect(True) as db:
                self.state.event(db,"review_findings","one",{"summary":"Synthetic candidate defect."})
            (self.repo/"README.md").write_text("Unrelated documentation.\n")
            self.git("add","README.md")
            self.git("commit","-qm","Unrelated documentation")
            unrelated=self.git("rev-parse","HEAD")
            self.assertEqual(runner.analyze(claim,unrelated),evidence)
            self.assertEqual(invoke.call_count,1)

            self.state.record_observations([{"kind":"business-process","package_id":"one",
                                             "title":"Synthetic process","evidence":"Source contract revision."}])
            runner.analyze(claim,unrelated)
            self.assertEqual(invoke.call_count,2)

            spec=self.repo/"openspec"/"changes"/"add-one"/"proposal.md"
            spec.parent.mkdir(parents=True)
            spec.write_text("Updated contract for the selected task.\n")
            self.git("add","openspec")
            self.git("commit","-qm","Selected task contract")
            changed_contract=self.git("rev-parse","HEAD")
            runner.analyze(claim,changed_contract)
            self.assertEqual(invoke.call_count,3)

            decision,_=self.state.block(claim,{"question":"Which synthetic result should be retained?"})
            self.state.decision(decision,"answer","Retain the latest synthetic result.")
            claim=self.state.claim("worker-1","pilot")
            runner.analyze(claim,changed_contract)
            self.assertEqual(invoke.call_count,4)

    def test_seal_checks_removed_source_of_a_rename(self):
        guard=self.repo/"tests/Architecture/Guard.php"
        guard.parent.mkdir(parents=True)
        guard.write_text("<?php\n")
        self.git("add",".")
        self.git("commit","-qm","Add a synthetic guard")
        self.state.config["backend"]="codex"
        runner=Coordinator(self.state,self.repo)
        base=runner.git.initialize()
        with runner.git.checkout("synthetic-rename",base) as work:
            target=work/"tests/Feature/Guard.php"
            target.parent.mkdir()
            (work/"tests/Architecture/Guard.php").rename(target)
            with self.assertRaisesRegex(PhaseError,"protected"):
                runner.git.seal(work,base,{"id":"one","attempt_id":"test"})

    def test_native_scope_requires_planned_operations_and_rejects_unassigned_additions(self):
        contract=self.repo/"openapi/v1.json"
        contract.parent.mkdir()
        contract.write_text(json.dumps({"paths":{"/api/v1/health":{"get":{}}}}))
        self.git("add",".")
        self.git("commit","-qm","Baseline native contract")
        runner=Coordinator(self.state,self.repo)
        base=runner.git.initialize()
        claim={"payload":{"api_endpoints":["GET /api/v1/entries","GET /rest/example"]}}
        with runner.git.checkout("native-scope",base) as work:
            with self.assertRaisesRegex(PhaseError,"Missing planned native operations"):
                runner.git.require_native_api_scope(work,base,claim)
            paths={"/api/v1/health":{"get":{}},"/api/v1/entries":{"get":{}}}
            candidate=work/"openapi/v1.json"
            candidate.write_text(json.dumps({"paths":paths}))
            runner.git.require_native_api_scope(work,base,claim)
            paths["/api/v1/entries"]["post"]={}
            candidate.write_text(json.dumps({"paths":paths}))
            with self.assertRaisesRegex(PhaseError,"Unplanned native operations"):
                runner.git.require_native_api_scope(work,base,claim)

    def test_pest_report_excludes_skipped_and_nonrepository_tests(self):
        report=self.root/"pest.xml"
        report.write_text("""<testsuites><testsuite file="tests/Feature/ScenarioTest.php">
            <testcase file="tests/Feature/ScenarioTest.php::a passing test"/>
            <testcase file="/workspace/tests/Feature/SkippedTest.php"><skipped/></testcase>
            <testcase file="/elsewhere/tests/Feature/UnownedTest.php"/>
            </testsuite></testsuites>""")
        self.assertEqual(passing_tests(report),{"tests/Feature/ScenarioTest.php"})

    def test_pest_report_resolves_phpunit_classes_to_workspace_test_files(self):
        test_file = self.root / "tests/Feature/CoreImportTest.php"
        test_file.parent.mkdir(parents=True)
        test_file.touch()
        report = self.root / "phpunit.xml"
        report.write_text(r"""<testsuites><testsuite file="Core Import (Tests\Feature\CoreImport)">
            <testcase file="Core Import (Tests\Feature\CoreImport)::a passing test" class="Tests\Feature\CoreImportTest"/>
            <testcase file="External (Vendor\External)::an external test" class="Vendor\ExternalTest"/>
            <testcase file="Missing (Tests\Missing)::an unresolved test" class="Tests\MissingTest"/>
            </testsuite></testsuites>""")
        self.assertEqual(passing_tests(report, self.root), {"tests/Feature/CoreImportTest.php"})

    def test_table_gap_backfill_keeps_existing_project_state(self):
        tasks=[task()]
        initial=[dict(id="capability.one",package_id="one",kind="capability",title="synthetic",status="Specified")]
        self.state.initialize(tasks,initial,digest([tasks,initial]),queue_kind="project")
        self.state.control("priority",{"task_id":"one","priority":0})
        expanded=initial+[dict(id="unknown.table",package_id="one",kind="unknown",title="synthetic gap",
                               status="Unknown",details={"table_gap":True,"positions":[1]})]
        self.state.initialize(tasks,expanded,digest([tasks,expanded]),queue_kind="project")
        self.state.initialize(tasks,expanded,digest([tasks,expanded]),queue_kind="project")
        snapshot=self.state.snapshot()
        self.assertEqual(snapshot["tasks"][0]["priority"],0)
        self.assertEqual(snapshot["coverage_counts"],{"Specified":1,"Unknown":1})
        with self.assertRaisesRegex(ValueError,"Baseline changed"):
            self.state.initialize([task("unrelated")],expanded,"different",queue_kind="project")

if __name__=="__main__":
    unittest.main()
