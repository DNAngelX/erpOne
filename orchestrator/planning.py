"""Read-only import of the reviewed plan and compact versioned context bundles."""
from __future__ import annotations

from functools import lru_cache
import json
from pathlib import Path
import re

from .state import digest, encode, text, waves

REST_IMPLEMENTATION_SCOPES = {"selected-current", "approved-alias"}
REST_SCOPES = REST_IMPLEMENTATION_SCOPES | {"archived", "legacy-review", "reference", "review-required", "excluded"}

SKILLS = {
    "analysis": ["erp-module-research","erp-database-mapping","erp-api-reverse-engineering"],
    "research": ["erp-module-research","erp-database-mapping","erp-api-reverse-engineering"],
    "implementation": ["erp-module-specification","erp-laravel-implementation"],
    "review": ["erp-independent-code-review","erp-api-parity-testing","erp-integration-testing"],
    "coverage": ["erp-module-research","erp-independent-code-review","erp-api-reverse-engineering"],
    "planning": ["erp-module-specification","erp-module-research"],
}

def read(path):
    return json.loads(Path(path).read_text())


def import_plan(folder, profiles_path=None, *, include_table_unknowns=True):
    folder=Path(folder)
    queue=read(folder/"implementation-queue.json")["packages"]
    original_graph=read(folder/"dependencies.json")
    modules=read(folder/"modules.json")
    api=read(folder/"api-endpoints.json")
    unknown=read(folder/"unknowns.json")["unknowns"]
    by_key={p["id"]:p for p in queue}
    profiles={}
    if profiles_path:
        profiles={r["table"]:r for r in read(profiles_path)["tables"]}
    tasks,features=[],[]
    def feature(kind,title,package,status,details):
        features.append(dict(id=kind+"."+digest([kind,title])[:24],package_id=package,kind=kind,title=title,status=status,details=details))
    for p in queue:
        task=dict(id=p["id"],module=p["moduleId"],domain=p["moduleId"],priority=int(p["priority"][1:]),
                  dependencies=p["dependencies"],requirements=p["implementationRequirements"],acceptance=p["acceptanceCriteria"],
                  tests=p["tests"],evidence=p.get("evidenceFiles",[]),kind="implementation",
                  api_endpoints=p.get("apiEndpoints",[]),
                  skills=["erp-frontend-implementation"] if p["id"]=="client.workflows" else [],
                  constraints=["OpenSpec delta and independent tests are required."],
                  complexity={"tables":len(p.get("databaseTables",[])),
                              "endpoints":len(p.get("inventoryApiEndpoints",p.get("apiEndpoints",[]))),
                              "acceptance":len(p.get("acceptanceCriteria",[]))},
                  risk="critical" if p["id"].startswith(("finance.","identity.","migration.","core.")) else "normal",
                  capabilities=["frontend"] if p["id"]=="client.workflows" else ["backend"])
        if p["id"]=="archive.plugin-provenance":
            task["kind"]="provenance"
            task["requirements"]=["Record aggregate provenance only. No plugin runtime, code or compatibility."]
        tasks.append(task)
        feature("capability",p["id"],p["id"],"Specified",{"evidence":"reviewed implementation queue","acceptance":p["acceptanceCriteria"]})
    graph={p["id"]:p["dependencies"] for p in tasks}
    if {(p,d) for p,deps in graph.items() for d in deps}!={(e["toPackageId"],e["fromPackageId"]) for e in original_graph["executionEdges"]}:
        raise ValueError("The reviewed queue and dependency graph disagree.")
    waves(graph)
    for t in modules["sourceTables"]:
        package=t["packageId"] if t["packageId"] in by_key else None
        name=t.get("sourceTable")
        category=t["scope"]
        stage="Explicitly Out of Scope" if category.startswith("excluded") else "Unknown" if t["status"]=="unknown" else "Analyzed"
        p=profiles.get(name,{})
        positions=[{"position":col["position"],"literalKinds":dict(col.get("literalKinds",{}))}
                   for col in p.get("columns",[]) if isinstance(col,dict)]
        feature("database-table",t["id"],package,stage,{"positionCount":t["positionCount"],"positions":positions,
                "importDecision":t["importDecision"],"evidence":t["evidence"],"scope":category})
    for op in api["upstreamOperations"]:
        feature("public-api",op["id"],op["packageId"],"Explicitly Out of Scope" if op["compatibilityStatus"]=="excluded-proprietary-plugin"
                else "Analyzed",{"contractStatus":op["compatibilityStatus"],"evidence":api["upstream"]["url"],"responses":op["responses"]})
    for page in modules["handbookCoverage"]["pages"]:
        feature("documentation",page["url"],page["packageId"],"Discovered" if page["reviewState"]=="source-linked" else "Unknown",
                {"evidence":page["url"],"reviewState":page["reviewState"]})
        # Theme is a discovery marker, not a claim that a private UI was observed.
        if re.search(r"setting|einricht|konfig|setup",page["url"],re.I):
            feature("settings-page",page["url"],page["packageId"],"Discovered",{"evidence":page["url"],"source":"official handbook"})
    for p in queue:
        for index, scenario in enumerate(p.get("verificationScenarios",[])):
            feature("business-process",f"{p['id']} / {index+1}",p["id"],"Specified",
                    {"scenario":text(scenario.get("then",scenario.get("description","")),1200),"evidence":"reviewed implementation queue"})
    for gap in unknown:
        if gap.get("tableId") is None:
            feature("unknown",gap["id"],gap["packageId"],"Unknown",{"question":gap["question"],"resolution":gap["resolution"]})
    for kind in ("menu","internal-api"):
        feature(kind,"Private observation requires a sanitized record",None,"Unknown",
                {"reason":"No authenticated capture is automatically exposed. Register sanitized observations with evidence during coverage review."})
    if include_table_unknowns:
        for gap in (row for row in unknown if row.get("tableId")):
            feature("unknown",gap["id"],gap["packageId"] if gap["packageId"] in by_key else None,"Unknown",
                    {"question":gap["question"],"resolution":gap["resolution"],"table_gap":True,
                     "blocking_scope":gap["blockingScope"],
                     "positions":[p for p in gap.get("positionsWithoutExplicitProof",[]) if type(p) is int]})
    return tasks,features,digest([tasks,features])


def rest_compatibility_scope(folder):
    folder=Path(folder)
    review=read(folder/"rest-compatibility.json")
    inventory=read(folder/"api-endpoints.json")
    reviewed={operation:dict(decision) for operation,decision in review["operations"].items()}
    upstream={row["id"]:row for row in inventory["upstreamOperations"]}
    if review["schemaVersion"]!=1 or review["upstreamSha256"]!=inventory["upstream"]["sha256"] or set(reviewed)!=set(upstream):
        raise ValueError("The REST review does not cover the pinned upstream operation inventory.")
    packages={row["id"]:row for row in read(folder/"implementation-queue.json")["packages"]}
    routes={key:[] for key in packages}
    for operation, decision in reviewed.items():
        scope=decision["scope"]
        row=upstream[operation]
        evidence=decision.get("evidence")
        replacement=decision.get("replacement")
        if scope not in REST_SCOPES or not isinstance(evidence,list) or not evidence or any(
            not isinstance(source,str) or not source.strip() for source in evidence
        ):
            raise ValueError(f"Invalid REST review for {operation}.")
        if replacement is not None and (replacement not in upstream or replacement==operation):
            raise ValueError(f"Unknown replacement for {operation}.")
        if row["compatibilityStatus"]=="excluded-proprietary-plugin" and scope!="excluded":
            raise ValueError(f"A proprietary plugin operation remains excluded: {operation}.")
        decision["sourcePackageId"]=row["packageId"]
        owner=decision.get("implementationPackageId",row["packageId"])
        if "implementationPackageId" in decision and (scope not in REST_IMPLEMENTATION_SCOPES or owner not in routes):
            raise ValueError(f"Invalid implementation package override for {operation}.")
        if scope in REST_IMPLEMENTATION_SCOPES:
            if owner not in routes:
                raise ValueError(f"No implementation package for {operation}.")
            routes[owner].append(operation)
    for key, package in packages.items():
        inventory_endpoints=package.get("inventoryApiEndpoints",package["apiEndpoints"])
        native=[op for op in inventory_endpoints if op.split(" ",1)[-1].startswith("/api/")]
        routes[key]=sorted(set(native+routes[key]))
        if set(package["apiEndpoints"])!=set(routes[key]):
            raise ValueError(f"The plan lists an unapproved or missing API endpoint for {key}.")
    return reviewed, routes, digest([review["upstreamSha256"],reviewed,routes])


def bundle(state, task, repo, role, base):
    """Four context levels. Allowlist files and never expose private dumps or raw captures."""
    repo=Path(repo)
    _,_,filelisting=git_paths(repo,base)
    tracked=set(filelisting)
    selected_agents=list(SKILLS.get(role,SKILLS["research"]))
    if role=="implementation":
        selected_agents+=task["payload"].get("skills",[])
    instructions={}
    for skill in selected_agents:
        candidate=repo/".agents"/"skills"/skill/"SKILL.md"
        path=str(candidate.relative_to(repo))
        if path in tracked and path.startswith(".agents/skills/"):
            instructions[skill]=path
    with state.connect() as db:
        rest_scope=state.get(db,"rest_scope_revision")
        review_feedback=db.execute("""SELECT details FROM events WHERE entity=? AND kind='review_findings'
                                     ORDER BY id DESC LIMIT 1""",(task["id"],)).fetchone()
        source_rows=db.execute("""SELECT id,kind,title,status,details FROM coverage WHERE package_id IN (?,?)
                                  ORDER BY kind,id""",(task["id"],task["payload"].get("replaces"))).fetchall()
        by_kind={}
        for r in source_rows:
            facts=json.loads(r["details"])
            if (rest_scope and role in {"implementation","analysis","review","planning"}
                and r["kind"]=="public-api" and facts.get("compatibilityScope") not in REST_IMPLEMENTATION_SCOPES):
                continue
            if "positions" in facts:
                facts["positions"]=facts["positions"][:12]
            by_kind.setdefault(r["kind"],[]).append({**dict(r),"details":facts})
        task_rows=[]
        for index in range(75):
            for entries in by_kind.values():
                if index<len(entries) and len(task_rows)<75:
                    task_rows.append(entries[index])
        prerequisite_results=[dict(r) for r in db.execute("""SELECT p.id,p.status,p.sha,p.summary FROM dependencies d
                       JOIN tasks p ON p.id=d.prerequisite WHERE d.task_id=? ORDER BY p.id""",(task["id"],))]
        coverage_slice = None
        if task["payload"].get("kind") == "coverage":
            groups = [dict(r) for r in db.execute(
                "SELECT kind,status,COUNT(*) AS total FROM coverage GROUP BY kind,status ORDER BY kind,status")]
            total = sum(row["total"] for row in groups)
            page_size = 24
            page_count = max(1, (total + page_size - 1) // page_size)
            page = task["payload"].get("coverage_page", 0) % page_count
            evidence = [dict(r) for r in db.execute("""SELECT id,package_id,kind,title,status,details
                FROM coverage ORDER BY kind,id LIMIT ? OFFSET ?""", (page_size, page * page_size))]
            for entry in evidence:
                facts = json.loads(entry.pop("details"))
                entry["evidence"] = text(facts.get("evidence") or facts.get("reason") or facts.get("source") or "", 400)
            coverage_slice = {"groups": groups, "page": page, "pages": page_count, "entries": evidence}
    global_docs={}
    for name in ("AGENTS.md","docs/architecture.md","openspec/specs/erp-foundation/spec.md"):
        if name in tracked:
            global_docs[name]="Read only the sections relevant to the assigned package."
    # Link only registered workspace-relative source files. No broad repository dump.
    candidates=task["payload"].get("source_paths",[])
    discovered=[]
    module_filters={re.sub(r"[^a-z0-9]", "", value.lower()) for value in (task["module"],task["id"])}-{''}
    for name in filelisting:
        parts=Path(name).parts
        if name.startswith(("app/Modules/","openspec/specs/","openspec/changes/")) and any(
            re.sub(r"[^a-z0-9]","",part.lower().removeprefix("add-")) in module_filters for part in parts[:-1]
        ):
            discovered.append(name)
    refs=[]
    for name in dict.fromkeys(candidates+discovered):
        path=(repo/name).resolve()
        if path.is_relative_to(repo) and name in tracked and name.startswith(("app/","tests/","openapi/","openspec/","docs/")):
            refs.append(name)
            if len(refs)==12:
                break
    decisions=state.approved_decisions(task["id"])
    framework="Isolated synthetic JSON fixtures" if state.config["backend"]=="dry_run" else "Laravel modular monolith, API-first"
    payload={"global":{"docs":global_docs,"framework":framework, "restricted":
              "Do not touch production, proprietary plugin runtime, private sources, credentials or orchestrator guardrails."},
             "domain":task["domain"],"module":task["module"],
             "task":{"id":task["id"],"base":base,"role":role,"prerequisites":[item["id"] for item in prerequisite_results],
                     "prerequisite_results":prerequisite_results,
                     "plan":task["payload"],"facts":task_rows,"approved_decisions":decisions,"relevant_source_paths":refs,
                     "worker_guidance":instructions,"evidence_counts":{kind:len(rows) for kind,rows in by_kind.items()},
                     "unresolved_fact_count":sum(row["status"] in {"Unknown","Blocked"} for rows in by_kind.values() for row in rows)}}
    if coverage_slice is not None:
        payload["task"]["coverage_slice"] = coverage_slice
    if review_feedback and role in {"implementation","review"}:
        payload["task"]["review_feedback"] = json.loads(review_feedback["details"])
    if rest_scope:
        payload["task"]["rest_compatibility_policy"]=(
            "Implement upstream /rest routes only when listed in api_endpoints. "
            "Specify native /api routes for the assigned business capability."
        )
    if task["payload"].get("kind") == "research":
        payload["task"]["decision_research"] = state.research_question(task["id"])
    # Bound context by bytes without truncating JSON or losing requirements.
    if role=="analysis":
        # Candidate feedback is implementation input. The evidence revision follows
        # the source facts and the tracked contracts, not review text or commit metadata.
        from subprocess import check_output
        contract_paths=sorted(set(global_docs)|set(refs)|set(discovered)|set(instructions.values())
                              |{"app/Foundation","openapi/v1.json"})
        contracts=check_output(["git","-C",str(repo),"ls-tree",base,"--",*contract_paths],text=True)
        facts_revision=digest(by_kind)
    while len(encode(payload).encode())>44000 and task_rows:
        task_rows.pop()
    if role=="analysis":
        task_inputs={key:value for key,value in payload["task"].items() if key not in {"base","facts"}}
        payload["task"]["evidence_revision"]=digest([task_inputs,facts_revision,contracts,rest_scope])
    revision=digest(payload)
    cache_key=task["id"]+"."+role
    with state.connect(True) as db:
        previous=db.execute("SELECT revision,body FROM context_cache WHERE cache_key=?",(cache_key,)).fetchone()
        if previous and previous["revision"]==revision:
            return json.loads(previous["body"])
        db.execute("""INSERT INTO context_cache VALUES (?,?,?) ON CONFLICT(cache_key)
                   DO UPDATE SET revision=excluded.revision,body=excluded.body""",(cache_key,revision,encode(payload)))
    return payload

@lru_cache(maxsize=32)
def git_paths_at_commit(repo,ref):
    import subprocess
    result=subprocess.run(["git","-C",str(repo),"ls-tree","-rz","--name-only",ref],text=True,capture_output=True,check=True)
    return ref, result.returncode, tuple(result.stdout.split("\0"))

def git_paths(repo,ref):
    if not re.fullmatch(r"[a-f0-9]{40,64}",ref):
        from subprocess import check_output
        ref=check_output(["git","-C",str(repo),"rev-parse","--verify",ref+"^{commit}"],text=True).strip()
    return git_paths_at_commit(repo,ref)
