import os
import sys
import tempfile
import textwrap
import time
import unittest
from pathlib import Path
from unittest.mock import patch

from orchestrator.codex import CodexError, choose, discover, provider_limits, run_worker, weekly_limit


FAKE = textwrap.dedent(r'''
    import json
    import os
    import pathlib
    import sys
    import time

    def emit(**message):
        print(json.dumps(message), flush=True)

    def model(name, effort, default=False):
        return dict(id=name, model=name, hidden=False, isDefault=default,
                    defaultReasoningEffort=effort,
                    supportedReasoningEfforts=[{"reasoningEffort": effort}])

    if sys.argv[1] == "app-server":
        for line in sys.stdin:
            message = json.loads(line)
            method = message["method"]
            if method == "initialize":
                emit(id=message["id"], result={"userAgent": "mock"})
            elif method == "initialized":
                pass
            elif method == "model/list":
                assert message["params"]["includeHidden"] is False
                emit(method="account/updated")
                if message["params"].get("cursor"):
                    emit(id=message["id"], result={"data": [model("deep", "high")], "nextCursor": None})
                else:
                    emit(id=message["id"], result={"data": [model("daily", "low", True)], "nextCursor": "next"})
            elif method == "account/rateLimits/read":
                emit(id=message["id"], result={"rateLimitsByLimitId":{"codex":{"limitId":"codex",
                    "primary":{"usedPercent":100,"windowDurationMins":10080,"resetsAt":2000000000},
                    "secondary":None,
                    "credits":{"privateFixtureValue":123}}}})
        raise SystemExit

    assert sys.argv[1:4] == ["--ask-for-approval", "never", "exec"]
    assert "--ephemeral" in sys.argv and "--ignore-user-config" in sys.argv
    assert "--sandbox" not in sys.argv and "--dangerously-bypass-approvals-and-sandbox" not in sys.argv
    assert "permissions.erp-worker.network.enabled=false" in sys.argv
    assert 'forced_login_method="chatgpt"' in sys.argv and 'approval_policy="never"' in sys.argv
    assert "mcp_servers={}" in sys.argv and 'web_search="disabled"' in sys.argv
    assert "PARENT_SUPER_SECRET" not in os.environ
    assert "OPENAI_API_KEY" not in os.environ and "CODEX_API_KEY" not in os.environ
    prompt = sys.stdin.read()
    role, _, behavior = prompt.partition(" ")
    base = ":read-only" if role == "review" else ":workspace"
    assert f'permissions.erp-worker.extends="{base}"' in sys.argv
    assert "model_reasoning_effort=\"high\"" in sys.argv
    output = pathlib.Path(sys.argv[sys.argv.index("--output-last-message") + 1])
    schema = pathlib.Path(sys.argv[sys.argv.index("--output-schema") + 1])
    assert len(json.loads(schema.read_text())["required"]) == 5
    emit(type="thread.started", thread_id=f"session-{os.getpid()}")
    if behavior == "sleep":
        time.sleep(20)
    if behavior == "progress":
        for index in range(7):
            emit(type="item.updated", item={"id":"job", "type":"command_execution",
                                          "aggregated_output":"line " + str(index)})
            time.sleep(0.14)
    if behavior == "duplicate":
        for index in range(100):
            emit(type="thread.heartbeat")
            emit(type="item.updated", item={"id":"job", "type":"command_execution",
                                          "aggregated_output":"same output"})
            time.sleep(0.04)
    if behavior == "quota":
        emit(type="turn.failed", error={"message": "429 rate limit"})
        raise SystemExit(1)
    if behavior == "invalid":
        output.write_text("{}")
    else:
        output.write_text(json.dumps({
            "summary": "done",
            "outcome": "completed",
            "decision": "approve" if role == "review" else None,
            "decision_details": None,
            "planning": None,
        }))
    emit(type="turn.completed", usage={"input_tokens": 40, "cached_input_tokens": 20,
                                       "output_tokens": 10, "reasoning_output_tokens": 5})
''')


class CodexAdapterTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.worktree = Path(self.temp.name)
        self.binary = self.worktree / "fake-codex"
        self.binary.write_text(f"#!{sys.executable}\n" + FAKE)
        self.binary.chmod(0o700)
        self.route = {"model": "deep", "effort": "high"}

    def test_paginated_live_protocol_and_default(self):
        catalog = discover(self.binary)
        self.assertEqual(["daily", "deep"], [entry["id"] for entry in catalog])
        self.assertEqual(["high"], catalog[1]["efforts"])
        self.assertEqual({"model": "daily", "effort": "low"}, choose(catalog, {}, "foo", "bar", "review", 1))

    def test_precedence_and_valid_fallback(self):
        catalog = discover(self.binary)
        config = {
            "routing": {
                "roles": {"review": {"model": "daily", "effort": "low"}},
                "domains": {"pim": self.route},
                "modules": {"article": {"model": "daily", "effort": "low"}},
                "workers": {"qa": self.route},
                "fallbacks": [{"model": "daily"}],
            },
        }
        self.assertEqual(self.route, choose(catalog, config, "task", "qa", "review", 1))
        task = {"id": "task", "domain": "pim", "module": "article"}
        self.assertEqual({"model": "daily", "effort": "low"}, choose(catalog, config, task, "qa2", "review", 1))
        self.assertEqual(self.route, choose(catalog, config, task, "qa", "review", 1))
        self.assertEqual({"model": "daily", "effort": "low"}, choose(catalog, config, "task", "qa", "review", 2))
        with self.assertRaises(CodexError):
            choose(catalog, {"default": {"model": "deep", "effort": "unsupported"}}, None, None, "review", 1)

    def test_quota_reads_only_default_window_usage_and_reset(self):
        window = {"used_percent": 100, "window_minutes": 10080, "resets_at": 2000000000}
        limits = provider_limits(self.binary)
        self.assertEqual(limits, {"primary": window})
        self.assertEqual(weekly_limit(limits), window)

    def test_weekly_quota_matches_duration_in_either_slot(self):
        short = {"used_percent": 99, "window_minutes": 300, "resets_at": 2000000000}
        week = {"used_percent": 20, "window_minutes": 10080, "resets_at": None}
        self.assertEqual(weekly_limit({"primary": short, "secondary": week}), week)
        self.assertIsNone(weekly_limit({"secondary": short}))
        self.assertIsNone(weekly_limit({"secondary": {**week, "window_minutes": None}}))
        self.assertIsNone(weekly_limit(None))
        higher = {**week, "used_percent": 65}
        self.assertEqual(weekly_limit({"primary": week, "secondary": higher}), higher)

    def test_independent_worker_sessions_and_usage(self):
        with patch.dict(os.environ, {"PARENT_SUPER_SECRET": "hidden", "OPENAI_API_KEY": "fixture",
                                     "CODEX_API_KEY": "fixture"}):
            implementation = run_worker(self.binary, self.worktree, "implementation ok", self.route, "implementation", 5, lambda: None)
            review = run_worker(self.binary, self.worktree, "review ok", self.route, "review", 5, lambda: None)
        self.assertEqual("completed", implementation["outcome"])
        self.assertEqual("approve", review["decision"])
        self.assertNotEqual(implementation["session_id"], review["session_id"])
        self.assertEqual({"input_tokens": 40, "cached_input_tokens": 20, "output_tokens": 10,
                          "reasoning_output_tokens": 5}, review["usage"])

    def test_timeout_and_structured_failures(self):
        timeout = run_worker(self.binary, self.worktree, "implementation sleep", self.route, "implementation", 0.2, lambda: None)
        self.assertEqual("idle_timeout", timeout["error_type"])
        self.assertTrue(timeout["session_id"])
        with self.assertRaises(ProcessLookupError):
            os.kill(int(timeout["session_id"].removeprefix("session-")), 0)
        invalid = run_worker(self.binary, self.worktree, "implementation invalid", self.route, "implementation", 5, lambda: None)
        self.assertEqual("invalid_output", invalid["error_type"])
        failed = run_worker(self.binary, self.worktree, "implementation quota", self.route, "implementation", 5, lambda: None)
        self.assertEqual("rate_limit", failed["error_type"])

    def test_worker_progress_can_extend_past_the_initial_deadline(self):
        start=time.monotonic()
        answer=run_worker(self.binary,self.worktree,"implementation progress",self.route,"implementation",0.5,lambda:None)
        self.assertEqual("completed",answer["outcome"])
        self.assertGreater(time.monotonic()-start,0.5)

    def test_heartbeats_and_duplicate_updates_do_not_prevent_inactivity_timeout(self):
        answer=run_worker(self.binary,self.worktree,"implementation duplicate",self.route,"implementation",0.5,lambda:None)
        self.assertEqual("idle_timeout",answer["error_type"])

    def test_heartbeat_cancellation_propagates(self):
        calls = 0

        def tick():
            nonlocal calls
            calls += 1
            if calls == 3:
                raise TimeoutError("lease stopped")

        with self.assertRaisesRegex(TimeoutError, "lease stopped"):
            run_worker(self.binary, self.worktree, "implementation sleep", self.route, "implementation", 5, tick)
