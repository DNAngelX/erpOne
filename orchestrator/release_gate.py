"""Fixed release commands in an isolated Docker network. No candidate Compose files."""
from __future__ import annotations

import base64
import os
from pathlib import Path
import re
import signal
import subprocess
import tempfile
import time
import uuid
from xml.etree import ElementTree

DATABASE_IMAGE="mariadb:11.4@sha256:221c31c85c2243416cd7067326bc803694243bcf1d1edd3e655bee3e3124a476"
REDIS_IMAGE="redis:7.4-alpine@sha256:7f7d30b7fdd09467bac58198a1f166dd69789d348d4fe859cccb20e0cf287fbe"
TOOLING_IMAGE="node:24-bookworm-slim@sha256:f3690d9da7fcdea20facb2f14f08cbd0f6e442164d8b4bae44f11e850597b48f"


def passing_tests(report, workspace=None):
    if report.stat().st_size > 8_000_000:
        raise RuntimeError("The isolated test report exceeds its size limit.")
    root = ElementTree.parse(report).getroot()
    files = set()

    def visit(node, path=None):
        path = node.get("file", path)
        if node.tag == "testcase" and path and not any(child.tag in {"failure","error","skipped"} for child in node):
            source=path.split("::",1)[0].removeprefix("/workspace/")
            if source.startswith("tests/") and source.endswith(".php") and ".." not in Path(source).parts:
                files.add(source)
            elif workspace is not None:
                # Pest emits a display title in the file attribute of PHPUnit class tests.
                name=node.get("class","")
                if re.fullmatch(r"Tests\\(?:[A-Za-z_]\w*\\)*[A-Za-z_]\w*Test",name):
                    class_file=Path("tests",*name.split("\\")[1:]).with_suffix(".php")
                    source_file=workspace/class_file
                    if source_file.is_file() and source_file.resolve().is_relative_to(workspace):
                        files.add(class_file.as_posix())
        for child in node:
            visit(child, path)

    visit(root)
    if not files:
        raise RuntimeError("The isolated test report contains no passing repository tests.")
    return files


def run(candidate, seconds, tick, toolchain):
    root, toolchain = Path(candidate).resolve(), Path(toolchain).resolve()
    for name in ("vendor","node_modules"):
        if not (toolchain/name).is_dir():
            raise RuntimeError(f"Trusted toolchain is missing {name}.")
    image=subprocess.check_output(
        ["docker","image","inspect","--format","{{.Id}}","erp-foundation:dev"],
        text=True,timeout=10).strip()
    if not re.fullmatch(r"sha256:[0-9a-f]{64}",image):
        raise RuntimeError("The trusted Foundation image does not resolve to an immutable local ID.")
    suffix="erp-gate-"+uuid.uuid4().hex[:12]
    db,redis,test,lint=[suffix+"-"+s for s in ("db","redis","php","node")]
    api,worker = suffix+"-api",suffix+"-worker"
    names=(test,lint,api,worker,db,redis)
    deadline=time.monotonic()+seconds
    directory=tempfile.TemporaryDirectory(prefix="erp-test-results-")
    report=Path(directory.name)/"pest.xml"
    report.touch(mode=0o600)

    def execute(args, check=True):
        remaining=deadline-time.monotonic()
        if remaining<=0:
            raise TimeoutError("Isolated release gate timed out.")
        with subprocess.Popen(["docker",*args],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,start_new_session=True) as proc:
            try:
                while proc.poll() is None:
                    tick()
                    if time.monotonic()>deadline:
                        raise TimeoutError("Isolated release gate timed out.")
                    time.sleep(.15)
            except BaseException:
                os.killpg(proc.pid,signal.SIGKILL)
                raise
            if check and proc.returncode:
                raise RuntimeError("Isolated release gate failed: "+args[0]+"/"+next((part for part in args if part.startswith(suffix)),"setup"))
            return proc.returncode

    try:
        execute(["network","create","--internal",suffix])
        execute(["run","-d","--pull=never","--name",db,"--network",suffix,"--network-alias","database-test",
                 "--tmpfs","/var/lib/mysql","-e","MARIADB_DATABASE=erp_test","-e","MARIADB_USER=erp_test",
                 "-e","MARIADB_PASSWORD=synthetic-fixture-only","-e","MARIADB_RANDOM_ROOT_PASSWORD=1",DATABASE_IMAGE])
        execute(["run","-d","--pull=never","--name",redis,"--network",suffix,"--network-alias","redis-test",REDIS_IMAGE])
        while execute(["exec",db,"healthcheck.sh","--connect","--innodb_initialized"],False):
            time.sleep(.5)
        while execute(["exec",redis,"redis-cli","ping"],False):
            time.sleep(.5)
        common=["run","--rm","--pull=never","--cap-drop=ALL","--security-opt=no-new-privileges","--pids-limit=384",
                "--memory=1024m","-v",f"{root}:/workspace","-w","/workspace"]
        execute([*common,"--name",test,"--network",suffix,"-v",f"{toolchain/'vendor'}:/workspace/vendor:ro",
                 "-v",f"{report}:/orchestrator-test-report.xml",
                 "-e","APP_ENV=testing","-e","APP_DEBUG=false","-e","DB_CONNECTION=mariadb","-e","DB_HOST=database-test",
                 "-e","DB_DATABASE=erp_test","-e","DB_USERNAME=erp_test","-e","DB_PASSWORD=synthetic-fixture-only",
                 "-e","CACHE_STORE=array","-e","QUEUE_CONNECTION=sync","-e","REDIS_HOST=redis-test",
                 "-e","FOUNDATION_VERIFY_REDIS=1",image,"sh","-ec",
                 "composer validate --strict --no-interaction && vendor/bin/pint --test && vendor/bin/pest --log-junit /orchestrator-test-report.xml"])
        try:
            tested=passing_tests(report,root)
        except ElementTree.ParseError as exc:
            raise RuntimeError("The isolated tests did not produce a valid report.") from exc
        execute([*common,"--name",lint,"--network","none","-v",f"{toolchain/'node_modules'}:/workspace/node_modules:ro",
                 "-e","OPENSPEC_TELEMETRY=0",TOOLING_IMAGE,"sh","-ec",
                 "npm run lint:api && npm run spec -- validate --all --strict --no-interactive"])
        runtime=[*common,"--network",suffix,"-v",f"{toolchain/'vendor'}:/workspace/vendor:ro",
                 "-e","APP_ENV=local","-e","APP_DEBUG=false","-e","DB_CONNECTION=mariadb","-e","DB_HOST=database-test",
                 "-e","DB_DATABASE=erp_test","-e","DB_USERNAME=erp_test","-e","DB_PASSWORD=synthetic-fixture-only",
                 "-e","CACHE_STORE=redis","-e","QUEUE_CONNECTION=redis","-e","REDIS_HOST=redis-test",
                 "-e","APP_KEY=base64:"+base64.b64encode(os.urandom(32)).decode()]
        # A separate worker and HTTP server, both on the same closed synthetic infrastructure.
        execute([*runtime,"--name",api,"-d","-v",f"{Path(__file__).with_name('gate-smoke.php')}:/orchestrator-smoke.php:ro",
                 image,"sh","-ec","php artisan migrate --force && exec php artisan serve --host=0.0.0.0 --port=8080 --no-reload"])
        while execute(["exec",api,"php","-r","exit(@file_get_contents('http://127.0.0.1:8080/api/v1/health') === false ? 1 : 0);"],False):
            time.sleep(.5)
        execute([*runtime,"--name",worker,"-d",image,"php","artisan","queue:work","redis","--sleep=1","--timeout=30"])
        execute(["exec",api,"php","/orchestrator-smoke.php"])
        return tested
    finally:
        subprocess.run(["docker","rm","-f",*names],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,timeout=30)
        subprocess.run(["docker","network","rm",suffix],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,timeout=30)
        directory.cleanup()
