"""Prepare an isolated repository and SQLite queue for the Playwright suite."""

import json
import os
from pathlib import Path
import subprocess
import sys
import time

from .__main__ import configuration, sim_data
from .dashboard import create_server
from .runner import Coordinator, Git
from .state import State, digest


def main():
    root=Path(sys.argv[1])
    command=sys.argv[2]
    repo=root/"repo"
    config_path=root/"config.json"
    state_path=root/"queue.sqlite3"
    if command=="init":
        repo.mkdir()
        subprocess.run(["git","init","-q",str(repo)],check=True)
        config_path.write_text(json.dumps({
            "backend":"simulation","workers":3,"max_workers":3,"auto_integrate":True,"retry_delay":0,
            "workflow":{"routine_packages":["fixture.schema"],"standard_packages":[]},
            "routing":{"profiles":{
                name:{"model":model,"effort":effort}
                for name,model,effort in (("routine","gpt-6.1-terra","low"),("standard","gpt-6.2-sol","medium"),
                    ("complex","gpt-6.2-sol","high"),("critical","gpt-6.2-astra","high"))
            }},
        }))
    config=configuration(config_path)
    state=State(state_path,config)
    if command=="init":
        git=Git(repo,root,config)
        git.git("commit","--allow-empty","-qm","Browser fixture baseline")
        git.initialize()
        tasks,features,_=sim_data()
        for key,behavior in (("fixture.failure","always_fail"),("fixture.bad-test","fail_gate"),("fixture.drain",None)):
            task={"id":key,"module":"sample","domain":"sample","priority":2,"dependencies":[],
                  "requirements":["Run the synthetic smoke fixture."],"acceptance":["Record the fixture result."]}
            if behavior:
                task[behavior]=True
            tasks.append(task)
            features.append({"id":"capability."+key,"package_id":key,"kind":"capability","title":key,"status":"Specified"})
        state.initialize(tasks,features,digest(tasks))
        catalog_file=os.environ.get("ERP_DASHBOARD_CATALOG_FILE")
        if catalog_file:
            catalog=json.loads(Path(catalog_file).read_text())
        else:
            catalog=[
                {"id":model,"model":model,"display_name":model,"efforts":efforts,"default_effort":efforts[0]}
                for model,efforts in (("gpt-6.1-terra",["low"]),("gpt-6.2-sol",["medium","high"]),
                                      ("gpt-6.2-astra",["high","xhigh"]))
            ]
        state.record_model_catalog(catalog)
        state.record_provider_limits({"primary":{"used_percent":12,"resets_at":int(time.time())+3600}})
    elif command=="dashboard":
        with create_server(state,port=0) as server:
            print(server.server_port,flush=True)
            server.serve_forever()
    elif command=="status":
        print(json.dumps(state.snapshot()))
    elif command=="claim":
        print(json.dumps(state.claim("worker-1","pilot")))
    elif command=="settle":
        worker_claim=json.loads(sys.argv[3])
        coordinator=Coordinator(state,repo)
        state.success(worker_claim,coordinator.git.current(),"Synthetic lease completed.",tested=False)
    elif command=="route":
        config["backend"]="codex"
        coordinator=Coordinator(state,repo)
        coordinator.quota_checked_at=time.monotonic()
        outcome=sys.argv[4]
        if outcome!="initial":
            error={"timeout":"timeout","incomplete":"worker_report"}[outcome]
            now=time.time()
            with state.connect(True) as db:
                db.execute("""INSERT INTO attempts(id,task_id,worker,role,started,finished,result,error_type)
                    VALUES (?, 'fixture.schema', ?, 'implementation', ?, ?, 'failed', ?)""",
                    (digest([outcome,now]),sys.argv[3],now,now,error))
        routine={"kind":"implementation","risk":"normal","requirements":["List fixture entries"],
                 "acceptance":["The scoped list is returned"],"tests":["Fixture list contract"],
                 "complexity":{"tables":0,"endpoints":1},"api_endpoints":["GET /api/v1/entries"]}
        print(json.dumps(coordinator.route({"payload":routine,"id":"fixture.schema","domain":"sample","module":"sample",
                                           "worker":sys.argv[3]},"implementation")))


if __name__=="__main__":
    main()
