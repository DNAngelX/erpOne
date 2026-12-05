"""Codex app-server discovery and isolated exec workers.

The local picker catalog is not proof of account entitlement. Codex reports usage
after a turn. Worker liveness is tracked through the structured exec event stream.

Protocol: https://developers.openai.com/codex/app-server
Exec and usage: https://developers.openai.com/codex/noninteractive
Tool permissions: https://learn.chatgpt.com/docs/permissions
"""
from __future__ import annotations

import hashlib
import json
import os
import selectors
import shutil
import signal
import subprocess
import tempfile
import time
from contextlib import contextmanager
from pathlib import Path

_MAX_JSON_LINE = 1024 * 1024
_WEEK_MINUTES = 7 * 24 * 60
_PROGRESS_EVENTS = {"item.started", "item.updated", "item.completed"}
_READ_ONLY = frozenset({"review", "reviewer", "plan", "planner", "planning", "scope", "architect", "coverage", "research", "analysis"})
_OUTCOMES = ("completed", "failed", "blocked")
_DECISIONS = ("approve", "changes_requested", "blocked")
_USAGE_FIELDS = ("input_tokens", "cached_input_tokens", "output_tokens", "reasoning_output_tokens")
_SCHEMA = {
    "type": "object",
    "additionalProperties": False,
    "required": ["outcome", "summary", "decision", "decision_details", "planning"],
    "properties": {
        "outcome": {"type": "string", "enum": list(_OUTCOMES)},
        "summary": {"type": "string"},
        "decision": {"anyOf": [{"type": "string", "enum": list(_DECISIONS)}, {"type": "null"}]},
        "decision_details": {
            "anyOf": [
                {
                    "type": "object",
                    "properties": {"reason": {"type": "string"}, "next_step": {"type": "string"}},
                    "required": ["reason", "next_step"],
                    "additionalProperties": False,
                },
                {"type": "null"},
            ],
        },
        "planning": {"type": ["string", "null"]},
    },
}
_REVIEW_SCHEMA = {
    **_SCHEMA,
    "required": [*_SCHEMA["required"], "verification"],
    "properties": {
        **_SCHEMA["properties"],
        "verification": {
            "type": "array",
            "items": {
                "type": "object",
                "additionalProperties": False,
                "required": ["feature_id", "test_path", "contract_evidence"],
                "properties": {key: {"type": "string"} for key in
                               ("feature_id", "test_path", "contract_evidence")},
            },
        },
    },
}


class CodexError(RuntimeError):
    """Codex could not provide a usable model catalog or route."""


class _Deadline(Exception):
    pass


class _OversizedEvent(CodexError):
    pass


def _environment() -> dict[str, str]:
    # The CLI can authenticate; sandboxed shell commands receive a separate allowlist.
    keep = {
        "PATH", "HOME", "USER", "LOGNAME", "LANG", "LC_ALL", "TERM",
        "CODEX_HOME", "SSL_CERT_FILE", "SSL_CERT_DIR",
    }
    return {key: value for key, value in os.environ.items() if key in keep}


def _stop(process: subprocess.Popen) -> None:
    try:
        os.killpg(process.pid, signal.SIGTERM)
    except ProcessLookupError:
        pass
    if process.poll() is None:
        try:
            process.wait(timeout=0.5)
        except subprocess.TimeoutExpired:
            pass
    # A model-started command may outlive its CLI parent.
    try:
        os.killpg(process.pid, signal.SIGKILL)
    except ProcessLookupError:
        pass
    process.wait()


class _JsonLines:
    def __init__(self, stream):
        self._stream = stream
        self._buffer = bytearray()

    def read(self, deadline: float, tick=None):
        with selectors.DefaultSelector() as selector:
            selector.register(self._stream, selectors.EVENT_READ)
            while True:
                if tick is not None:
                    tick()
                remaining = deadline - time.monotonic()
                if remaining <= 0:
                    raise _Deadline
                boundary = self._buffer.find(b"\n")
                if 0 <= boundary <= _MAX_JSON_LINE:
                    line = bytes(self._buffer[:boundary])
                    del self._buffer[:boundary + 1]
                    try:
                        message = json.loads(line)
                    except (ValueError, RecursionError):
                        continue
                    if isinstance(message, dict):
                        return message
                    continue
                if len(self._buffer) > _MAX_JSON_LINE:
                    raise _OversizedEvent("Codex emitted a JSON line above the size limit")
                if not selector.select(min(remaining, 0.5)):
                    continue
                chunk = os.read(self._stream.fileno(), 65536)
                if not chunk:
                    return None
                self._buffer.extend(chunk)


def _models(entries):
    for entry in entries:
        if not isinstance(entry, dict) or entry.get("hidden"):
            continue
        model = entry.get("model") or entry.get("id")
        model_id = entry.get("id") or model
        if not isinstance(model_id, str) or not model_id or not isinstance(model, str):
            continue
        efforts = [
            option["reasoningEffort"]
            for option in (entry.get("supportedReasoningEfforts") or [])
            if isinstance(option, dict) and isinstance(option.get("reasoningEffort"), str)
        ]
        default_effort = entry.get("defaultReasoningEffort")
        yield {
            "id": model_id,
            "model": model,
            "efforts": list(dict.fromkeys(efforts)),
            "default_effort": default_effort if default_effort in efforts else None,
            "default": entry.get("isDefault") is True,
            "display_name": entry.get("displayName") or model_id,
        }


@contextmanager
def _app_server(binary, seconds=20, tick=None):
    with subprocess.Popen(
        [binary, "app-server", "--listen", "stdio://", "-c", 'model_provider="openai"',
         "-c", 'forced_login_method="chatgpt"', "-c", "mcp_servers={}", "-c", "features.plugins=false"],
        stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
        env=_environment(), start_new_session=True,
    ) as process:
        deadline = time.monotonic() + seconds
        reader = _JsonLines(process.stdout)

        def send(message):
            process.stdin.write(json.dumps(message).encode() + b"\n")
            process.stdin.flush()

        def request(request_id, method, params):
            send({"id": request_id, "method": method, "params": params})
            while (reply := reader.read(deadline,tick)) is not None:
                if reply.get("id") == request_id:
                    if not isinstance(reply.get("result"), dict):
                        raise CodexError(f"Codex rejected {method}")
                    return reply["result"]
            raise CodexError("Codex closed the model catalog connection")

        try:
            request(1, "initialize", {"clientInfo": {"name": "erp_orchestrator", "version": "1.0.0"}})
            send({"method": "initialized"})
            yield request
        except (BrokenPipeError, _Deadline) as error:
            raise CodexError("The Codex app-server request was unavailable") from error
        finally:
            _stop(process)


def discover(binary="codex",tick=None) -> list[dict]:
    """Read the OpenAI Codex model picker over the official stdio protocol."""
    with _app_server(binary,tick=tick) as request:
        catalog = {}
        cursors = set()
        params = {"limit": 50, "includeHidden": False}
        for request_id in range(2, 102):
            result = request(request_id, "model/list", params)
            entries = result.get("data")
            if not isinstance(entries, list):
                raise CodexError("Codex returned an invalid model catalog")
            catalog.update({entry["id"]: entry for entry in _models(entries)})
            cursor = result.get("nextCursor")
            if not cursor:
                if not catalog:
                    raise CodexError("No visible Codex models were advertised")
                return list(catalog.values())
            if not isinstance(cursor, str) or cursor in cursors:
                break
            cursors.add(cursor)
            params["cursor"] = cursor
        raise CodexError("Codex model catalog did not finish paging")


def provider_limits(binary="codex",tick=None):
    """Read the default Codex quota windows, when exposed for this login."""
    try:
        with _app_server(binary, seconds=8,tick=tick) as request:
            response=request(2,"account/rateLimits/read",{})
    except (OSError,CodexError):
        return None
    buckets=response.get("rateLimitsByLimitId")
    meter=buckets.get("codex") if isinstance(buckets,dict) else None
    meter=meter or response.get("rateLimits")
    if not isinstance(meter,dict) or meter.get("limitId") not in {None,"codex"}:
        return None
    windows={}
    for label in ("primary","secondary"):
        window=meter.get(label)
        if not isinstance(window,dict) or type(window.get("usedPercent")) is not int or window["usedPercent"]<0:
            continue
        duration = window.get("windowDurationMins")
        reset = window.get("resetsAt")
        windows[label] = {
            "used_percent": window["usedPercent"],
            "window_minutes": duration if type(duration) is int and duration > 0 else None,
            "resets_at": reset if type(reset) is int and reset > 0 else None,
        }
    return windows or None


def weekly_limit(limits):
    """Return a reported seven-day quota window, or None when not observable.

    The server may put the weekly window in either slot. If both slots report
    seven days, use the more consumed window. Never infer a week by slot name.
    """
    if not isinstance(limits, dict):
        return None
    windows = []
    for label in ("primary", "secondary"):
        window = limits.get(label)
        if not isinstance(window, dict):
            continue
        duration = window.get("window_minutes")
        used = window.get("used_percent")
        if type(duration) is int and duration == _WEEK_MINUTES and type(used) is int and used >= 0:
            windows.append(window)
    return max(windows, key=lambda window: window["used_percent"], default=None)


def account_type(binary="codex"):
    with _app_server(binary, seconds=8) as request:
        account=request(2,"account/read",{"refreshToken":False}).get("account")
    return account.get("type") if isinstance(account,dict) else None


def _route(value) -> dict:
    if isinstance(value, str):
        return {"model": value}
    if not isinstance(value, dict):
        return {}
    return {key: value[key] for key in ("model", "effort") if key in value}


def _routes_for(policy, group, item):
    item_id = item.get("id") if isinstance(item, dict) else item
    overrides = policy.get(group, {})
    return _route(overrides.get(item_id)) | (_route(item) if isinstance(item, dict) else {})


def choose(catalog, config, task, worker, role, attempt) -> dict:
    """Resolve default, role, domain, module, task and worker overrides.

    Attempt is one-based. Explicit ordered fallbacks apply on retries. A stale
    model selection falls back only to a configured valid model, then to the
    advertised default when no explicit model was requested.
    """
    if not catalog:
        raise CodexError("A live Codex model catalog is required")
    policy = config.get("routing", config.get("models", config))
    task_context = task if isinstance(task, dict) else {}
    selected = (
        _route(policy) | _route(policy.get("default"))
        | _routes_for(policy, "roles", role)
        | _routes_for(policy, "domains", task_context.get("domain"))
        | _routes_for(policy, "modules", task_context.get("module"))
        | _routes_for(policy, "tasks", task)
        | _routes_for(policy, "workers", worker)
    )
    candidates = [selected] + [_route(option) for option in policy.get("fallbacks", [])]
    by_name = {}
    for entry in catalog:
        by_name[entry["id"]] = entry
        by_name[entry.get("model") or entry["id"]] = entry
    default = next((entry for entry in catalog if entry.get("default")), catalog[0])
    valid=[]
    for candidate in candidates:
        requested_model = candidate.get("model") or selected.get("model")
        model = by_name.get(requested_model) if requested_model else default
        if model is None:
            continue
        inherited_effort = None if candidate.get("model") != selected.get("model") else selected.get("effort")
        effort = candidate.get("effort", inherited_effort)
        if effort is None:
            effort = model.get("default_effort")
        if effort is not None and effort not in model.get("efforts", []):
            continue
        route={"model": model.get("model") or model["id"], "effort": effort}
        if route not in valid:
            valid.append(route)
    if valid:
        return valid[min(max(int(attempt)-1,0),len(valid)-1)]
    raise CodexError("No configured model and effort combination is in the Codex catalog")


def _worker_command(binary, worktree, schema, output, route, role):
    real_binary = shutil.which(os.fspath(binary))
    if real_binary is None:
        raise FileNotFoundError(binary)
    fs = {
        ":root": "deny", ":minimal": "read", ":tmpdir": "deny", ":slash_tmp": "deny",
        "/etc/erp-orchestrator": "deny",
        str(Path(real_binary).resolve()): "read",
    }
    # Linked worktrees point to a separate Git metadata directory. Git access
    # for local diff/review is read-only and optional when using a normal repo.
    git_meta = worktree / ".git"
    if git_meta.is_file():
        pointer = git_meta.read_text(encoding="utf-8").strip()
        if pointer.startswith("gitdir: "):
            git_dir = (worktree / pointer.removeprefix("gitdir: ")).resolve()
            if git_dir.parent.name == "worktrees" and git_dir.parent.parent.name == ".git":
                fs[str(git_dir.parent.parent)] = "read"
    if role in _READ_ONLY:
        # The root deny overrides the broad read inherited from :read-only.
        fs[str(worktree)] = "read"
    base = ":read-only" if role in _READ_ONLY else ":workspace"
    settings = [
        'model_provider="openai"',
        'forced_login_method="chatgpt"',
        'approval_policy="never"',
        'default_permissions="erp-worker"',
        f"permissions.erp-worker.extends={json.dumps(base)}",
        "permissions.erp-worker.filesystem={" + ",".join(
            f"{json.dumps(path)}={json.dumps(access)}" for path, access in fs.items()
        ) + "}",
        "permissions.erp-worker.network.enabled=false",
        "mcp_servers={}",
        "features.plugins=false",
        "features.remote_plugin=false",
        "features.apps=false",
        "features.hooks=false",
        "features.multi_agent=false",
        "features.multi_agent_v2=false",
        "features.memories=false",
        "features.view_image=false",
        "web_search=\"disabled\"",
        'shell_environment_policy.inherit="core"',
        'shell_environment_policy.include_only=["PATH","LANG","LC_ALL","TERM"]',
        "shell_environment_policy.ignore_default_excludes=false",
    ]
    if route["effort"] is not None:
        settings.append(f"model_reasoning_effort={json.dumps(route['effort'])}")
    command = [
        real_binary, "--ask-for-approval", "never", "exec", "--ephemeral",
        "--ignore-user-config", "--ignore-rules", "--json", "--color", "never",
        "--cd", str(worktree), "--model", route["model"],
        "--output-schema", str(schema), "--output-last-message", str(output),
    ]
    for setting in settings:
        command.extend(["-c", setting])
    # Never trust a worktree or load its optional project configuration/MCP.
    command.extend(["-c", "projects={" + json.dumps(str(worktree)) + '={trust_level="untrusted"}}', "-"])
    return command


def _usage(value) -> dict:
    if not isinstance(value, dict):
        return {}
    counters = {
        key: value[key] for key in _USAGE_FIELDS
        if type(value.get(key)) is int and value[key] >= 0
    }
    for subset, whole in (("cached_input_tokens", "input_tokens"), ("reasoning_output_tokens", "output_tokens")):
        if subset in counters and whole in counters and counters[subset] > counters[whole]:
            del counters[subset]
    return counters


def _error_type(message: str) -> str:
    message = message.lower()
    if any(fragment in message for fragment in ("rate limit", "usage limit", "quota", "429")):
        return "rate_limit"
    if any(fragment in message for fragment in ("unauthorized", "not logged in", "authentication", "401")):
        return "authentication"
    if ("model" in message and any(word in message for word in ("not found", "unsupported", "not available", "not supported"))):
        return "model_access"
    if any(fragment in message for fragment in ("sandbox", "bubblewrap", "bwrap")):
        return "sandbox"
    return "codex_exit"


def _validated_output(raw, role, candidate_review=False):
    required = set(_SCHEMA["required"])
    if not isinstance(raw, dict) or not required <= raw.keys() or raw.keys() - required - (
        {"verification"} if candidate_review else set()
    ):
        raise ValueError
    if raw["outcome"] not in _OUTCOMES or not isinstance(raw["summary"], str) or not raw["summary"].strip():
        raise ValueError
    if raw["decision"] is not None and raw["decision"] not in _DECISIONS:
        raise ValueError
    if role in {"review", "reviewer"} and raw["outcome"] == "completed" and raw["decision"] not in _DECISIONS[:2]:
        raise ValueError
    details = raw["decision_details"]
    if details is not None and (
        not isinstance(details, dict)
        or details.keys() != {"reason", "next_step"}
        or not all(isinstance(value, str) for value in details.values())
    ):
        raise ValueError
    planning = raw["planning"]
    if candidate_review and raw["outcome"] == "completed":
        # Optional coverage has its own validator. Keep a valid verdict when that metadata fails.
        return {**raw, "planning": None, "legacy_verification": planning is not None}
    if planning is not None and (not isinstance(planning, str) or not isinstance(json.loads(planning), dict)):
        raise ValueError
    return raw


def run_worker(binary, worktree, prompt, route, role, idle_seconds, tick, *, launched=None,
               candidate_review=False) -> dict:
    """Run an isolated session with an inactivity limit and cancellable leases."""
    result = {
        "outcome": "failed", "summary": "", "decision": None, "decision_details": None,
        "planning": None, "session_id": None, "usage": {}, "error_type": None,
    }

    def failure(error_type, summary):
        return result | {"error_type": error_type, "summary": summary}

    tick()
    next_heartbeat = 0.0
    process = None

    def heartbeat():
        nonlocal next_heartbeat
        now = time.monotonic()
        if now >= next_heartbeat:
            tick()
            if process is not None:
                try:
                    stat = Path(f"/proc/{process.pid}/stat").read_text().rsplit(")", 1)[1].split()
                    cpu = (int(stat[11]) + int(stat[12])) / os.sysconf("SC_CLK_TCK")
                    status = Path(f"/proc/{process.pid}/status").read_text().splitlines()
                    peak = next(int(line.split()[1]) for line in status if line.startswith("VmHWM:"))
                    result["resources"] = {"cpu_seconds": cpu, "peak_rss_kib": peak, "scope":"Codex process only"}
                except (OSError,ValueError,IndexError,StopIteration,AttributeError):
                    pass
            next_heartbeat = now + 0.5

    try:
        worktree = Path(worktree).resolve(strict=True)
    except OSError:
        return failure("launch_error", "The worker worktree is unavailable")
    with tempfile.TemporaryDirectory(prefix="erp-codex-") as directory, tempfile.TemporaryFile() as prompt_file:
        schema = Path(directory) / "schema.json"
        output = Path(directory) / "result.json"
        schema.write_text(json.dumps(_REVIEW_SCHEMA if candidate_review else _SCHEMA), encoding="utf-8")
        prompt_file.write(prompt.encode())
        prompt_file.seek(0)
        try:
            command = _worker_command(binary, worktree, schema, output, route, role)
            process = subprocess.Popen(
                command, cwd=worktree, env=_environment(), stdin=prompt_file,
                stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, start_new_session=True,
            )
        except OSError:
            return failure("launch_error", "Codex could not start")
        final_message = None
        last_error = "codex_exit"
        finished = False
        deadline = time.monotonic() + idle_seconds
        seen_progress = set()
        with process:
            try:
                if launched:
                    launched(process.pid)
                reader = _JsonLines(process.stdout)
                while True:
                    try:
                        event = reader.read(deadline, heartbeat)
                    except _Deadline:
                        return failure("idle_timeout", "Codex produced no new work events within the inactivity window")
                    except _OversizedEvent:
                        return failure("invalid_output", "Codex emitted an oversized event")
                    if event is None:
                        break
                    kind = event.get("type")
                    item = event.get("item")
                    if (kind in _PROGRESS_EVENTS and isinstance(item, dict)
                        and isinstance(item.get("id"), str) and item["id"]
                        and isinstance(item.get("type"), str) and item["type"]!="error"):
                        signature = hashlib.blake2b(
                            json.dumps([kind, item], sort_keys=True).encode(), digest_size=16
                        ).digest()
                        if signature not in seen_progress:
                            seen_progress.add(signature)
                            deadline = time.monotonic() + idle_seconds
                    if kind == "thread.started" and isinstance(event.get("thread_id"), str):
                        result["session_id"] = event["thread_id"]
                    elif kind == "turn.completed":
                        if not finished:
                            deadline = time.monotonic() + idle_seconds
                        finished = True
                        result["usage"] = _usage(event.get("usage"))
                    elif kind in {"error", "turn.failed"}:
                        message = event.get("error", event.get("message", ""))
                        if isinstance(message, dict):
                            message = message.get("message", "")
                        if isinstance(message, str):
                            classified = _error_type(message)
                            if classified != "codex_exit":
                                last_error = classified
                        if kind == "turn.failed":
                            finished = False
                    elif kind == "item.completed" and isinstance(item, dict) and item.get("type") == "agent_message":
                        final_message = item.get("text")
                while process.poll() is None:
                    heartbeat()
                    remaining = deadline - time.monotonic()
                    if remaining <= 0:
                        return failure("idle_timeout", "Codex did not exit within the inactivity window")
                    try:
                        process.wait(timeout=min(remaining, 0.5))
                    except subprocess.TimeoutExpired:
                        pass
                tick()
                if process.returncode or not finished or result["session_id"] is None:
                    return failure(last_error, "Codex did not complete the turn")
                try:
                    if output.exists():
                        if output.stat().st_size > _MAX_JSON_LINE:
                            raise ValueError
                        final_message = output.read_text(encoding="utf-8")
                    payload = _validated_output(json.loads(final_message), role, candidate_review)
                except (TypeError, ValueError, RecursionError, OSError):
                    return failure("invalid_output", "Codex returned an invalid structured result")
                return result | payload | {"error_type": None if payload["outcome"] == "completed" else "worker_report"}
            finally:
                _stop(process)
