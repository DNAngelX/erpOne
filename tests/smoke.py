"""Public HTTP and separate Redis worker smoke test for the Compose stack."""

import json
import os
import subprocess
import time
from urllib.error import HTTPError
from urllib.request import Request, urlopen

port = int(os.environ.get("ERP_API_PORT", "8080"))
base = f"http://127.0.0.1:{port}/api/v1"


def request(method, path, expected, body=None, headers=None):
    headers = {"Accept": "application/json", **(headers or {})}
    data = None
    if body is not None:
        data = json.dumps(body).encode()
        headers["Content-Type"] = "application/json"
    req = Request(base + path, data=data, headers=headers, method=method)
    try:
        response = urlopen(req, timeout=5)
    except HTTPError as error:
        response = error
    with response:
        if response.status != expected:
            raise RuntimeError(f"{method} {path}: expected {expected}, got {response.status}")
        raw = response.read()
        if not raw:
            return {}
        envelope = json.loads(raw)
        assert response.headers["X-Request-ID"] == envelope["request_id"]
        return envelope


def main():
    request("GET", "/health", 200)
    credentials = json.loads(subprocess.check_output(
        ["docker", "compose", "exec", "-T", "api", "php", "artisan", "foundation:demo"],
        text=True,
    ))
    access = request("POST", "/tokens", 201, credentials)
    headers = {"Authorization": f"Bearer {access['data']['token']}",
               "X-Tenant-ID": credentials["tenant_id"]}

    entry = request("POST", "/entries", 201, {"name": "Foundation smoke fixture"}, headers)
    path = "/entries/" + entry["data"]["id"]
    deadline = time.monotonic() + 80
    while True:
        result = request("GET", path, 200, headers=headers)
        if result["data"]["processed_at"] is not None:
            break
        if time.monotonic() >= deadline:
            raise RuntimeError("The scheduled outbox relay and Redis worker did not update the entry")
        time.sleep(1)

    request("GET", path, 403, headers={**headers, "X-Tenant-ID": "01arz3ndektsv4rrffq69g5fav"})
    request("DELETE", "/tokens/current", 204, headers=headers)
    request("GET", path, 401, headers=headers)
    print("Compose smoke passed: login, tenant access, atomic write, scheduler, Redis worker, token revocation.")


if __name__ == "__main__":
    main()
