"""Check the development runtime without starting any ERP tasks or model turns."""

import base64
from contextlib import closing
import json
import os
from pathlib import Path
import sqlite3
import ssl
import subprocess
from urllib.error import HTTPError
from urllib.request import ProxyHandler, Request, HTTPSHandler, build_opener

from ..__main__ import configuration
from ..codex import account_type, discover, provider_limits
from ..state import State


def command(*args):
    return subprocess.check_output(args, timeout=10, text=True, stderr=subprocess.PIPE).strip()


def require(condition):
    if not condition:
        raise RuntimeError("Unexpected health check result")


def queue_health(path, config):
    with closing(sqlite3.connect(path.as_uri()+"?mode=ro", uri=True, timeout=5)) as db:
        require(db.execute("PRAGMA quick_check").fetchall()==[("ok",)])
        require(State.get(db,"queue_kind")=="project" and not State.get(db,"recovery_required"))
        require(State.get(db,"integration_head")==command("git","rev-parse","--verify",config["integration_ref"]))
        concurrency=State.get(db,"concurrency")
        require(1<=concurrency<=config["max_workers"])
        return {"mode":State.get(db,"mode"),"worker_slots":concurrency}


def http(url, opener, authorization=None):
    headers={"Authorization":authorization} if authorization else {}
    with opener.open(Request(url, headers=headers), timeout=5) as response:
        require(response.status==200)
        if url.endswith("/api/v1/health"):
            require(json.load(response)["data"]["status"]=="ok")


def provider(config, path):
    binary=config["codex_binary"]
    require(account_type(binary)=="chatgpt")
    state=State(path,config)
    state.record_model_catalog(discover(binary))
    windows=provider_limits(binary)
    if windows is None:
        raise RuntimeError("Provider quota unavailable")
    state.record_provider_limits(windows)
    return windows


def main():
    config=configuration(os.environ["ERP_ORCHESTRATOR_CONFIG"])
    path=Path.home()/".local/state/erp-orchestrator/queue.sqlite3"
    lan=os.environ["ERP_ORCHESTRATOR_LAN_IP"]
    tls=ssl.create_default_context(cafile="/etc/erp-orchestrator/dashboard.crt")
    opener=build_opener(ProxyHandler({}),HTTPSHandler(context=tls))
    user=f"operator:{os.environ['ERP_ORCHESTRATOR_PASSWORD']}".encode()
    authorization="Basic "+base64.b64encode(user).decode("ascii")
    checks={
        "coordinator":lambda: require(command("systemctl","is-active","erp-orchestrator.service")=="active"),
        "queue":lambda: queue_health(path,config),
        "dashboard_loopback":lambda: http("http://127.0.0.1:8090/",opener,authorization),
        "dashboard_lan":lambda: http(f"https://{lan}:8090/",opener,authorization),
        "foundation_loopback":lambda: http("http://127.0.0.1:8080/api/v1/health",opener),
        "foundation_lan":lambda: http(f"http://{lan}:8080/api/v1/health",opener),
        "codex":lambda: provider(config,path),
    }
    for service in ("database","redis","database-test","redis-test","worker","scheduler"):
        health=service not in {"worker","scheduler"}
        field,expected=(".State.Health.Status","healthy") if health else (".State.Running","true")
        def container_check(service=service, field=field, expected=expected):
            require(command("docker","inspect","--format","{{"+field+"}}","erp-foundation-"+service+"-1")==expected)
        checks[service]=container_check
    results={}
    failed=False
    for name,check in checks.items():
        try:
            results[name]=check() or "ok"
        except (RuntimeError, ValueError, OSError, sqlite3.Error, subprocess.SubprocessError) as error:
            results[name]={"error":type(error).__name__}
            if isinstance(error,HTTPError):
                results[name]["status"]=error.code
            failed=True
    print(json.dumps(results,sort_keys=True))
    return int(failed)


if __name__=="__main__":
    raise SystemExit(main())
