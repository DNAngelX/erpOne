"""Transactional project state. The coordinator and dashboard share this interface."""
from __future__ import annotations

import hashlib
import json
import os
import re
import sqlite3
import tempfile
import time
import uuid
from collections import Counter
from contextlib import closing, contextmanager
from pathlib import Path

FINAL = {"done", "cancelled"}
MODEL_SCOPES = ("roles", "domains", "modules", "tasks", "workers")
MODEL_ROLES = ("analysis", "implementation", "review", "planning", "research", "coverage")
COVERAGE = ("Discovered", "Analyzed", "Specified", "Implemented", "Tested", "Verified", "Blocked", "Unknown", "Explicitly Out of Scope")
IDENTIFIER = re.compile(r"[a-zA-Z0-9][a-zA-Z0-9._-]{0,119}\Z")
SCHEMA = """
CREATE TABLE IF NOT EXISTS settings(key TEXT PRIMARY KEY, value TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS tasks(
 id TEXT PRIMARY KEY, module TEXT NOT NULL, domain TEXT NOT NULL, status TEXT NOT NULL,
 priority INTEGER NOT NULL, payload TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0,
 generation INTEGER NOT NULL DEFAULT 0, worker TEXT, lease_until REAL, attempt_id TEXT,
 available REAL NOT NULL DEFAULT 0, summary TEXT, sha TEXT, fingerprint TEXT, failures INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS dependencies(
 task_id TEXT NOT NULL REFERENCES tasks(id), prerequisite TEXT NOT NULL REFERENCES tasks(id),
 PRIMARY KEY(task_id, prerequisite)
);
CREATE TABLE IF NOT EXISTS attempts(
 id TEXT PRIMARY KEY, task_id TEXT NOT NULL REFERENCES tasks(id), worker TEXT NOT NULL, role TEXT NOT NULL,
 model TEXT, effort TEXT, session_id TEXT, started REAL NOT NULL, finished REAL, result TEXT,
 error_type TEXT, input_tokens INTEGER, output_tokens INTEGER, cached_input_tokens INTEGER,
 cost REAL, cost_kind TEXT, summary TEXT, reasoning_output_tokens INTEGER
);
CREATE TABLE IF NOT EXISTS attempt_resources(
 id TEXT PRIMARY KEY REFERENCES attempts(id), cpu_seconds REAL, peak_rss_kib INTEGER, scope TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS candidate_reviews(
 phase_id TEXT PRIMARY KEY REFERENCES attempts(id), sha TEXT NOT NULL, decision TEXT
);
CREATE TABLE IF NOT EXISTS decisions(
 id TEXT PRIMARY KEY, fingerprint TEXT NOT NULL UNIQUE, domain TEXT NOT NULL, module TEXT NOT NULL,
 question TEXT NOT NULL, status TEXT NOT NULL, details TEXT NOT NULL, answer TEXT, priority INTEGER NOT NULL,
 created REAL NOT NULL
);
CREATE TABLE IF NOT EXISTS decision_tasks(decision_id TEXT REFERENCES decisions(id), task_id TEXT REFERENCES tasks(id), PRIMARY KEY(decision_id,task_id));
CREATE TABLE IF NOT EXISTS history(id INTEGER PRIMARY KEY, decision_id TEXT REFERENCES decisions(id), at REAL, operation TEXT, value TEXT);
CREATE TABLE IF NOT EXISTS coverage(
 id TEXT PRIMARY KEY, package_id TEXT REFERENCES tasks(id), kind TEXT NOT NULL, title TEXT NOT NULL,
 status TEXT NOT NULL, details TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS feature_prerequisites(
 task_id TEXT NOT NULL REFERENCES tasks(id), feature_id TEXT NOT NULL REFERENCES coverage(id),
 PRIMARY KEY(task_id, feature_id)
);
CREATE TABLE IF NOT EXISTS specification_revisions(
 decision_id TEXT REFERENCES decisions(id), revision INTEGER NOT NULL REFERENCES history(id),
 task_id TEXT NOT NULL REFERENCES tasks(id), body TEXT NOT NULL, PRIMARY KEY(decision_id,revision,task_id)
);
CREATE TABLE IF NOT EXISTS context_cache(cache_key TEXT PRIMARY KEY, revision TEXT NOT NULL, body TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS events(id INTEGER PRIMARY KEY, at REAL NOT NULL, kind TEXT NOT NULL, entity TEXT, details TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS workers(id TEXT PRIMARY KEY, mode TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS pilot_tasks(task_id TEXT PRIMARY KEY REFERENCES tasks(id));
CREATE TABLE IF NOT EXISTS test_runs(
 id INTEGER PRIMARY KEY, task_id TEXT REFERENCES tasks(id), stage TEXT NOT NULL, sha TEXT NOT NULL,
 started REAL NOT NULL, finished REAL NOT NULL, status TEXT NOT NULL, files TEXT NOT NULL, summary TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS tasks_status ON tasks(status, available, priority);
CREATE INDEX IF NOT EXISTS deps_reverse ON dependencies(prerequisite);
CREATE INDEX IF NOT EXISTS attempts_task ON attempts(task_id, started);
CREATE INDEX IF NOT EXISTS attempts_session ON attempts(session_id);
CREATE INDEX IF NOT EXISTS test_runs_commit ON test_runs(task_id,stage,sha,id);
"""

def encode(value):
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":"), allow_nan=False)


def digest(value):
    return hashlib.sha256(encode(value).encode()).hexdigest()


def safe_id(value):
    if not isinstance(value, str) or not IDENTIFIER.fullmatch(value):
        raise ValueError("Invalid identifier.")
    return value


def text(value, limit=2000):
    """Only store/display bounded summaries; raw terminal transcripts are excluded."""
    value = str(value or "")[:limit]
    value = re.sub(r"(?i)(bearer\s+|sk-(?:proj-)?)[A-Za-z0-9_.-]{8,}", "[redacted]", value)
    value = re.sub(r"[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}", "[email]", value)
    return "".join(char for char in value if char in "\n\t" or ord(char) >= 32)


def waves(graph):
    """Validate unknown prerequisites and cycles while computing earliest start waves."""
    missing = {dep for deps in graph.values() for dep in deps if dep not in graph}
    if missing:
        raise ValueError(f"Unknown prerequisites: {', '.join(sorted(missing))}")
    completed, left, result = set(), set(graph), []
    while left:
        ready = sorted(k for k in left if set(graph[k]) <= completed)
        if not ready:
            raise ValueError(f"Dependency cycle: {', '.join(sorted(left))}")
        result.append(ready)
        completed.update(ready)
        left.difference_update(ready)
    return result


class LeaseLost(RuntimeError):
    pass


class BudgetUnavailable(RuntimeError):
    pass


class State:
    def __init__(self, path, config):
        self.path = Path(path).resolve()
        self.path.parent.mkdir(parents=True, mode=0o700, exist_ok=True)
        self.config = config
        with self.connect() as db:
            db.executescript(SCHEMA)
            db.execute("PRAGMA journal_mode=WAL")
            for key, value in {
                "mode": "stopped", "concurrency": config["workers"], "overrides": {},
                "pilot_remaining": 0, "started": None, "cooldown_until": 0,
                "recovery_required": False, "pilot_task": None,
            }.items():
                db.execute("INSERT OR IGNORE INTO settings VALUES (?,?)", (key, encode(value)))
        with self.connect(True) as db:
            self.migrate_attempt_usage(db)
        self.path.chmod(0o600)

    @staticmethod
    def migrate_attempt_usage(db):
        if "reasoning_output_tokens" not in {row["name"] for row in db.execute("PRAGMA table_info(attempts)")}:
            db.execute("ALTER TABLE attempts ADD COLUMN reasoning_output_tokens INTEGER")

    @contextmanager
    def connect(self, write=False):
        db = sqlite3.connect(self.path, isolation_level=None, timeout=15)
        db.row_factory = sqlite3.Row
        db.execute("PRAGMA foreign_keys=ON")
        try:
            db.execute("BEGIN IMMEDIATE" if write else "BEGIN")
            yield db
            if db.in_transaction:
                db.commit()
        except BaseException:
            db.rollback()
            raise
        finally:
            db.close()

    @staticmethod
    def get(db, key):
        row = db.execute("SELECT value FROM settings WHERE key=?", (key,)).fetchone()
        return json.loads(row[0]) if row else None

    @staticmethod
    def put(db, key, value):
        db.execute("INSERT INTO settings VALUES (?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value",
                   (key, encode(value)))

    @staticmethod
    def event(db, kind, entity=None, details=None):
        db.execute("INSERT INTO events(at,kind,entity,details) VALUES (?,?,?,?)", (time.time(), kind, entity, encode(details or {})))

    @staticmethod
    def graph(db):
        result = {r[0]: [] for r in db.execute("SELECT id FROM tasks")}
        for task, dep in db.execute("SELECT task_id,prerequisite FROM dependencies ORDER BY 1,2"):
            result[task].append(dep)
        return result

    @staticmethod
    def insert_task(db, task):
        safe_id(task["id"])
        db.execute("INSERT INTO tasks(id,module,domain,status,priority,payload) VALUES (?,?,?,?,?,?)",
                   (task["id"], text(task["module"], 100), text(task.get("domain",task["module"]), 100),
                    "queued", int(task.get("priority", 2)), encode(task)))

    def initialize(self, tasks, features, revision, queue_kind="fixture"):
        if queue_kind not in {"fixture", "dry_run", "project"}:
            raise ValueError("Invalid queue kind.")
        ids = {x["id"] for x in tasks}
        if len(ids) != len(tasks):
            raise ValueError("Duplicate initial task id.")
        waves({x["id"]: x.get("dependencies", []) for x in tasks})
        with self.connect(True) as db:
            previous = self.get(db, "baseline_revision")
            if previous is not None:
                if self.get(db, "queue_kind") not in {None, queue_kind}:
                    raise ValueError("The initialized queue is of a different kind.")
                if previous != revision:
                    additions=[item for item in features if item.get("details",{}).get("table_gap")]
                    legacy=[item for item in features if not item.get("details",{}).get("table_gap")]
                    if queue_kind!="project" or not additions or previous!=digest([tasks,legacy]):
                        raise ValueError("Baseline changed. Use a new state file or reconcile via dynamic planning.")
                    if self.get(db,"mode")!="stopped" or db.execute("SELECT 1 FROM tasks WHERE status='running' LIMIT 1").fetchone():
                        raise ValueError("Stop the project before updating the evidence catalog.")
                    for item in additions:
                        self.insert_feature(db,item)
                    self.put(db,"baseline_revision",revision)
                    self.event(db,"table_evidence_backfilled",details={"count":len(additions)})
                self.put(db, "queue_kind", queue_kind)
                return
            for task in tasks:
                self.insert_task(db, task)
            for task in tasks:
                db.executemany("INSERT INTO dependencies VALUES (?,?)",
                               [(task["id"], dep) for dep in set(task.get("dependencies", []))])
            for item in features:
                self.insert_feature(db, item)
            self.put(db, "baseline_revision", revision)
            self.put(db, "queue_kind", queue_kind)
            self.event(db, "initialized", details={"tasks": len(tasks), "coverage": len(features)})

    def backend_matches_queue(self, db):
        kind = self.get(db, "queue_kind")
        return kind == {"simulation":"fixture", "dry_run":"dry_run", "codex":"project"}[self.config["backend"]]

    def rollout_allowed(self, db):
        if self.config["backend"]!="codex":
            return True
        github=self.config.get("github")
        baseline=self.get(db,"github_baseline") or {}
        return bool(self.config["erp_enabled"] and github and baseline.get("repository")==github["repository"])

    def adopt_github_baseline(self, previous, remote, receipt, updater):
        with self.connect(True) as db:
            if (self.get(db,"mode")!="stopped" or self.get(db,"queue_kind")!="project"
                or self.get(db,"integration_head")!=previous or self.get(db,"recovery_required")
                or self.get(db,"promotion_intent") or self.get(db,"github_baseline")
                or db.execute("SELECT 1 FROM tasks WHERE status IN ('running','awaiting_integration') LIMIT 1").fetchone()):
                raise ValueError("GitHub adoption needs a stopped project on the verified previous integration reference.")
            self.put(db,"github_bootstrap_intent",{"from":previous,"to":remote,"evidence":receipt})
        updater()
        self.recover_promotion(remote)
        return {"mode":"stopped","integration_head":remote,"github_baseline":receipt}

    def apply_module_readiness(self, plan):
        revision=digest(plan)
        if plan["schema_version"]!=1:
            raise ValueError("Unsupported module readiness plan.")
        with self.connect(True) as db:
            if self.get(db,"queue_kind")!="project" or self.get(db,"mode")!="stopped" or db.execute(
                "SELECT 1 FROM tasks WHERE status IN ('running','awaiting_integration') LIMIT 1"
            ).fetchone():
                raise ValueError("Settle all active work and stop the project queue before applying readiness.")
            previous=self.get(db,"module_readiness_revision")
            if previous==revision:
                return {"changed":False,"revision":revision}
            if previous or self.get(db,"integration_head")!=plan["baseline"]:
                raise ValueError("The readiness plan requires reconciliation against the current reviewed queue.")
            graph=self.graph(db)
            for package in plan["packages"]:
                key=safe_id(package["id"])
                if key in graph or package["initial_status"] not in {"queued","awaiting_scope"}:
                    raise ValueError("A readiness package must be new and have a supported initial status.")
                graph[key]=package["dependencies"]
                self.insert_task(db,package)
                db.execute("UPDATE tasks SET status=? WHERE id=?",(package["initial_status"],key))
                external=package.get("external_evidence_required",False)
                details={"evidence":package["evidence"],"limitation":package["limitation"],
                         "external_evidence_required":external}
                self.insert_feature(db,{"id":"capability."+key,"package_id":key,"kind":"capability","title":key,
                                        "status":"Blocked" if external else "Specified","details":details})
                if external:
                    self.insert_feature(db,{"id":"unknown."+key,"package_id":key,"kind":"unknown",
                                            "title":package["limitation"],"status":"Unknown","details":details})
            waves(graph)
            for package in plan["packages"]:
                db.executemany("INSERT INTO dependencies VALUES (?,?)",
                               [(package["id"],dep) for dep in package["dependencies"]])
            for consumer, packages in plan["requires_verified"].items():
                if consumer not in graph or consumer in packages:
                    raise ValueError("Invalid feature prerequisite consumer.")
                for package in packages:
                    if package not in graph:
                        raise ValueError("Unknown feature prerequisite owner.")
                    db.execute("INSERT OR IGNORE INTO dependencies VALUES (?,?)",(consumer,package))
                    db.execute("INSERT INTO feature_prerequisites VALUES (?,?)",(consumer,"capability."+package))
            waves(self.graph(db))
            for package, classification in plan["reclassifications"].items():
                if classification["status"] not in {"Tested","Blocked","Unknown"}:
                    raise ValueError("Reclassification cannot promote coverage.")
                updated=db.execute("""UPDATE coverage SET status=?,details=json_set(details,'$.module_readiness',json(?))
                                      WHERE package_id=? AND kind='capability'""",
                                   (classification["status"],encode(classification),package))
                if updated.rowcount!=1:
                    raise ValueError("Expected one package capability for reclassification.")
            self.put(db,"module_readiness_revision",revision)
            self.event(db,"module_readiness_applied",details={"revision":revision,"packages":len(plan["packages"])})
        return {"changed":True,"revision":revision,"packages":len(plan["packages"])}

    def apply_rest_scope(self, reviewed, routes, revision):
        with self.connect(True) as db:
            if self.get(db,"queue_kind")!="project":
                raise ValueError("A REST review applies to an initialized project queue.")
            if self.get(db,"rest_scope_revision")==revision:
                return {"revision":revision,"changed":False,"operations":len(reviewed)}
            mode=self.get(db,"mode")
            current_pilot=mode=="pilot" and self.get(db,"pilot_remaining")==0
            if mode not in {"paused","stopped"} and not current_pilot:
                raise ValueError("Pause new assignments before applying REST scope.")
            existing={row["title"]:row for row in db.execute("SELECT id,title,package_id,details FROM coverage WHERE kind='public-api'")}
            if set(existing)!=set(reviewed) or not set(routes)<={row[0] for row in db.execute("SELECT id FROM tasks")}:
                raise ValueError("The live queue does not match the reviewed master-plan operation inventory.")
            for operation, decision in reviewed.items():
                row=existing[operation]
                details=json.loads(row["details"])
                if details.get("contractStatus")=="excluded-proprietary-plugin" and decision["scope"]!="excluded":
                    raise ValueError("A proprietary plugin operation remains excluded.")
                details.update(compatibilityScope=decision["scope"],compatibilityEvidence=decision["evidence"])
                if decision.get("replacement"):
                    details["replacement"]=decision["replacement"]
                else:
                    details.pop("replacement",None)
                for key in ("workload","contractMode","contractChecks"):
                    if key in decision:
                        details[key]=decision[key]
                    else:
                        details.pop(key,None)
                source_package=decision.get("sourcePackageId",row["package_id"])
                owner=decision.get("implementationPackageId",source_package)
                if owner!=source_package:
                    details["sourcePackageId"]=source_package
                else:
                    details.pop("sourcePackageId",None)
                db.execute("UPDATE coverage SET details=?,package_id=? WHERE id=?",(encode(details),owner,row["id"]))
            updated=0
            for key, endpoints in routes.items():
                row=db.execute("SELECT payload,status FROM tasks WHERE id=?",(key,)).fetchone()
                if row["status"] in FINAL:
                    continue
                task=json.loads(row["payload"])
                task["api_endpoints"]=endpoints
                task.setdefault("complexity",{})["endpoints"]=len(endpoints)
                db.execute("UPDATE tasks SET payload=? WHERE id=?",(encode(task),key))
                updated+=1
            self.put(db,"rest_scope_revision",revision)
            self.event(db,"rest_scope_applied",details={"revision":revision,"operations":len(reviewed),"packages":updated})
        return {"revision":revision,"changed":True,"operations":len(reviewed),"packages":updated}

    @staticmethod
    def insert_feature(db, item):
        if item["status"] not in COVERAGE:
            raise ValueError("Invalid coverage status.")
        db.execute("INSERT INTO coverage VALUES (?,?,?,?,?,?)",
                   (safe_id(item["id"]), item.get("package_id"), text(item["kind"], 40), text(item["title"]), item["status"], encode(item.get("details", {}))))

    def reap(self, db, now):
        for row in db.execute("SELECT * FROM tasks WHERE status='running' AND lease_until<?", (now,)).fetchall():
            db.execute("UPDATE attempts SET finished=?,result='interrupted',error_type='lease_expired' WHERE task_id=? AND finished IS NULL",
                       (now, row["id"]))
            self.fail(db, row, "lease_expired", "Worker heartbeat expired.", now)

    def usage(self, db, since=0):
        row = db.execute("""SELECT SUM(input_tokens+output_tokens),SUM(cost),COUNT(*),
                              COALESCE(SUM(CASE WHEN finished IS NOT NULL AND cost IS NULL THEN 1 ELSE 0 END),0),
                              COALESCE(SUM(CASE WHEN finished IS NOT NULL AND
                                (input_tokens IS NULL OR output_tokens IS NULL) THEN 1 ELSE 0 END),0),
                              SUM(cached_input_tokens),
                              SUM(input_tokens-cached_input_tokens+output_tokens),
                              SUM(reasoning_output_tokens), COUNT(input_tokens+output_tokens),
                              COUNT(input_tokens-cached_input_tokens+output_tokens),
                              COUNT(reasoning_output_tokens),COUNT(cost)
                            FROM attempts WHERE started>=?""", (since,)).fetchone()
        return dict(tokens=row[0], cost=row[1], turns=row[2], unknown_cost_turns=row[3], unknown_token_turns=row[4],
                    cached_tokens=row[5],uncached_tokens=row[6],reasoning_output_tokens=row[7],
                    token_observations=row[8],uncached_observations=row[9],
                    reasoning_observations=row[10],cost_observations=row[11])

    def active_limits(self):
        cfg=self.config["limits"]
        if self.config["backend"]=="codex":
            return cfg | dict(run_seconds=None,daily_tokens=None,total_tokens=None,max_turns=None,reserve_tokens=0)
        return cfg

    def weekly_quota(self, db, now):
        from .codex import weekly_limit
        quota=self.get(db,"provider_quota") or {}
        window=weekly_limit(quota.get("windows"))
        checked_at=quota.get("checked_at")
        reset=window.get("resets_at") if window else None
        remaining=max(0,100-window["used_percent"]) if window else None
        return {
            "reserve_percent":self.get(db,"weekly_reserve_percent") or self.config["weekly_quota"]["reserve_percent"],
            "remaining_percent":remaining,"resets_at":reset,"checked_at":checked_at,
            "fresh":bool(window and checked_at is not None
                         and 0<=now-checked_at<=self.config["weekly_quota"]["max_age_seconds"]
                         and (reset is None or now<reset)),
        }

    def budget_block(self, db, now, new_task=True):
        cfg = self.active_limits()
        if new_task and self.config["backend"]=="codex" and self.get(db,"mode")=="pilot":
            pilot_started=self.get(db,"pilot_started")
            limits=self.config.get("pilot_limits",{})
            if pilot_started is not None:
                seconds=limits.get("run_seconds")
                turns=limits.get("max_turns")
                if seconds is not None and now-pilot_started>=seconds:
                    return "pilot runtime limit",None
                if turns is not None and db.execute(
                    "SELECT COUNT(*) FROM attempts WHERE started>=?",(pilot_started,)
                ).fetchone()[0]>=turns:
                    return "pilot turn limit",None
        active = db.execute("SELECT COUNT(*) FROM attempts WHERE finished IS NULL").fetchone()[0]
        reserve = active + 1
        total = self.usage(db)
        day_start = int(now // 86400) * 86400
        day_reset = day_start + 86400
        day = self.usage(db, day_start)
        started = self.get(db, "started")
        if started and cfg["run_seconds"] is not None and now-started >= cfg["run_seconds"]:
            return "runtime limit", None
        if cfg["max_turns"] is not None and total["turns"]>=cfg["max_turns"]:
            return "turn limit", None
        token_key = "tokens"
        token_reserve = reserve*cfg["reserve_tokens"] if new_task else 0

        def reached(amount, ceiling, reserved=0):
            amount=amount if amount is not None else 0
            return ceiling is not None and (amount>=ceiling or amount+reserved>ceiling)

        if reached(total[token_key],cfg["total_tokens"],token_reserve):
            return "token limit", None
        if cfg["total_cost"] is not None and total["unknown_cost_turns"] and self.config["backend"]!="simulation":
            return "missing cost telemetry", None
        projected = reserve*cfg["reserve_cost"] if new_task else 0
        if reached(total["cost"],cfg["total_cost"],projected):
            return "cost limit", None
        windows=[]
        if self.config["backend"]=="codex":
            weekly=self.weekly_quota(db,now)
            if not weekly["fresh"]:
                return "weekly quota unavailable",None
            if weekly["remaining_percent"]<=weekly["reserve_percent"]:
                return "weekly reserve",weekly["resets_at"]
        cooldown = self.get(db,"cooldown_until")
        if now<cooldown:
            windows.append((cooldown,"provider cooldown"))
        reported=self.get(db,"provider_quota") or {}
        for window in (reported.get("windows") or {}).values():
            reset=window.get("resets_at")
            if window.get("used_percent",0)>=100 and reset and now<reset:
                windows.append((reset,"provider cooldown"))
        if reached(day[token_key],cfg["daily_tokens"],token_reserve):
            windows.append((day_reset,"daily token limit"))
        if reached(day["cost"],cfg["daily_cost"],projected):
            windows.append((day_reset,"daily cost limit"))
        if windows:
            reset, reason=max(windows,key=lambda window: window[0])
            return reason,reset
        return None,None

    @staticmethod
    def open_decision(db, task_id):
        return db.execute("""SELECT 1 FROM decisions d JOIN decision_tasks t ON d.id=t.decision_id
            WHERE t.task_id=? AND d.status!='answered' LIMIT 1""",(task_id,)).fetchone() is not None

    @staticmethod
    def ready_tasks(db, available_before=None):
        return db.execute("""SELECT t.* FROM tasks t WHERE t.status='queued' AND t.available<=?
          AND NOT EXISTS(SELECT 1 FROM dependencies d JOIN tasks p ON p.id=d.prerequisite
                         WHERE d.task_id=t.id AND p.status!='done')
          AND NOT EXISTS(SELECT 1 FROM feature_prerequisites f JOIN coverage c ON c.id=f.feature_id
                         WHERE f.task_id=t.id AND c.status!='Verified')
          AND (json_extract(t.payload,'$.kind') IS 'research' OR NOT EXISTS(
            SELECT 1 FROM decision_tasks td JOIN decisions d ON d.id=td.decision_id
            WHERE td.task_id=t.id AND d.status!='answered'))
          ORDER BY t.priority,t.attempts,t.id""",(time.time() if available_before is None else available_before,)).fetchall()

    def pilot_targets(self, db):
        targets = self.get(db, "pilot_targets")
        legacy = self.get(db, "pilot_task")
        return targets if targets is not None else ([legacy] if legacy else [])

    def claim(self, worker, mode):
        now = time.time()
        with self.connect(True) as db:
            self.reap(db, now)
            if self.get(db, "mode") != mode or mode not in {"running", "pilot"} or self.get(db, "recovery_required"):
                return None
            if not self.backend_matches_queue(db):
                return None
            if mode=="running" and not self.rollout_allowed(db):
                return None
            row = db.execute("SELECT mode FROM workers WHERE id=?", (worker,)).fetchone()
            if row and row[0] != "running":
                return None
            if self.budget_block(db, now)[0]:
                return None
            ready = self.ready_tasks(db)
            targets=self.pilot_targets(db) if mode=="pilot" else []
            if targets:
                ready=[row for row in ready if row["id"] in targets]
            if mode=="pilot" and self.get(db,"pilot_remaining") <= 0:
                assigned={row[0] for row in db.execute("SELECT task_id FROM pilot_tasks")}
                ready=[row for row in ready if row["id"] in assigned]
            if not ready:
                return None
            # Urgent consumers and path length break ties within an explicit priority.
            graph = self.graph(db)
            priorities = {row["id"]: row["priority"] for row in db.execute(
                "SELECT id,priority FROM tasks WHERE status NOT IN ('done','cancelled')")}
            downstream = {key: [] for key in graph}
            for child, parents in graph.items():
                for parent in parents:
                    downstream[parent].append(child)
            heights = {}
            effective = {}
            for wave in reversed(waves(graph)):
                for key in wave:
                    children = [n for n in downstream[key] if n in priorities]
                    heights[key] = 1 + max((heights[n] for n in children), default=0)
                    effective[key] = min([priorities.get(key,4), *(effective[n] for n in children)])
            task = dict(min(ready, key=lambda x: (x["priority"], effective[x["id"]], -heights[x["id"]], x["attempts"], x["id"])))
            claim = uuid.uuid4().hex
            db.execute("""UPDATE tasks SET status='running', worker=?, lease_until=?, attempt_id=?, attempts=attempts+1 WHERE id=?""",
                       (worker, now+self.config["lease_seconds"], claim, task["id"]))
            if mode == "pilot":
                assigned=db.execute("INSERT OR IGNORE INTO pilot_tasks VALUES (?)",(task["id"],))
                if assigned.rowcount:
                    self.put(db, "pilot_remaining", self.get(db, "pilot_remaining")-1)
            self.event(db, "claimed", task["id"], {"worker": worker, "claim": claim})
            task.update(attempt_id=claim, worker=worker, attempts=task["attempts"]+1, payload=json.loads(task["payload"]))
            task["pilot_run"] = self.get(db, "pilot_run") if mode == "pilot" else None
            task["dependencies"] = graph[task["id"]]
            return task

    @staticmethod
    def owned(db, claim):
        row = db.execute("SELECT * FROM tasks WHERE id=? AND status='running' AND attempt_id=?",
                         (claim["id"], claim["attempt_id"])).fetchone()
        if row is None or row["lease_until"] < time.time():
            raise LeaseLost("Attempt no longer owns its task.")
        return row

    def tick(self, claim):
        with self.connect(True) as db:
            row = self.owned(db, claim)
            worker = db.execute("SELECT mode FROM workers WHERE id=?", (row["worker"],)).fetchone()
            if worker and worker[0] == "stopped":
                raise LeaseLost("Worker stopped.")
            if self.get(db, "mode") == "interrupted" or self.budget_block(db,time.time(),new_task=False)[0] == "runtime limit":
                raise LeaseLost("Run interrupted or runtime expired.")
            db.execute("UPDATE tasks SET lease_until=? WHERE id=?", (time.time()+self.config["lease_seconds"], row["id"]))

    def phase(self, claim, role, route):
        with self.connect(True) as db:
            self.owned(db, claim)
            reason,_ = self.budget_block(db,time.time())
            if reason:
                raise BudgetUnavailable(reason)
            key = uuid.uuid4().hex
            db.execute("INSERT INTO attempts(id,task_id,worker,role,model,effort,started) VALUES (?,?,?,?,?,?,?)",
                       (key,claim["id"],claim["worker"],role,route.get("model"),route.get("effort"),time.time()))
            return key

    def record_provider_limits(self, windows):
        now=time.time()
        with self.connect(True) as db:
            self.put(db,"provider_quota",{"checked_at":now,"windows":windows})
            saturated=[window["resets_at"] if window["resets_at"] and window["resets_at"]>now
                       else now+self.config["rate_cooldown"] for window in (windows or {}).values()
                       if window["used_percent"]>=100]
            if saturated:
                self.event(db,"provider_quota_exhausted",details={"retry_after":max(saturated)})

    def record_model_catalog(self, models):
        with self.connect(True) as db:
            self.put(db,"model_catalog",{"checked_at":time.time(),"models":models})

    def record_test_run(self, task_id, stage, sha, started, status, files, summary):
        with self.connect(True) as db:
            db.execute("INSERT INTO test_runs(task_id,stage,sha,started,finished,status,files,summary) VALUES (?,?,?,?,?,?,?,?)",
                       (task_id,stage,sha,started,time.time(),status,encode(sorted(files)),text(summary)))
            self.event(db,"gate_"+status,task_id,{"stage":stage,"test_files":len(files)})

    def defer(self, claim, reason):
        with self.connect(True) as db:
            row=self.owned(db,claim)
            now=time.time()
            self.defer_owned(db,row,reason,now+1)

    def defer_owned(self, db, row, reason, available):
        db.execute("""UPDATE tasks SET status='queued',worker=NULL,lease_until=NULL,attempt_id=NULL,
            available=?,attempts=attempts-1 WHERE id=?""", (available,row["id"]))
        self.event(db,"turn_deferred",row["id"],{"reason":reason,"retry_after":available})

    def phase_result(self, phase, result, *, candidate=None):
        usage = result.get("usage") or {}
        review_rejected = result.get("decision") == "changes_requested"
        with self.connect(True) as db:
            saved = db.execute("""UPDATE attempts SET session_id=?,finished=?,result=?,error_type=?,input_tokens=?,
                output_tokens=?,cached_input_tokens=?,cost=?,cost_kind=?,summary=?,reasoning_output_tokens=?
                WHERE id=? AND finished IS NULL""",
                (text(result.get("session_id"), 120), time.time(),
                 "needs_changes" if review_rejected else text(result.get("outcome"), 50),
                 "review_changes_requested" if review_rejected else text(result.get("error_type"), 80),
                 usage.get("input_tokens"), usage.get("output_tokens"), usage.get("cached_input_tokens"),
                 usage.get("cost"), usage.get("cost_kind"), text(result.get("summary")),
                 usage.get("reasoning_output_tokens"), phase))
            resource=result.get("resources")
            if resource and saved.rowcount:
                db.execute("INSERT OR REPLACE INTO attempt_resources VALUES (?,?,?,?)",(phase,resource.get("cpu_seconds"),
                    resource.get("peak_rss_kib"),text(resource.get("scope"),100)))
            if candidate and saved.rowcount:
                decision=result.get("decision") if result.get("outcome")=="completed" else None
                db.execute("INSERT INTO candidate_reviews VALUES (?,?,?)",(phase,candidate,decision))

    def fail(self, db, row, kind, summary, now=None):
        now = now or time.time()
        if kind in {"rate_limit","quota","rate-limit"}:
            retry=max(self.get(db,"cooldown_until"),now+max(1,self.config["rate_cooldown"]))
            self.put(db,"cooldown_until",retry)
            self.defer_owned(db,row,"provider cooldown",retry)
            return
        fp = digest([kind, summary])
        failures = row["failures"]+1 if row["fingerprint"] == fp else 1
        exhausted = row["attempts"] >= self.config["max_attempts"] or failures >= self.config["circuit_limit"]
        permanent = kind in {"policy","model_unavailable","bad_contract","configuration",
                             "authentication","model_access","sandbox"}
        status = "blocked" if permanent else "failed" if exhausted else "queued"
        if kind not in {"interrupted","lease_expired","review_retry","authentication","model_access",
                        "sandbox","model_unavailable","configuration"}:
            self.put(db,"review_checkpoint."+row["id"],None)
        db.execute("""UPDATE tasks SET status=?,available=?,summary=?,fingerprint=?,failures=?,worker=NULL,
          attempt_id=NULL,lease_until=NULL WHERE id=?""",
          (status,now+min(300,self.config["retry_delay"] * 2**min(row["attempts"]-1,8)),text(summary),fp,failures,row["id"]))
        self.event(db, "attempt_failed", row["id"], {"kind":kind,"status":status,"fingerprint":fp})

    def failure(self, claim, kind, summary):
        with self.connect(True) as db:
            row = self.owned(db,claim)
            self.fail(db,row,kind,text(summary))

    def success(self, claim, sha, summary, tested=True, verified=()):
        with self.connect(True) as db:
            self.owned(db,claim)
            self.complete(db, claim, sha, summary, tested, verified)

    def complete(self, db, claim, sha, summary, tested=True, verified=()):
        db.execute("""UPDATE tasks SET status='done',summary=?,sha=?,worker=NULL,lease_until=NULL,attempt_id=NULL WHERE id=?""",
                   (text(summary),sha,claim["id"]))
        original = json.loads(db.execute("SELECT payload FROM tasks WHERE id=?",(claim["id"],)).fetchone()[0]).get("replaces")
        if tested and original:
            db.execute("UPDATE coverage SET status='Tested' WHERE package_id=? AND kind='capability' AND status='Specified'",(original,))
        if tested:
            db.execute("""UPDATE coverage SET status='Tested' WHERE package_id=? AND kind='capability'
              AND status IN ('Specified','Implemented','Discovered','Analyzed')""",(claim["id"],))
        for feature in verified:
            if tested:
                db.execute("""UPDATE coverage SET status='Verified' WHERE package_id=? AND id=?
                              AND status NOT IN ('Blocked','Explicitly Out of Scope')""",(claim["id"],feature))
        self.event(db, "completed", claim["id"], {"sha":sha, "verified_features":list(verified)})


    def block(self, claim, info):
        question = text(info.get("question"))
        if not question.strip():
            raise ValueError("A blocker requires a concrete question.")
        details = {"problem":text(info.get("problem")), "options": [text(s,500) for s in info.get("options",[])][:12],
                   "recommendation":text(info.get("recommendation")), "rationale":text(info.get("rationale")),
                   "evidence":[text(s,500) for s in info.get("evidence",[])][:15],
                   "effects":[text(s,500) for s in info.get("effects",[])][:15]}
        fp = digest([" ".join(question.casefold().split()), sorted(details["evidence"])])
        key = "D-"+fp[:16]
        with self.connect(True) as db:
            self.owned(db,claim)
            existing = db.execute("SELECT status,answer FROM decisions WHERE id=?",(key,)).fetchone()
            if existing and existing["status"] == "answered":
                link = db.execute("INSERT OR IGNORE INTO decision_tasks VALUES (?,?)",(key,claim["id"]))
                if link.rowcount:
                    revision = db.execute("""SELECT MAX(id) FROM history WHERE decision_id=?
                        AND operation IN ('answer','correct')""",(key,)).fetchone()[0]
                    body = f"# Decision {key} for {claim['id']}\n\nQuestion: {question}\n\nAnswer: {existing['answer']}\n"
                    db.execute("INSERT INTO specification_revisions VALUES (?,?,?,?)",(key,revision,claim["id"],body))
                    db.execute("""UPDATE tasks SET status='queued',worker=NULL,lease_until=NULL,attempt_id=NULL,
                        available=0,attempts=attempts-1 WHERE id=?""",(claim["id"],))
                    self.event(db,"decision_reused",key,{"task_id":claim["id"]})
                else:
                    self.fail(db,self.owned(db,claim),"answered_question","Use existing approved decision "+key)
                return key,False
            if not existing:
                db.execute("INSERT INTO decisions VALUES (?,?,?,?,?,?,?,?,?,?)",
                           (key,fp,claim["domain"],claim["module"],question,"open",encode(details),None,claim["priority"],time.time()))
            db.execute("INSERT OR IGNORE INTO decision_tasks VALUES (?,?)",(key,claim["id"]))
            db.execute("""UPDATE tasks SET status='blocked',summary=?,worker=NULL,lease_until=NULL,attempt_id=NULL WHERE id=?""",
                       (question,claim["id"]))
            db.execute("UPDATE coverage SET status='Blocked' WHERE package_id=? AND kind='capability' AND status!='Verified'",(claim["id"],))
            self.event(db,"decision_required",key)
        return key,not existing

    def decision(self, key, operation, value):
        key = safe_id(key)
        value = text(value, 4000)
        if operation not in {"answer","research","reject","question","correct"}:
            raise ValueError("Invalid decision operation.")
        if not value.strip():
            raise ValueError("A decision requires a reason or answer.")
        with self.connect(True) as db:
            item = db.execute("SELECT * FROM decisions WHERE id=?", (key,)).fetchone()
            if not item:
                raise ValueError("Unknown decision.")
            if operation == "correct" and item["status"] != "answered":
                raise ValueError("Only answered decisions can be corrected.")
            if operation == "answer" and item["status"] == "answered":
                raise ValueError("Use correction to change an existing answer.")
            changes = list(db.execute("SELECT task_id FROM decision_tasks WHERE decision_id=?",(key,)))
            status = {"answer":"answered","correct":"answered","question":"clarification","reject":"rejected","research":"research"}[operation]
            db.execute("UPDATE decisions SET status=?,answer=? WHERE id=?", (status,value if status=="answered" else item["answer"],key))
            db.execute("INSERT INTO history(decision_id,at,operation,value) VALUES (?,?,?,?)",(key,time.time(),operation,value))
            rev = db.execute("SELECT last_insert_rowid()").fetchone()[0]
            if status == "answered":
                graph = self.graph(db)
                impacted = {t[0] for t in changes}
                while True:
                    broader = {t for t, deps in graph.items() if set(deps)&impacted} | impacted
                    if broader == impacted:
                        break
                    impacted = broader
                completed = {}
                for task_id in sorted(impacted):
                    task = db.execute("SELECT * FROM tasks WHERE id=?",(task_id,)).fetchone()
                    if json.loads(task["payload"]).get("kind")=="research":
                        if task["status"]!="done":
                            self.complete(db,task,None,"Decision already answered.",tested=False)
                            db.execute("UPDATE attempts SET finished=?,result='invalidated' WHERE task_id=? AND finished IS NULL",
                                       (time.time(),task_id))
                        continue
                    if task["status"] == "cancelled":
                        continue
                    if task["status"] == "done":
                        repair = self.repair_task(db, task, f"decision-{rev}", f"Apply {key} and verify affected behavior.")
                        completed[task_id] = repair
                        db.execute("INSERT OR IGNORE INTO decision_tasks VALUES (?,?)",(key,repair))
                    else:
                        other = self.open_decision(db,task_id)
                        status_after_decision = task["status"] if task["status"] in {"paused","awaiting_scope"} else (
                            "blocked" if other else "queued")
                        self.put(db,"approve."+task_id,None)
                        db.execute("""UPDATE tasks SET status=?,generation=generation+1,attempt_id=NULL,
                          worker=NULL,lease_until=NULL,available=0,attempts=0,failures=0,fingerprint=NULL,sha=NULL WHERE id=?""",
                           (status_after_decision,task_id))
                        db.execute("""UPDATE coverage SET status=? WHERE package_id=? AND kind='capability'
                                      AND status IN ('Blocked','Implemented','Specified')""",
                                   ("Blocked" if other else "Specified",task_id))
                        db.execute("UPDATE attempts SET finished=?,result='invalidated' WHERE task_id=? AND finished IS NULL",
                                   (time.time(),task_id))
                for child in impacted:
                    for parent in graph[child]:
                        if parent in completed:
                            db.execute("INSERT OR IGNORE INTO dependencies VALUES (?,?)",(completed.get(child,child),completed[parent]))
                for task_id in sorted(impacted | set(completed.values())):
                    body=(f"# Decision {key} for {task_id}\n\n"
                          f"## Approved requirement\n\nQuestion: {item['question']}\n\nAnswer: {value}\n\n"
                          "Acceptance: update the matching OpenSpec scenarios and run the affected regression tests.\n")
                    db.execute("INSERT INTO specification_revisions VALUES (?,?,?,?)",(key,rev,task_id,body))
                    db.execute("INSERT OR IGNORE INTO decision_tasks VALUES (?,?)",(key,task_id))
                waves(self.graph(db))
            elif item["status"] == "answered":
                raise ValueError("Correct an approved decision to change its effective requirement.")
            elif operation == "research":
                for task_id, in changes:
                    task=db.execute("SELECT * FROM tasks WHERE id=?",(task_id,)).fetchone()
                    if json.loads(task["payload"]).get("kind")=="research":
                        continue
                    research=self.repair_task(db,task,f"research-{rev}",
                        f"Gather additional read-only evidence for {key}. Operator request: {value}",kind="research")
                    db.execute("INSERT OR IGNORE INTO decision_tasks VALUES (?,?)",(key,research))
            self.event(db,"decision_"+operation,key)
            return {"id":key,"status":status,"affected_tasks":len(changes)}

    def research_question(self, task_id):
        with self.connect() as db:
            row = db.execute("""SELECT d.id,d.question,d.details FROM decisions d JOIN decision_tasks t
                ON t.decision_id=d.id WHERE t.task_id=? AND d.status!='answered' ORDER BY d.id LIMIT 1""",(task_id,)).fetchone()
            return {**dict(row), "details": json.loads(row["details"])} if row else None

    def record_research(self, claim, base, summary):
        summary = text(summary, 1800)
        if not summary.strip():
            raise ValueError("Decision research requires an evidence summary.")
        with self.connect(True) as db:
            self.owned(db,claim)
            row = db.execute("""SELECT d.id FROM decisions d JOIN decision_tasks t ON t.decision_id=d.id
              WHERE t.task_id=? AND d.status!='answered' ORDER BY d.id LIMIT 1""",(claim["id"],)).fetchone()
            if not row:
                raise LeaseLost("Decision no longer needs research.")
            db.execute("INSERT INTO history(decision_id,at,operation,value) VALUES (?,?,?,?)",
                       (row["id"],time.time(),"research_evidence",summary))
            self.complete(db,claim,base,summary,tested=False)

    def repair_task(self, db, original, label, objective, kind="repair"):
        new_id="repair."+digest([original["id"],label])[:20]
        payload=json.loads(original["payload"])
        payload.pop("split_children",None)
        payload.pop("proposal",None)
        acceptance=("Return a source-linked evidence summary for the open decision." if kind=="research"
                    else "Reproduce the affected behavior and add a regression check.")
        payload.update(id=new_id,module=original["module"], domain=original["domain"],priority=min(1,original["priority"]),
                       kind=kind,requirements=[objective],acceptance=[acceptance],
                       replaces=original["id"],dependencies=[])
        if not db.execute("SELECT 1 FROM tasks WHERE id=?",(new_id,)).fetchone():
            self.insert_task(db,payload)
            if kind=="repair":
                db.execute("""INSERT OR IGNORE INTO decision_tasks
                              SELECT decision_id,? FROM decision_tasks WHERE task_id=?""",(new_id,original["id"]))
                db.execute("""INSERT OR IGNORE INTO specification_revisions
                              SELECT decision_id,revision,?,body FROM specification_revisions WHERE task_id=?""",(new_id,original["id"]))
                for dep, in db.execute("SELECT prerequisite FROM dependencies WHERE task_id=?",(original["id"],)).fetchall():
                    db.execute("INSERT OR IGNORE INTO dependencies VALUES (?,?)",(new_id,dep))
                db.execute("""UPDATE coverage SET status='Specified' WHERE package_id=? AND status IN ('Verified','Tested','Implemented')""",
                           (original["id"],))
            self.event(db,"repair_planned",new_id,{"original":original["id"],"kind":kind})
        return new_id

    def plan(self, claim, proposal):
        """Apply additive discovery or split/replan one unintegrated, owned package."""
        if not isinstance(proposal, dict) or set(proposal)-{"tasks","features","split","dependencies"}:
            raise ValueError("Invalid planning envelope.")
        incoming, features = proposal.get("tasks", []), proposal.get("features", [])
        amendments = proposal.get("dependencies", {})
        split = proposal.get("split", [])
        if len(incoming)>12 or len(features)>30 or len(amendments)>12:
            raise ValueError("Split large planning changes into bounded proposals.")
        with self.connect(True) as db:
            row = self.owned(db,claim)
            scope = claim["payload"].get("kind") == "coverage"
            if not scope and (not split or set(amendments)-{claim["id"]}):
                raise ValueError("Ordinary tasks may only split themselves.")
            graph = self.graph(db)
            existing_owners = {tuple(r) for r in db.execute(
                "SELECT DISTINCT module,domain FROM tasks WHERE status!='awaiting_scope'")}
            fresh = {}
            fingerprints = {digest([t["module"],json.loads(t["payload"]).get("requirements")]) for t in db.execute("SELECT module,payload FROM tasks")}
            for item in incoming:
                key = safe_id(item["id"])
                module, domain = safe_id(item["module"]),safe_id(item.get("domain",item["module"]))
                if any("plugin" in x.casefold() for x in (key,module,domain)) or item.get("scope_change") or item.get("architecture_change"):
                    raise ValueError("Scope and architecture changes require an operator decision.")
                acceptance = [text(x) for x in item.get("acceptance",[])][:12]
                requirements = [text(x) for x in item.get("requirements",[])][:12]
                evidence = [text(x,500) for x in item.get("evidence",[])][:12]
                priority = int(item.get("priority",3))
                if not requirements or not acceptance or not evidence or not 0<=priority<=4:
                    raise ValueError("New tasks need evidence, requirements, acceptance criteria and priority 0–4.")
                task = dict(id=key,module=module,domain=domain,priority=priority,requirements=requirements,
                            acceptance=acceptance,evidence=evidence,kind="implementation")
                if not scope and (module!=row["module"] or domain!=row["domain"]):
                    raise ValueError("A split must preserve package ownership.")
                fp = digest([module,requirements])
                if key in graph or key in fresh or fp in fingerprints:
                    raise ValueError("Duplicate work in planning proposal.")
                fingerprints.add(fp)
                fresh[key]=task
                graph[key]=sorted({safe_id(dep) for dep in item.get("dependencies",[])})
            for key,deps in amendments.items():
                target=db.execute("SELECT status FROM tasks WHERE id=?",(key,)).fetchone()
                if not target or (target[0] not in {"queued","blocked","paused"} and key!=claim["id"]):
                    raise ValueError("Cannot adjust already executed or running tasks.")
                graph[key]=sorted(set(graph[key])|{safe_id(dep) for dep in deps})
            if split:
                if set(split)!=set(fresh) or not fresh:
                    raise ValueError("Split must enumerate all new bounded child tasks.")
                inherited=set(graph[claim["id"]])
                for child in split:
                    graph[child]=sorted(inherited|set(graph[child]))
                graph[claim["id"]]=sorted(inherited|set(split))
            waves(graph)
            for key,task in fresh.items():
                task["dependencies"]=graph[key]
                self.insert_task(db,task)
                if scope and (task["module"],task["domain"]) not in existing_owners:
                    db.execute("UPDATE tasks SET status='awaiting_scope' WHERE id=?",(key,))
                    self.event(db,"scope_review_required",key)
                if split:
                    db.execute("""INSERT OR IGNORE INTO decision_tasks
                                  SELECT decision_id,? FROM decision_tasks WHERE task_id=?""",(key,claim["id"]))
                    db.execute("""INSERT OR IGNORE INTO specification_revisions
                                  SELECT decision_id,revision,?,body FROM specification_revisions WHERE task_id=?""",
                               (key,claim["id"]))
            for key in set(fresh)|set(amendments)|({claim["id"]} if split else set()):
                db.execute("DELETE FROM dependencies WHERE task_id=?",(key,))
                db.executemany("INSERT INTO dependencies VALUES (?,?)",[(key,p) for p in graph[key]])
            allowed_status={"Unknown","Discovered","Analyzed","Specified"}
            for feature in features:
                if feature.get("status","Discovered") not in allowed_status or feature.get("package_id") not in graph:
                    raise ValueError("Discovery cannot claim implementation, verification or exclusion.")
                details={k:text(feature.get(k),1500) for k in ("evidence","reason")}
                if not details["evidence"]:
                    raise ValueError("A discovery requires source evidence.")
                self.insert_feature(db,dict(id=safe_id(feature["id"]),package_id=feature["package_id"],
                    kind="capability",title=text(feature["title"]),status=feature.get("status","Discovered"),details=details))
            if split:
                next_task=json.loads(row["payload"])
                next_task.pop("proposal",None)
                next_task["split_children"]=sorted(split)
                next_task["requirements"].append("Verify the completed child task contracts together. Do not reproduce already integrated child changes.")
                db.execute("""UPDATE tasks SET status='queued',worker=NULL,lease_until=NULL,attempt_id=NULL,available=0,payload=? WHERE id=?""",
                           (encode(next_task),claim["id"]))
            self.event(db,"plan_updated",claim["id"],{"tasks":list(fresh),"features":len(features),"split":split})
            return bool(split)

    def record_observations(self, items):
        """Operator ingestion for sanitized UI, API and process observations."""
        if not isinstance(items,list) or len(items)>300:
            raise ValueError("An observation batch must contain at most 300 records.")
        from .runner import SECRET
        with self.connect(True) as db:
            for item in items:
                kind=item["kind"]
                if kind not in {"menu","settings-page","internal-api","business-process","capability"}:
                    raise ValueError("Invalid observation kind.")
                status=item.get("status","Discovered")
                if status not in {"Discovered","Analyzed","Specified","Unknown"}:
                    raise ValueError("An observation cannot claim compatibility.")
                evidence=text(item.get("evidence"),1200)
                title=text(item.get("title"),400)
                if not evidence or not title or SECRET.search(encode(item)):
                    raise ValueError("Observation needs safe evidence and a title.")
                parent=item.get("package_id")
                if parent is not None:
                    safe_id(parent)
                self.insert_feature(db,dict(id=kind+"."+digest([kind,title])[:24],package_id=parent,kind=kind,
                    title=title,status=status,details={"evidence":evidence,"source":"sanitized operator observation"}))
            self.event(db,"observations_recorded",details={"count":len(items)})
        return {"observations":len(items)}

    def decisions_specs(self):
        with self.connect() as db:
            return [dict(row) for row in db.execute("""SELECT s.decision_id,s.revision,s.task_id,s.body
                     FROM specification_revisions s JOIN decisions d ON d.id=s.decision_id
                     WHERE d.status='answered' AND NOT EXISTS (SELECT 1 FROM specification_revisions later
                        WHERE later.decision_id=s.decision_id AND later.task_id=s.task_id AND later.revision>s.revision)
                     ORDER BY s.decision_id,s.task_id""")]

    def review_checkpoint(self, claim):
        with self.connect() as db:
            row=self.owned(db,claim)
            saved=self.get(db,"review_checkpoint."+row["id"])
            return saved["candidate"] if saved and saved["generation"]==row["generation"] else None

    def checkpoint_for_review(self, claim, candidate):
        with self.connect(True) as db:
            row=self.owned(db,claim)
            self.put(db,"review_checkpoint."+row["id"],{"generation":row["generation"],"candidate":candidate})

    def set_pending_integration(self, claim, sha, summary, meta):
        with self.connect(True) as db:
            self.owned(db,claim)
            if "review" in meta:
                self.check_candidate_evidence(db,claim["id"],sha,meta)
            self.put(db,"candidate."+claim["id"],{**meta,"pilot_run":claim.get("pilot_run")})
            self.put(db,"approve."+claim["id"],None)
            self.put(db,"github_pr."+claim["id"],None)
            self.put(db,"review_checkpoint."+claim["id"],None)
            db.execute("UPDATE coverage SET status='Implemented' WHERE package_id=? AND kind='capability' AND status IN ('Specified','Analyzed','Discovered')",(claim["id"],))
            db.execute("""UPDATE tasks SET status='awaiting_integration',sha=?,summary=?,worker=NULL,
              lease_until=NULL,attempt_id=NULL WHERE id=?""",(sha,text(summary),claim["id"]))
            self.event(db,"candidate_ready",claim["id"],{"sha":sha,"review":meta.get("review")})

    @staticmethod
    def check_candidate_evidence(db, task_id, sha, meta):
        approval=db.execute("""SELECT 1 FROM candidate_reviews r JOIN attempts a ON a.id=r.phase_id
             WHERE r.phase_id=? AND r.sha=? AND r.decision='approve' AND a.task_id=?
             AND a.role='review' AND a.result='completed' AND NULLIF(a.session_id,'') IS NOT NULL
             AND NOT EXISTS(SELECT 1 FROM attempts used WHERE used.session_id=a.session_id AND used.id!=a.id)""",
             ((meta or {}).get("review"),sha,task_id)).fetchone()
        if not approval:
            raise ValueError("No independent approval is recorded for this candidate commit.")
        if not State.gate_passed(db,task_id,"candidate",sha):
            raise ValueError("No passing candidate gate is recorded for this commit.")

    @staticmethod
    def gate_passed(db, task_id, stage, sha):
        row=db.execute("""SELECT status FROM test_runs WHERE task_id=? AND stage=? AND sha=?
                         ORDER BY id DESC LIMIT 1""",(task_id,stage,sha)).fetchone()
        return row is not None and row["status"]=="passed"

    def require_candidate_evidence(self, task_id, sha, meta):
        with self.connect() as db:
            self.check_candidate_evidence(db,task_id,sha,meta)

    def requested_integration(self):
        with self.connect() as db:
            rows=db.execute("SELECT * FROM tasks WHERE status='awaiting_integration' ORDER BY priority,id").fetchall()
            candidates=[]
            for row in rows:
                if self.integration_allowed(db,row):
                    meta=self.get(db,"candidate."+row["id"])
                    if self.config["backend"]=="codex":
                        pr=self.get(db,"github_pr."+row["id"]) or {}
                        meta={**meta,"pull_request":pr.get("number")}
                    candidates.append((dict(row),meta))
            return candidates

    def register_github_pr(self, task, number):
        if type(number) is not int or number < 1:
            raise ValueError("Invalid GitHub pull request number.")
        with self.connect(True) as db:
            row=db.execute("SELECT * FROM tasks WHERE id=?",(task["id"],)).fetchone()
            if (not row or row["status"]!="awaiting_integration" or row["sha"]!=task["sha"]
                or not self.integration_allowed(db,row)):
                raise ValueError("Candidate is no longer authorized for integration.")
            key="github_pr."+task["id"]
            binding={"candidate":task["sha"],"number":number}
            if self.get(db,key) not in (None,binding):
                raise ValueError("Candidate is already registered to another PR.")
            self.put(db,key,binding)

    def dispatch_github_merge(self, task, number, phase, dispatch):
        from .github_gate import GitHubPending
        with self.connect(True) as db:
            row=db.execute("SELECT * FROM tasks WHERE id=?",(task["id"],)).fetchone()
            if (not self.config["auto_integrate"] or not row or row["status"]!="awaiting_integration"
                or row["sha"]!=task["sha"] or not self.integration_allowed(db,row)
                or self.get(db,"github_pr."+task["id"])!={"candidate":task["sha"],"number":number}):
                raise GitHubPending("The queue no longer authorizes this automatic merge.")
            self.check_candidate_evidence(db,task["id"],task["sha"],{"review":phase})
            return dispatch()

    def integration_allowed(self, db, task):
        mode = self.get(db, "mode")
        if mode not in {"running", "pilot"} or self.get(db,"recovery_required"):
            return False
        if mode=="running" and not self.rollout_allowed(db):
            return False
        if self.open_decision(db,task["id"]):
            return False
        if db.execute("""SELECT 1 FROM dependencies d JOIN tasks p ON p.id=d.prerequisite
                         WHERE d.task_id=? AND p.status!='done'
                         UNION ALL SELECT 1 FROM feature_prerequisites f JOIN coverage c ON c.id=f.feature_id
                         WHERE f.task_id=? AND c.status!='Verified' LIMIT 1""",(task["id"],task["id"])).fetchone():
            return False
        if mode == "pilot":
            meta = self.get(db, "candidate." + task["id"]) or {}
            pilot_run = self.get(db, "pilot_run")
            targets = self.pilot_targets(db)
            if (targets and task["id"] not in targets) or (not targets and (
                not pilot_run or meta.get("pilot_run") != pilot_run
            )):
                return False
        if self.config["backend"]=="codex":
            pr=self.get(db,"github_pr."+task["id"]) or {}
            return bool(self.config.get("github") and (self.config["auto_integrate"]
                        or (pr.get("candidate")==task["sha"] and pr.get("number"))))
        return self.config["auto_integrate"] or self.get(db,"approve."+task["id"]) == task["sha"]

    def check_remote_evidence(self, db, task, sha, meta):
        if self.config["backend"]!="codex":
            return
        from .github_gate import BASE, CHECKS
        github=self.config.get("github") or {}
        pr=self.get(db,"github_pr."+task["id"]) or {}
        evidence=meta.get("github") or {}
        if (not github or evidence.get("repository")!=github["repository"] or evidence.get("branch")!=BASE
            or evidence.get("candidate")!=task["sha"] or evidence.get("merge")!=sha
            or evidence.get("base")!=meta.get("base") or evidence.get("phase")!=meta.get("review")
            or evidence.get("pull_request")!=pr.get("number") or pr.get("candidate")!=task["sha"]
            or (evidence.get("protection") or {}).get("kind") != "ruleset" or not evidence.get("reviews")
            or set(evidence.get("checks",{}))!=CHECKS or not all(evidence["checks"].values())):
            raise ValueError("Promotion requires the registered protected GitHub PR and exact successful merge checks.")

    def promote(self, task, expected, sha, updater, meta):
        # Fence against revisions and leave a write-ahead intent spanning Git and SQLite.
        with self.connect(True) as db:
            current=db.execute("SELECT status,sha FROM tasks WHERE id=?",(task["id"],)).fetchone()
            if not current or tuple(current)!=("awaiting_integration",task["sha"]):
                raise LeaseLost("Candidate changed before integration.")
            if not self.integration_allowed(db,task):
                return
            self.check_candidate_evidence(db,task["id"],task["sha"],meta)
            self.check_remote_evidence(db,task,sha,meta)
            if not self.gate_passed(db,task["id"],"integration",sha):
                raise ValueError("No passing integration gate is recorded for this merge commit.")
            self.put(db,"promotion_intent",{"task":task["id"],"candidate":task["sha"],"base":expected,"sha":sha,"meta":meta})
        with self.connect(True) as db:
            current=db.execute("SELECT status,sha FROM tasks WHERE id=?",(task["id"],)).fetchone()
            if not current or tuple(current)!=("awaiting_integration",task["sha"]) or not self.integration_allowed(db,task):
                self.put(db,"promotion_intent",None)
                return
            self.check_remote_evidence(db,task,sha,meta)
            updater()
            self.put(db,"integration_head",sha)
            self.complete_promotion(db,task,sha,task.get("summary"),meta)
            self.put(db,"promotion_intent",None)

    def complete_promotion(self, db, task, sha, summary, meta):
        proofs=meta.get("verification_proofs",[])
        verified=[proof["feature_id"] for proof in proofs]
        self.complete(db,task,sha,summary,True,verified)
        if meta.get("github"):
            self.event(db,"github_integration_verified",task["id"],meta["github"])
            self.put(db,"github_wait."+task["id"],None)
        if proofs:
            self.event(db,"verification_evidence",task["id"],{
                "candidate":task["sha"],"integration":sha,"review":meta["review"],"proofs":proofs})

    def recover_promotion(self, ref):
        with self.connect(True) as db:
            bootstrap=self.get(db,"github_bootstrap_intent")
            if bootstrap:
                if ref==bootstrap["to"]:
                    self.put(db,"integration_head",ref)
                    self.put(db,"github_baseline",bootstrap["evidence"])
                    self.event(db,"github_baseline_adopted",details=bootstrap["evidence"])
                elif ref!=bootstrap["from"]:
                    self.put(db,"recovery_required",True)
                    return
                self.put(db,"github_bootstrap_intent",None)
            intent=self.get(db,"promotion_intent")
            recorded=self.get(db,"integration_head")
            if not intent:
                if recorded is not None and recorded!=ref:
                    self.put(db,"recovery_required",True)
                    self.event(db,"integration_ref_mismatch",details={"expected":recorded,"actual":ref})
                elif recorded is None:
                    self.put(db,"integration_head",ref)
                elif self.get(db,"recovery_required"):
                    self.put(db,"recovery_required",False)
                    self.event(db,"integration_ref_reconciled",details={"sha":ref})
                return
            if ref == intent["sha"]:
                row=db.execute("SELECT * FROM tasks WHERE id=?",(intent["task"],)).fetchone()
                if row and row["status"]=="awaiting_integration" and row["sha"]==intent["candidate"]:
                    meta=intent["meta"]
                    try:
                        self.check_candidate_evidence(db,row["id"],row["sha"],meta)
                        self.check_remote_evidence(db,row,ref,meta)
                    except ValueError:
                        self.put(db,"recovery_required",True)
                        return
                    if not self.gate_passed(db,row["id"],"integration",ref):
                        self.put(db,"recovery_required",True)
                        return
                    self.complete_promotion(db,row,ref,"Recovered atomic integration.",meta)
                    self.put(db,"integration_head",ref)
                else:
                    self.put(db,"recovery_required",True)
                    return
            elif ref != intent["base"]:
                self.put(db,"recovery_required",True)
                return
            self.put(db,"promotion_intent",None)
            self.put(db,"recovery_required",False)

    def integration_failure(self, task, summary):
        with self.connect(True) as db:
            row=db.execute("SELECT * FROM tasks WHERE id=?",(task["id"],)).fetchone()
            if row["status"]=="awaiting_integration" and row["sha"]==task["sha"]:
                self.fail(db,row,"integration",summary)
                self.put(db,"candidate."+row["id"],None)
                self.put(db,"approve."+row["id"],None)
                db.execute("UPDATE tasks SET sha=NULL WHERE id=?",(row["id"],))
                db.execute("UPDATE coverage SET status='Specified' WHERE package_id=? AND kind='capability' AND status='Implemented'",
                           (row["id"],))
                repair_id=None
                payload=json.loads(row["payload"])
                if payload.get("kind") not in {"repair","research"} and row["attempts"]>=self.config["circuit_limit"] and not self.get(db,"auto_repair."+row["id"]):
                    repair_id=self.repair_task(db,row,"integration-"+str(row["attempts"]),
                        "Reproduce and repair the failed integration against the latest integrated baseline.")
                    self.put(db,"auto_repair."+row["id"],repair_id)
                    correction=json.loads(db.execute("SELECT payload FROM tasks WHERE id=?",(repair_id,)).fetchone()[0])
                    correction["previous_candidate"]=row["sha"]
                    db.execute("UPDATE tasks SET payload=? WHERE id=?",(encode(correction),repair_id))
                    for child, in db.execute("SELECT task_id FROM dependencies WHERE prerequisite=?",(row["id"],)).fetchall():
                        if child!=repair_id:
                            db.execute("INSERT OR IGNORE INTO dependencies VALUES (?,?)",(child,repair_id))
                    db.execute("UPDATE tasks SET status='queued', available=0, attempts=0, failures=0 WHERE id=?",(row["id"],))
                    db.execute("INSERT OR IGNORE INTO dependencies VALUES (?,?)",(row["id"],repair_id))
                    waves(self.graph(db))
                self.event(db,"integration_rejected",task["id"],{"repair":repair_id,"candidate":task["sha"],"reason":text(summary)})

    def approved_decisions(self, task_id):
        with self.connect() as db:
            return [dict(row) for row in db.execute("""SELECT d.id,d.question,d.answer,\n                (SELECT body FROM specification_revisions s WHERE s.decision_id=d.id AND s.task_id=t.task_id ORDER BY revision DESC LIMIT 1) AS specification\n                FROM decisions d JOIN decision_tasks t
                 ON d.id=t.decision_id WHERE t.task_id=? AND d.status='answered' ORDER BY d.id""",(task_id,))]

    def snapshot(self, *, events_before=None):
        with self.connect() as db:
            graph=self.graph(db)
            task_states={row[0]:row[1] for row in db.execute("SELECT id,status FROM tasks")}
            tasks=[]
            for row in db.execute("SELECT * FROM tasks ORDER BY priority,id"):
                task=dict(row)
                task["details"]=json.loads(task.pop("payload"))
                task["dependencies"]=graph[task["id"]]
                task["waiting_on"]=[{"id":dep,"status":task_states[dep]} for dep in task["dependencies"] if task_states[dep]!="done"]
                task["waiting_on_features"]=[dict(f) for f in db.execute("""SELECT c.id,c.title,c.status
                    FROM feature_prerequisites f JOIN coverage c ON c.id=f.feature_id
                    WHERE f.task_id=? AND c.status!='Verified' ORDER BY c.id""",(task["id"],))]
                tasks.append(task)
            entries=db.execute(
                "SELECT * FROM events WHERE (? IS NULL OR id<?) ORDER BY id DESC LIMIT 101",
                (events_before,events_before)).fetchall()
            events=[{**dict(r),"details":json.loads(r["details"])} for r in entries[:100]]
            event_pagination={"before":events_before,"older":events[-1]["id"] if len(entries)>100 else None}
            decisions=[]
            for r in db.execute("SELECT * FROM decisions ORDER BY priority,created"):
                item={**dict(r),"details":json.loads(r["details"])}
                item["history"]=[dict(t) for t in db.execute("SELECT at,operation,value FROM history WHERE decision_id=? ORDER BY id",(r["id"],))]
                affected={t[0] for t in db.execute("SELECT task_id FROM decision_tasks WHERE decision_id=?",(r["id"],))}
                linked=sorted(affected)
                item["prerequisite_gates"]=[dict(gate) for gate in db.execute("""
                    SELECT DISTINCT p.id AS task_id,p.status,p.sha,t.stage,t.status AS gate_status,t.id AS test_run_id
                    FROM decision_tasks d JOIN dependencies dep ON dep.task_id=d.task_id
                    JOIN tasks p ON p.id=dep.prerequisite JOIN test_runs t ON t.id=(
                        SELECT id FROM test_runs WHERE task_id=p.id AND sha=p.sha
                            AND stage IN ('integration','foundation') AND finished<=? ORDER BY id DESC LIMIT 1
                    ) WHERE d.decision_id=? ORDER BY p.id
                """,(r["created"],r["id"]))]
                while True:
                    broader=affected|{key for key, deps in graph.items() if affected.intersection(deps)}
                    if broader==affected:
                        break
                    affected=broader
                item["impact"]={"linked_tasks":linked,"affected_tasks":sorted(affected),
                    "blocked_count":sum(1 for t in tasks if t["id"] in affected and
                        (t["status"]=="blocked" or t["status"]=="queued" and (t["waiting_on"] or t["waiting_on_features"]))),
                    "implemented_tasks":[t["id"] for t in tasks if t["id"] in affected and t["status"]=="done"]}
                decisions.append(item)
            attempts=[dict(r) for r in db.execute("""SELECT a.*,r.cpu_seconds,r.peak_rss_kib,r.scope AS resource_scope,
                cr.sha AS candidate_commit,cr.decision AS review_decision FROM attempts a
                LEFT JOIN attempt_resources r ON r.id=a.id LEFT JOIN candidate_reviews cr ON cr.phase_id=a.id
                ORDER BY started DESC LIMIT 1000""")]
            for attempt in attempts:
                attempt["duration"]=round((attempt["finished"] or time.time())-attempt["started"],2)
            coverage=[dict(r) for r in db.execute("""SELECT id,package_id,kind,title,status,
                json_extract(details,'$.compatibilityScope') AS compatibility_scope,
                COALESCE(json_extract(details,'$.module_readiness.limitation'),json_extract(details,'$.limitation'))
                AS limitation FROM coverage ORDER BY id""")]
            test_runs=[{**dict(row),"files":json.loads(row["files"])} for row in db.execute(
                "SELECT * FROM test_runs ORDER BY id DESC LIMIT 100")]
            settings={k: self.get(db,k) for k in ("mode","concurrency","pilot_remaining","started","recovery_required",
                                                 "overrides","integration_head","budget_status","provider_quota",
                                                 "model_catalog","pilot_task","resume_mode","rest_scope_revision","module_readiness_revision")}
            settings["pilot_targets"] = self.pilot_targets(db)
            summaries={}
            for dimension,expression in (("model","a.model"),("module","t.module")):
                summaries[dimension]=[dict(r) for r in db.execute(f"""SELECT COALESCE({expression},'unknown') AS name,
                    COUNT(*) AS phases,SUM(a.input_tokens) AS input_tokens,
                    SUM(a.output_tokens) AS output_tokens,SUM(a.cost) AS estimated_cost,
                    COUNT(a.input_tokens+a.output_tokens) AS token_observations,COUNT(a.cost) AS cost_observations,
                    SUM(a.finished-a.started) AS seconds
                    FROM attempts a JOIN tasks t ON t.id=a.task_id GROUP BY {expression} ORDER BY phases DESC,name""")]
            settings["usage_by"]=summaries
            settings.update(limits=self.active_limits(),backend=self.config["backend"],
                phase_idle_seconds=self.config["phase_idle_seconds"],
                max_workers=self.config["max_workers"],pilot_cap=self.config["pilot_cap"],
                rollout_enabled=self.backend_matches_queue(db) and self.rollout_allowed(db),
                pilot_enabled=self.backend_matches_queue(db),integration_ref=self.config["integration_ref"],
                routing=self.config["routing"],
                test_counts=dict(db.execute("SELECT status,COUNT(*) FROM test_runs GROUP BY status")),
                daily=self.usage(db,int(time.time()//86400)*86400),total=self.usage(db))
            if self.config["backend"]=="codex":
                settings["weekly_quota"]=self.weekly_quota(db,time.time())
            if settings["mode"] in {"running","pilot"}:
                settings["budget_status"],settings["budget_retry_at"]=self.budget_block(db,time.time())
            else:
                settings["budget_status"]=None
            backups=[{"id":path.stem} for path in sorted((self.path.parent/"backups").glob("backup-*.sqlite3")) if path.is_file()]
            settings["cost_warning"]=bool(settings["total"]["unknown_cost_turns"])
            settings["usage_warnings"]=[
                {"task_id":a["task_id"],"role":a["role"],"tokens":(a["input_tokens"] or 0)+(a["output_tokens"] or 0)}
                for a in attempts if self.config["backend"]!="codex"
                and (a["input_tokens"] or 0)+(a["output_tokens"] or 0)>self.config["limits"]["reserve_tokens"]
            ][:30]
            worker_modes={r[0]:r[1] for r in db.execute("SELECT id,mode FROM workers")}
            workers=[dict(id=worker,mode=worker_modes.get(worker,"running"),configured=slot<=settings["concurrency"],
              active=[t["id"] for t in tasks if t["worker"]==worker and t["status"]=="running"])
              for slot in range(1,self.config["max_workers"]+1)
              if (worker:=f"worker-{slot}") in worker_modes or slot<=settings["concurrency"]
              or any(t["worker"]==worker for t in tasks)]
            return dict(settings=settings,tasks=tasks,decisions=decisions,attempts=attempts,coverage=coverage,
                        test_runs=test_runs,events=events,event_pagination=event_pagination,workers=workers,backups=backups,
                        counts=dict(Counter(t["status"] for t in tasks)), coverage_counts=dict(Counter(c["status"] for c in coverage)))

    def backup(self):
        folder=self.path.parent/"backups"
        folder.mkdir(mode=0o700,exist_ok=True)
        backup_id="backup-"+uuid.uuid4().hex[:16]
        dest=folder/(backup_id+".sqlite3")
        with tempfile.TemporaryDirectory(prefix=".backup-",dir=folder) as directory:
            pending=Path(directory)/dest.name
            pending.touch(mode=0o600)
            with closing(sqlite3.connect(self.path)) as src, closing(sqlite3.connect(pending)) as target:
                src.backup(target)
            pending.replace(dest)
        return {"backup_id":backup_id}

    def restore(self, backup_id):
        import fcntl
        source=self.path.parent/"backups"/(safe_id(backup_id)+".sqlite3")
        if not source.is_file():
            raise ValueError("Unknown backup.")
        with self.path.with_suffix(".lock").open("a") as lock:
            try:
                fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
            except BlockingIOError as exc:
                raise ValueError("Stop the coordinator before restoring.") from exc
            with sqlite3.connect(source) as src:
                if src.execute("PRAGMA integrity_check").fetchone()[0]!="ok":
                    raise ValueError("Invalid backup.")
                if src.execute("SELECT count(*) FROM settings WHERE key='baseline_revision'").fetchone()[0]!=1:
                    raise ValueError("Backup is not initialized.")
                with sqlite3.connect(self.path) as dest:
                    src.backup(dest)
                    dest.executescript(SCHEMA)
            with self.connect(True) as db:
                self.migrate_attempt_usage(db)
                waves(self.graph(db))
                db.execute("UPDATE tasks SET lease_until=0 WHERE status='running'")
                self.reap(db,time.time())
                self.put(db,"mode","stopped")
                self.put(db,"coordinator_pid",None)
                self.event(db,"restored",backup_id)
        return {"restored":backup_id}

    def control(self, action, payload):
        if action=="backup":
            return self.backup()
        if action=="restore":
            return self.restore(payload["backup_id"])
        if action=="dry_run":
            with self.connect() as db:
                return {"ready":[row["id"] for row in self.ready_tasks(db)]}
        if action=="decision":
            return self.decision(payload["decision_id"],payload["operation"],payload.get("value"))
        with self.connect(True) as db:
            target=payload.get("task_id")
            details={}
            if action in {"start","resume","pilot","pause","stop"}:
                mode={"start":"running","resume":"running","pilot":"pilot","pause":"paused","stop":"draining"}[action]
                current = self.get(db,"mode")
                if action in {"pause","stop"} and current in {"running","pilot"}:
                    self.put(db,"resume_mode",current)
                if action == "resume" and current in {"paused", "pilot"}:
                    mode = current if current == "pilot" else self.get(db,"resume_mode") or "running"
                if mode in {"running","pilot"} and not self.backend_matches_queue(db):
                    raise ValueError("The configured backend must match the initialized queue kind.")
                if mode=="running" and not self.rollout_allowed(db):
                    raise ValueError("Live ERP rollout requires a verified GitHub baseline and explicit operator approval.")
                if mode in {"running","pilot"} and self.get(db,"recovery_required"):
                    raise ValueError("Recovery is required before startup.")
                if (self.get(db,"started") is None or current=="stopped") and mode in {"running","pilot"}:
                    self.put(db,"started",time.time())
                if action=="pilot":
                    task_id=payload.get("task_id")
                    targets=payload.get("task_ids",[task_id] if task_id else [])
                    if not isinstance(targets,list) or ("task_ids" in payload and (task_id or not targets)):
                        raise ValueError("Select one task_id or a nonempty list of task_ids.")
                    targets=[safe_id(key) for key in targets]
                    if len(targets)!=len(set(targets)):
                        raise ValueError("Pilot task IDs must be unique.")
                    count=int(payload.get("count",len(targets) or 1))
                    if not 1<=count<=self.config["pilot_cap"]:
                        raise ValueError("Pilot size outside the configured limit.")
                    if "task_ids" in payload and count!=len(targets):
                        raise ValueError("Pilot count must match the selected task IDs.")
                    if any(db.execute("SELECT 1 FROM tasks WHERE id=?",(key,)).fetchone() is None for key in targets):
                        raise ValueError("Unknown pilot task.")
                    if db.execute("SELECT 1 FROM tasks WHERE status='running' LIMIT 1").fetchone():
                        raise ValueError("Drain active work before selecting a new pilot scope.")
                    db.execute("DELETE FROM pilot_tasks")
                    self.put(db,"pilot_remaining",count)
                    self.put(db,"pilot_task",task_id)
                    self.put(db,"pilot_targets",targets)
                    self.put(db,"pilot_started",time.time())
                    self.put(db,"pilot_run",uuid.uuid4().hex)
                if action == "stop" and not db.execute("SELECT 1 FROM tasks WHERE status='running' LIMIT 1").fetchone():
                    mode = "stopped"
                if action == "stop":
                    self.put(db,"stop_revision",uuid.uuid4().hex)
                self.put(db,"mode",mode)
                details={"mode":mode}
                if action=="pilot":
                    details.update(task_ids=targets,count=count)
            elif action=="set_weekly_reserve":
                value=payload.get("percent")
                if self.config["backend"]!="codex" or type(value) is not int or not 1<=value<=99:
                    raise ValueError("The Codex weekly reserve must be between 1 and 99 percent.")
                self.put(db,"weekly_reserve_percent",value)
                details={"percent":value}
            elif action=="set_concurrency":
                value=int(payload["concurrency"])
                if not 1<=value<=self.config["max_workers"]:
                    raise ValueError("Worker count outside the configured limit.")
                self.put(db,"concurrency",value)
            elif action in {"retry","pause_task","priority","integrate","approve_scope"}:
                row=db.execute("SELECT * FROM tasks WHERE id=?",(safe_id(target),)).fetchone()
                if not row:
                    raise ValueError("Unknown task.")
                if action=="approve_scope":
                    if row["status"]!="awaiting_scope":
                        raise ValueError("No outstanding scope confirmation.")
                    if json.loads(row["payload"]).get("external_evidence_required"):
                        raise ValueError("Reconcile authorized external evidence before releasing this package.")
                    db.execute("UPDATE tasks SET status='queued' WHERE id=?",(target,))
                elif action=="priority":
                    priority=int(payload["priority"])
                    if priority not in range(5):raise ValueError("Priority must be between 0 and 4.")
                    db.execute("UPDATE tasks SET priority=? WHERE id=?",(priority,target))
                elif action=="pause_task":
                    if row["status"] not in {"queued","paused"}:raise ValueError("Only queued or paused tasks may be toggled.")
                    next_status="paused" if row["status"]=="queued" else "queued"
                    if next_status=="queued" and json.loads(row["payload"]).get("kind")!="research" and self.open_decision(db,target):
                        next_status="blocked"
                    db.execute("UPDATE tasks SET status=? WHERE id=?",(next_status,target))
                elif action=="integrate":
                    if row["status"]!="awaiting_integration":raise ValueError("No current candidate.")
                    if self.config["backend"]=="codex":
                        number=payload.get("pull_request")
                        if type(number) is not int or not 1<=number<=2_147_483_647:
                            raise ValueError("Provide the GitHub pull request number for this candidate.")
                        self.put(db,"github_pr."+target,{"candidate":row["sha"],"number":number})
                        details={"candidate":row["sha"],"pull_request":number}
                    else:
                        self.put(db,"approve."+target,row["sha"])
                else:
                    if row["status"] not in {"blocked","failed","paused"}:raise ValueError("Task is not retryable.")
                    if json.loads(row["payload"]).get("kind")!="research" and db.execute(
                        """SELECT 1 FROM decisions d JOIN decision_tasks t ON d.id=t.decision_id
                        WHERE t.task_id=? AND status!='answered' LIMIT 1""",(target,)
                    ).fetchone():
                        raise ValueError("Resolve the open decision before retrying.")
                    db.execute("UPDATE tasks SET status='queued',attempts=0,failures=0,fingerprint=NULL,available=0 WHERE id=?",(target,))
            elif action=="regression":
                row=db.execute("SELECT * FROM tasks WHERE id=?",(safe_id(target),)).fetchone()
                reason=text(payload.get("reason"),800).strip()
                if not row or row["status"]!="done" or not reason:
                    raise ValueError("A regression needs an integrated task and reproduction details.")
                graph=self.graph(db)
                affected={target}
                new_id=self.repair_task(db,row,"regression-"+digest(reason)[:12],reason)
                if db.execute("SELECT id FROM tasks WHERE id=? AND status='done'",(new_id,)).fetchone():
                    raise ValueError("This reproduction already has an integrated fix. Record the new evidence.")
                fixes={target:new_id}
                for wave in waves(graph):
                    for child in wave:
                        if child == new_id:
                            continue
                        upstream=affected.intersection(graph[child])
                        if not upstream:
                            continue
                        item=db.execute("SELECT * FROM tasks WHERE id=?",(child,)).fetchone()
                        if item["status"] in {"running","awaiting_integration"}:
                            raise ValueError("Settle affected active work before planning this regression.")
                        affected.add(child)
                        follow=child
                        if item["status"]=="done":
                            follow=self.repair_task(db,item,"reverify-"+new_id,"Reverify this dependent after "+new_id+".")
                        fixes[child]=follow
                        db.executemany("INSERT OR IGNORE INTO dependencies VALUES (?,?)",
                                       [(follow,fixes[parent]) for parent in sorted(upstream)])
                waves(self.graph(db))
            elif action=="worker":
                worker=safe_id(payload["worker_id"])
                state={"pause":"paused","stop":"stopped","resume":"running","start":"running"}.get(payload["operation"])
                if not state or not self.valid_worker(worker):
                    raise ValueError("Invalid worker control.")
                db.execute("INSERT INTO workers VALUES (?,?) ON CONFLICT(id) DO UPDATE SET mode=excluded.mode",(worker,state))
                target=worker
                details={"operation":payload["operation"],"mode":state}
            elif action=="model":
                target=self.set_model(db,payload)
            else:
                raise ValueError("Unknown control action.")
            self.event(db,"control_"+action,target,details)
            return {"action":action,"mode":self.get(db,"mode")}

    def valid_worker(self, key):
        match=re.fullmatch(r"worker-([1-9][0-9]*)",key)
        return bool(match and int(match[1])<=self.config["max_workers"])

    def set_model(self, db, payload):
        scope,key=payload["scope"],safe_id(payload["key"])
        profiles=self.config["routing"].get("profiles",{})
        if scope=="profiles":
            valid=key in profiles
        elif scope=="profile_fallbacks":
            profile,_,rank=key.partition(".")
            valid=profile in profiles and rank in {"1","2"}
        elif scope=="roles":
            valid=key in MODEL_ROLES
        elif scope=="workers":
            valid=self.valid_worker(key)
        elif scope in {"domains","modules","tasks"}:
            column={"domains":"domain","modules":"module","tasks":"id"}[scope]
            valid=db.execute(f"SELECT 1 FROM tasks WHERE {column}=? LIMIT 1",(key,)).fetchone()
        else:
            valid=False
        if not valid:
            raise ValueError("Unknown model rule scope or target.")
        overrides=self.get(db,"overrides")
        entries=overrides.setdefault(scope,{})
        if payload.get("model"):
            model,effort=safe_id(payload["model"]),safe_id(payload["effort"])
            catalog=(self.get(db,"model_catalog") or {}).get("models",[])
            if not any(model in (item["id"],item["model"]) and effort in item["efforts"] for item in catalog):
                raise ValueError("Unsupported model or reasoning effort.")
            if self.config["limits"]["total_cost"] is not None and model not in self.config["routing"].get("prices",{}):
                raise ValueError("Model cost information is required by the configured budget.")
            entries[key]={"model":model,"effort":effort}
        else:
            entries.pop(key,None)
            if not entries:
                overrides.pop(scope,None)
        self.put(db,"overrides",overrides)
        return key
