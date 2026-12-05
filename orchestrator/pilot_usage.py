"""Aggregate launched pilot turns from a read-only orchestrator queue snapshot."""
from __future__ import annotations

import argparse
from collections import Counter
from contextlib import closing
from datetime import datetime
import json
from pathlib import Path
import sqlite3


TOKEN_FIELDS=("input_tokens","cached_input_tokens","output_tokens","reasoning_output_tokens")


def total(values):
    observed=[value for value in values if value is not None]
    return {"sum":sum(observed) if observed else None,"observations":len(observed)}


def summarize(rows):
    result={"turns":len(rows),"results":dict(Counter(row["result"] or "unfinished" for row in rows))}
    result["seconds"]=total(row["finished"]-row["started"] if row["finished"] else None for row in rows)
    for field in TOKEN_FIELDS:
        result[field]=total(row.get(field) for row in rows)
    result["estimated_cost"]=total(row.get("cost") if row.get("cost_kind")=="estimated" else None for row in rows)
    result["gross_tokens"]=total(
        row["input_tokens"]+row["output_tokens"]
        if row["input_tokens"] is not None and row["output_tokens"] is not None else None for row in rows)
    result["uncached_input_plus_output"]=total(
        row["input_tokens"]-row["cached_input_tokens"]+row["output_tokens"]
        if all(row[field] is not None for field in TOKEN_FIELDS[:3]) else None for row in rows)
    result["missing_observations"]={key:len(rows)-value["observations"] for key,value in result.items()
                                    if isinstance(value,dict) and "observations" in value}
    return result


def audit(database, start, end):
    with closing(sqlite3.connect(Path(database).resolve().as_uri()+"?mode=ro",uri=True)) as db:
        db.row_factory=sqlite3.Row
        events=list(db.execute("SELECT kind,entity,at,details FROM events WHERE at>=? AND at<? ORDER BY id",(start,end)))
        attempts={row["id"]:dict(row) for row in db.execute(
            """SELECT a.*,r.cpu_seconds FROM attempts a LEFT JOIN attempt_resources r ON r.id=a.id
               WHERE a.started>=? AND a.started<?""",(start,end))}
    pending=set()
    retry_claims=set()
    turns=[]
    retry_turns=[]
    launches=[]
    matched=set()
    duplicate_launches=0
    unmatched_launches=0
    for event in events:
        kind,task=event["kind"],event["entity"]
        if kind=="control_retry":
            pending.add(task)
        if kind=="claimed":
            retry_claims.discard(task)
            if task in pending:
                pending.remove(task)
                retry_claims.add(task)
        if kind=="worker_process_started":
            launch=json.loads(event["details"])
            attempt=attempts.get(launch.get("phase"))
            if attempt is None or attempt["task_id"]!=task:
                unmatched_launches+=1
            elif attempt["id"] in matched:
                duplicate_launches+=1
            else:
                matched.add(attempt["id"])
                turns.append(attempt)
                launches.append((launch,event["at"]-attempt["started"]))
                if task in retry_claims:
                    retry_turns.append(attempt)
    return {
        "all":summarize(turns),
        "roles":{role:summarize([row for row in turns if row["role"]==role])
                 for role in sorted({row["role"] for row in turns})},
        "packages":{task:summarize([row for row in turns if row["task_id"]==task])
                    for task in sorted({row["task_id"] for row in turns})},
        "routes":[{"model":route[0],"effort":route[1],"role":route[2],
                   **summarize([row for row in turns if (row["model"],row["effort"],row["role"])==route])}
                  for route in sorted({(row["model"],row["effort"],row["role"]) for row in turns},
                                      key=lambda route: tuple(value or "" for value in route))],
        "turns_in_first_claim_after_manual_retry":summarize(retry_turns),
        "events":dict(Counter(event["kind"] for event in events)),
        "worker_process_cpu_seconds":total(row["cpu_seconds"] for row in turns),
        "phase_to_launch_seconds":total(seconds for _,seconds in launches),
        "prompt_bytes":total(launch.get("prompt_bytes") for launch,_ in launches),
        "context_bytes":total(launch.get("context_bytes") for launch,_ in launches),
        "phase_rows_without_matched_launch":len(attempts)-len(matched),
        "launch_events_without_matched_phase":unmatched_launches,
        "duplicate_launch_events":duplicate_launches,
    }


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("database",type=Path)
    parser.add_argument("start",type=datetime.fromisoformat)
    parser.add_argument("end",type=datetime.fromisoformat)
    args=parser.parse_args()
    if args.start.tzinfo is None or args.end.tzinfo is None or args.end<=args.start:
        parser.error("Use an increasing interval with explicit UTC offsets.")
    print(json.dumps(audit(args.database,args.start.timestamp(),args.end.timestamp()),indent=2,sort_keys=True))


if __name__=="__main__":
    main()
