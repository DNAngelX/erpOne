"""Commands for the local coordinator. No paid inference on installation or inspection."""
import argparse
import copy
import fcntl
import json
import os
from pathlib import Path
import signal
import subprocess
import sys
import tempfile
import sqlite3
from threading import Event

from . import planning
from .runner import Coordinator
from .state import State, digest, safe_id, waves

ROOT=Path(__file__).absolute().parent
DEFAULT=ROOT/"config.example.json"
BOOTSTRAP_ROLLBACK_PATH="app/Modules/Import/Database/Migrations/2026_01_01_000003_create_import_tables.php"
BOOTSTRAP_ROLLBACK_BLOB="c82fff765635dd498068ed23283b4f37bd2bac06"


def merge(settings, override):
    result=copy.deepcopy(settings)
    for k,v in override.items():
        result[k]=merge(result[k],v) if isinstance(v,dict) and isinstance(result.get(k),dict) else v
    return result


def configuration(path):
    cfg=merge(planning.read(DEFAULT),planning.read(path) if path else {})
    if cfg["backend"] not in {"simulation","dry_run","codex"}:
        raise ValueError("Invalid backend.")
    for name in ("auto_integrate","erp_enabled"):
        if type(cfg[name]) is not bool:
            raise ValueError(f"{name} must be a boolean.")
    if cfg["github"] is not None:
        from .github_gate import REPOSITORY
        github=cfg["github"]
        if (not isinstance(github,dict) or set(github)!={"repository","token_file"}
            or not isinstance(github["repository"],str) or not REPOSITORY.fullmatch(github["repository"])
            or not isinstance(github["token_file"],str) or Path(github["token_file"]).parent != Path("/etc/erp-orchestrator")):
            raise ValueError("Configure a GitHub owner/repository and a credential file directly under /etc/erp-orchestrator.")
    for name in ("workers","max_workers","max_attempts","circuit_limit","lease_seconds","phase_idle_seconds","gate_seconds","pilot_cap"):
        if type(cfg[name]) is not int or cfg[name]<1:
            raise ValueError(f"{name} must be a positive integer.")
    if not cfg["workers"]<=cfg["max_workers"]<=32 or cfg["lease_seconds"]<5:
        raise ValueError("Invalid concurrency or lease window.")
    for name in ("run_seconds","daily_tokens","total_tokens","reserve_tokens","max_turns"):
        val=cfg["limits"][name]
        if type(val) is not int or val<1:
            raise ValueError(f"limits.{name} must be a positive integer.")
    pilot=cfg["pilot_limits"]
    if not isinstance(pilot,dict) or set(pilot)!={"max_turns","run_seconds"}:
        raise ValueError("Invalid pilot limit configuration.")
    for name,value in pilot.items():
        if value is not None and (type(value) is not int or value<1):
            raise ValueError(f"pilot_limits.{name} must be null or a positive integer.")
    workflow=cfg["workflow"]
    if not isinstance(workflow,dict) or set(workflow)!={"routine_packages","standard_packages"}:
        raise ValueError("Invalid workflow configuration.")
    assigned=set()
    for packages in workflow.values():
        if not isinstance(packages,list):
            raise ValueError("Each workflow package list must be an array.")
        for package in packages:
            if safe_id(package) in assigned:
                raise ValueError("A package may be assigned only one compact workflow.")
            assigned.add(package)
    weekly=cfg["weekly_quota"]
    if not isinstance(weekly,dict) or set(weekly)!={"reserve_percent","max_age_seconds"}:
        raise ValueError("Invalid weekly quota configuration.")
    if type(weekly["reserve_percent"]) is not int or not 1<=weekly["reserve_percent"]<=99:
        raise ValueError("weekly_quota.reserve_percent must be between 1 and 99.")
    if type(weekly["max_age_seconds"]) is not int or weekly["max_age_seconds"]<60:
        raise ValueError("weekly_quota.max_age_seconds must be at least 60.")
    for name in ("daily_cost","total_cost"):
        val=cfg["limits"][name]
        if val is not None and (type(val) not in (float,int) or not 0<val<1e8):
            raise ValueError(f"limits.{name} must be null or a finite positive amount.")
    if (cfg["limits"]["daily_cost"] is None)!=(cfg["limits"]["total_cost"] is None):
        raise ValueError("Define daily and total monetary caps together.")
    for name in ("retry_delay","rate_cooldown","coverage_review_seconds"):
        if type(cfg[name]) is not int or cfg[name]<0:
            raise ValueError(f"{name} must be a nonnegative integer.")
    if not isinstance(cfg["limits"]["reserve_cost"],(int,float)) or not 0<=cfg["limits"]["reserve_cost"]<1e8:
        raise ValueError("limits.reserve_cost must be finite and nonnegative.")
    for rates in cfg["routing"].get("prices",{}).values():
        if not {"input","output"}<=set(rates) or any(type(v) not in (int,float) or not 0<=v<1e8 for v in rates.values()):
            raise ValueError("Each monetary estimate needs finite nonnegative input/output rates.")
    profiles=cfg["routing"].get("profiles")
    if profiles is not None:
        if not isinstance(profiles,dict) or set(profiles)!={"routine","standard","complex","critical"}:
            raise ValueError("Define all four routing profiles.")
        for profile in profiles.values():
            if not isinstance(profile,dict):
                raise ValueError("Each routing profile requires a model and effort.")
            fallbacks=profile.get("fallbacks",[])
            if not isinstance(fallbacks,list) or any(
                not isinstance(route,dict) or any(not isinstance(route.get(key),str) or not route[key]
                                                for key in ("model","effort"))
                for route in [profile,*fallbacks]
            ):
                raise ValueError("Each routing profile and fallback requires a model and effort.")
    return cfg


def sim_data(path=ROOT/"simulation.json"):
    tasks=planning.read(path)["tasks"]
    feats=[{"id":"capability."+task["id"],"package_id":task["id"],"kind":"capability","title":task["id"],"status":"Specified"} for task in tasks]
    return tasks,feats,digest(tasks)


def demo():
    with tempfile.TemporaryDirectory(prefix="erp-orchestration-pilot-") as directory:
        path=Path(directory)
        repo=path/"repo"
        repo.mkdir()
        def git(*args):
            subprocess.run(["git","-C",str(repo),"-c","user.name=ERP fixture","-c","user.email=fixture@example.test",*args],check=True,capture_output=True)
        git("init","-q")
        git("commit","--allow-empty","-qm","Fixture baseline")
        cfg=merge(configuration(None),{"auto_integrate":True,"retry_delay":0})
        state=State(path/"private"/"queue.sqlite3",cfg)
        state.initialize(*sim_data())
        state.control("start",{})
        Coordinator(state,repo).run()
        s=state.snapshot()
        assert s["counts"]=={"done":2,"blocked":1,"queued":1},s["counts"]
        if len(s["decisions"])!=1:
            raise RuntimeError("The simulation did not persist its decision.")
        restarted=State(state.path,cfg)
        restarted.control("decision",{"decision_id":s["decisions"][0]["id"],"operation":"answer","value":"Reject the duplicate."})
        Coordinator(restarted,repo).run()
        final=restarted.snapshot()
        assert final["counts"]=={"done":4},final["counts"]
        return {"simulation":"passed","tasks":final["counts"],"review_sessions":sum(a["role"]=="review" for a in final["attempts"]),
                "recorded_attempts":len(final["attempts"]),"coverage":final["coverage_counts"],"decision_state":final["decisions"][0]["status"]}


def improvement(state):
    from collections import Counter
    with state.connect() as db:
        rows=db.execute("""SELECT role,COALESCE(error_type,result),model,COUNT(*),
            SUM(input_tokens+output_tokens),COUNT(input_tokens+output_tokens)
            FROM attempts WHERE finished IS NOT NULL AND result!='completed'
            GROUP BY role,COALESCE(error_type,result),model ORDER BY role,2,model""").fetchall()
    errors=Counter()
    usage=Counter()
    missing=Counter()
    observed=Counter()
    for role,kind,model,count,tokens,observations in rows:
        errors[role,kind]+=count
        name=model or "unknown"
        usage[name]+=tokens if tokens is not None else 0
        missing[name]+=count-observations
        observed[name]+=observations
    fixes={
        "review_changes_requested":("erp-independent-code-review","Turn repeated review findings into explicit acceptance cases and check that the implementation prompt supplies them."),
        "invalid_output":("Worker prompt","Test the structured response contract with synthetic malformed and accepted replies."),
        "rate_limit":("Model routing","Replay throttling with a synthetic rate limit and compare cooldown settings while retaining the configured caps."),
        "timeout":("Context bundle","Measure prompt size and timeout rate on a representative package before changing excerpt or split thresholds."),
        "worker_report":("Phase guidance","Reproduce the failed requirement with a fixture and update the guidance for this role."),
    }
    proposals=[]
    for (role,kind),count in sorted(errors.items()):
        if count>1:
            target, experiment=fixes.get(kind,("Phase guidance","Reproduce the recorded error class in an isolated fixture before changing how this phase works."))
            proposals.append(dict(role=role,error=kind,count=count,target=target,experiment=experiment))
    return {"review_required":True,"proposals":proposals,
            "tokens_on_non_successful_attempts":{name:count if observed[name] else None for name,count in usage.items()},
            "non_successful_attempts_without_token_counters":dict(missing)}


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--state",default=str(Path.home()/".local/state/erp-orchestrator/queue.sqlite3"))
    parser.add_argument("--config",default=os.environ.get("ERP_ORCHESTRATOR_CONFIG"))
    parser.add_argument("--repo",default=str(ROOT.parent))
    commands=parser.add_subparsers(dest="command",required=True)
    init=commands.add_parser("init")
    init.add_argument("--plan")
    init.add_argument("--profiles")
    init.add_argument("--fixtures", type=Path)
    run=commands.add_parser("run")
    run.add_argument("--wait",action="store_true")
    web=commands.add_parser("dashboard")
    web.add_argument("--host",default="127.0.0.1")
    web.add_argument("--port",default=8090,type=int)
    web.add_argument("--tls-cert")
    web.add_argument("--tls-key")
    ctl=commands.add_parser("control")
    ctl.add_argument("action")
    ctl.add_argument("payload",default="{}",nargs="?")
    security=commands.add_parser("security-audit")
    security.add_argument("--online",action="store_true")
    observe=commands.add_parser("import-observations")
    observe.add_argument("file")
    rest=commands.add_parser("apply-rest-scope")
    rest.add_argument("--plan",required=True)
    readiness=commands.add_parser("apply-module-readiness")
    readiness.add_argument("file",type=Path)
    github=commands.add_parser("adopt-github-baseline")
    github.add_argument("--previous",required=True)
    github.add_argument("--tree",required=True)
    for name in ("status","models","provider-limits","demo","adopt-foundation","export-plan","export-decisions","improvement","backup"):
        commands.add_parser(name)
    args=parser.parse_args()
    cfg=configuration(args.config)
    if args.command=="demo":
        return demo()
    if args.command=="models":
        from .codex import discover
        return discover(cfg["codex_binary"])
    if args.command=="provider-limits":
        from .codex import provider_limits
        windows=provider_limits(cfg["codex_binary"])
        return {"available":windows is not None,"windows":windows}
    if args.command=="security-audit":
        from .security import audit
        return audit(args.repo,args.online)
    state=State(args.state,cfg)
    if args.command=="init":
        if cfg["backend"]=="dry_run":
            if not args.fixtures or args.plan or args.profiles:
                raise ValueError("An isolated dry run requires --fixtures.")
            from .dry_run import check_repo, load_fixtures
            check_repo(args.repo, cfg["baseline_ref"])
            data=load_fixtures(args.fixtures)
        elif args.fixtures:
            raise ValueError("--fixtures requires the dry_run backend.")
        elif args.plan:
            data=planning.import_plan(args.plan,args.profiles)
        elif cfg["backend"]=="simulation":
            data=sim_data()
        else:
            raise ValueError("A reviewed master plan is required for a live queue.")
        kind="dry_run" if cfg["backend"]=="dry_run" else "project" if args.plan else "fixture"
        state.initialize(*data,queue_kind=kind)
        if args.plan and (Path(args.plan)/"rest-compatibility.json").is_file():
            state.apply_rest_scope(*planning.rest_compatibility_scope(args.plan))
        return {"tasks":len(data[0]),"features":len(data[1]),"mode":"stopped"}
    if args.command=="run":
        shutdown=Event()
        def stop(*_):
            if args.wait:
                shutdown.set()
            else:
                state.control("stop",{})
        signal.signal(signal.SIGTERM,stop)
        signal.signal(signal.SIGINT,stop)
        Coordinator(state,args.repo).run(args.wait,shutdown if args.wait else None)
        return state.snapshot()["counts"]
    if args.command=="dashboard":
        from .dashboard import serve
        serve(state,args.host,args.port,args.tls_cert,args.tls_key)
        return None
    if args.command=="control":
        return state.control(args.action,json.loads(args.payload))
    if args.command=="status":
        return state.snapshot()
    if args.command=="backup":
        return state.backup()
    if args.command=="apply-module-readiness":
        return state.apply_module_readiness(planning.read(args.file))
    if args.command=="adopt-github-baseline":
        from .github_gate import GitHubGate, SHA
        if cfg["backend"]!="codex" or any(not SHA.fullmatch(value) for value in (args.previous,args.tree)):
            raise ValueError("Baseline adoption requires a live repository and exact previous commit and audited tree SHAs.")
        coordinator=Coordinator(state,args.repo)
        with state.path.with_suffix(".lock").open("a") as lock:
            try:
                fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
            except BlockingIOError as exc:
                raise ValueError("Stop the coordinator service before adopting the GitHub baseline.") from exc
            gate=GitHubGate(cfg["github"])
            coordinator.git.assert_detached_ref()
            coordinator.state.recover_promotion(coordinator.git.current())
            remote,protection=gate.protected_tip()
            checks=gate.checked_commit(remote)
            coordinator.git.fetch_github_main(gate,remote)
            if coordinator.git.git("rev-parse",remote+"^{tree}").stdout.strip()!=args.tree:
                raise ValueError("GitHub main does not match the audited bootstrap tree.")
            if coordinator.git.current()!=args.previous:
                raise ValueError("The local integration reference changed before adoption.")
            changes=coordinator.git.git("diff","--name-only","--no-renames","-z",args.previous,remote).stdout.split("\0")
            for path in filter(None,changes):
                if path==BOOTSTRAP_ROLLBACK_PATH and coordinator.git.git(
                    "rev-parse",remote+":"+path,check=False
                ).stdout.strip()==BOOTSTRAP_ROLLBACK_BLOB:
                    continue
                if path not in {"AGENTS.md","README.md","Dockerfile","compose.yaml"} and not path.startswith(
                    ("orchestrator/",".github/",".agents/skills/")
                ):
                    raise ValueError("Bootstrap would alter an existing application, contract or data path.")
            return state.adopt_github_baseline(args.previous,remote,{"repository":gate.repo,"protection":protection,
                "tree":args.tree,"checks":checks,"commit":remote},
                lambda:coordinator.git.git("update-ref",coordinator.git.ref,remote,args.previous))
    if args.command=="adopt-foundation":
        coordinator=Coordinator(state,args.repo)
        known=("core.foundation","core.api","core.security")
        with state.path.with_suffix(".lock").open("a") as lock:
            try:
                fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
            except BlockingIOError as exc:
                raise ValueError("Stop the coordinator before adopting the tested Foundation.") from exc
            with state.connect() as db:
                graph=state.graph(db)
                if not set(known)<=graph.keys() or any(not set(graph[k])<=set(known) for k in known):
                    raise ValueError("The reviewed Foundation graph does not match the initialized queue.")
            head=coordinator.git.initialize()
            coordinator.state.recover_promotion(head)
            with coordinator.git.checkout("adopt-"+head[:12],head) as checkout:
                coordinator.gates(checkout,"foundation")
            with state.connect(True) as db:
                if state.get(db,"recovery_required"):
                    raise ValueError("The integration ref must be reconciled before adoption.")
                for key in known:
                    row=db.execute("SELECT id,status FROM tasks WHERE id=?",(key,)).fetchone()
                    if row["status"]=="done":
                        continue
                    if row["status"]!="queued":
                        raise ValueError("Adoption requires queued Foundation tasks.")
                    state.complete(db,row,head,"Existing Foundation independently rechecked in isolated MariaDB and Redis.")
                state.event(db,"foundation_adopted",details={"sha":head,"tasks":list(known)})
        return {"adopted":list(known),"sha":head}
    if args.command=="import-observations":
        return state.record_observations(planning.read(args.file))
    if args.command=="apply-rest-scope":
        return state.apply_rest_scope(*planning.rest_compatibility_scope(args.plan))
    if args.command=="export-decisions":
        return state.decisions_specs()
    if args.command=="improvement":
        return improvement(state)
    if args.command=="export-plan":
        phase=state.snapshot()
        graph={t["id"]:t["dependencies"] for t in phase["tasks"]}
        return {"tasks":[dict(id=t["id"],status=t["status"],priority=t["priority"],module=t["module"],domain=t["domain"],
                             dependencies=t["dependencies"],plan=t["details"]) for t in phase["tasks"]],
                "dependencies":graph,"start_waves":waves(graph),"rest_scope_revision":phase["settings"]["rest_scope_revision"]}
    raise AssertionError("Unexpected CLI command.")


if __name__=="__main__":
    try:
        output=main()
        if output is not None:
            print(json.dumps(output,indent=2,ensure_ascii=False))
    except (ValueError,RuntimeError,OSError,sqlite3.Error) as exc:
        print(f"ERP orchestrator: {exc}",file=sys.stderr)
        sys.exit(1)
