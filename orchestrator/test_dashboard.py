import base64
import os
import re
import threading
import unittest
from http.client import HTTPConnection
from unittest.mock import patch
from urllib.parse import urlencode

from orchestrator.dashboard import create_server


class FakeStore:
    def __init__(self):
        self.calls = []

    def snapshot(self, *, events_before=None):
        return {
            "tasks": [{"id": "test-task", "title": "<script>unsafe</script>", "status": "failed"}],
            "decisions": [{"id": "decision-1", "question": "Test?", "status": "pending",
                           "details": {"options": ["Retain the fixture"]}}],
            "settings": {"concurrency": 3},
            "events": [{"id": 2 if events_before is None else 1, "kind": "claimed"}],
            "event_pagination": {"before": events_before, "older": 2 if events_before is None else None},
        }

    def control(self, action, payload):
        self.calls.append((action, payload))
        if action == "dry_run":
            return {"ready": ["sample-1"]}
        return {"ok": True}


class DashboardTest(unittest.TestCase):
    def setUp(self):
        self.store = FakeStore()
        with patch.dict(os.environ, {"ERP_ORCHESTRATOR_PASSWORD": "fake-secret", "ERP_ORCHESTRATOR_ORIGIN": ""}):
            self.server = create_server(self.store, port=0)
        self.thread = threading.Thread(target=self.server.serve_forever)
        self.thread.start()
        self.auth = {"Authorization": "Basic " + base64.b64encode(b"operator:fake-secret").decode()}

    def tearDown(self):
        self.server.shutdown()
        self.server.server_close()
        self.thread.join()

    def request(self, method, path, headers=None, data=None):
        connection = HTTPConnection("127.0.0.1", self.server.server_port, timeout=5)
        try:
            connection.request(method, path, data, headers or {})
            response = connection.getresponse()
            return response.status, dict(response.getheaders()), response.read().decode()
        finally:
            connection.close()

    def session(self):
        status, headers, body = self.request("GET", "/", self.auth)
        self.assertEqual(status, 200)
        return headers["Set-Cookie"].split(";", 1)[0], re.search(r'name="csrf" value="([^"]+)', body)[1], body

    def control(self, cookie, fields, extra_headers=None):
        return self.request("POST", "/control", {
            **self.auth,
            "Cookie": cookie,
            "Content-Type": "application/x-www-form-urlencoded",
            **(extra_headers or {}),
        }, urlencode(fields))

    def test_dashboard_and_stylesheet_require_auth(self):
        self.assertEqual(self.request("GET", "/")[0], 401)
        self.assertEqual(self.request("GET", "/dashboard.css")[0], 401)
        self.assertEqual(self.request("GET", "/", {**self.auth, "Host": "invalid.example"})[0], 400)
        _, _, body = self.session()
        self.assertIn("&lt;script&gt;unsafe&lt;/script&gt;", body)
        self.assertNotIn("<script>unsafe", body)
        self.assertIn('<option value="Retain the fixture">Retain the fixture</option>',body)
        self.assertEqual(self.request("GET", "/dashboard.css", self.auth)[1]["Content-Type"], "text/css; charset=utf-8")

    def test_csrf_requires_session_and_rejects_cross_origin(self):
        cookie, token, _ = self.session()
        other_cookie, _, _ = self.session()
        self.assertEqual(self.control(cookie, {"action": "pause"})[0], 403)
        self.assertEqual(self.control(other_cookie, {"action": "pause", "csrf": token})[0], 403)
        self.assertEqual(self.control(cookie, {"action": "pause", "csrf": token}, {"Origin": "https://invalid.example"})[0], 403)
        self.assertEqual(self.control(cookie, {"action": "pause", "csrf": token}, {"Sec-Fetch-Site": "cross-site"})[0], 403)
        self.assertEqual(self.store.calls, [])

    def test_valid_controls_dispatch_a_fixed_action_and_typed_payload(self):
        cookie, token, _ = self.session()
        status, headers, _ = self.control(cookie, {"csrf": token, "action": "priority", "task_id": "test-task", "priority": "4"}, {
            "Origin": f"http://127.0.0.1:{self.server.server_port}",
        })
        self.assertEqual((status, headers["Location"]), (303, "/?saved=1"))
        self.assertEqual(self.store.calls, [("priority", {"task_id": "test-task", "priority": 4})])
        self.assertEqual(self.control(cookie, {"csrf": token, "action": "execute", "command": "ignored"})[0], 400)
        self.assertEqual(self.control(cookie, {"csrf": token, "action": "worker", "worker_id": "x", "operation": "other"})[0], 400)
        self.assertEqual(self.control(cookie, {"csrf": token, "action": "pause", "unexpected": "x"})[0], 400)
        self.assertEqual(len(self.store.calls), 1)

    def test_missing_password_and_wildcard_bind_fail(self):
        with patch.dict(os.environ, {"ERP_ORCHESTRATOR_PASSWORD": ""}):
            with self.assertRaisesRegex(ValueError, "ERP_ORCHESTRATOR_PASSWORD"):
                create_server(self.store, port=0)
        with patch.dict(os.environ, {"ERP_ORCHESTRATOR_PASSWORD": "fake-secret"}):
            with self.assertRaisesRegex(ValueError, "explicit private LAN address"):
                create_server(self.store, host="0.0.0.0", port=0)

    def test_private_dashboard_requires_tls(self):
        with patch.dict(os.environ, {"ERP_ORCHESTRATOR_PASSWORD": "fixture-password"}):
            with self.assertRaisesRegex(ValueError, "TLS certificate and key"):
                create_server(self.store, host="192.168.11.137", port=0)

    def test_weekly_reserve_is_a_protected_percentage_control(self):
        baseline=self.store.snapshot
        def quota_snapshot(**kwargs):
            page=baseline(**kwargs)
            page["settings"]["weekly_quota"]={"reserve_percent":10,"remaining_percent":87,"fresh":True}
            return page
        self.store.snapshot=quota_snapshot
        cookie,token,body=self.session()
        self.assertIn("Wochenkontingent verfügbar: 87 %",body)
        self.assertIn('name="percent"',body)
        self.assertEqual(self.control(cookie,{"csrf":token,"action":"set_weekly_reserve","percent":"2"})[0],303)
        self.assertEqual(self.store.calls[-1],("set_weekly_reserve",{"percent":2}))
        self.assertEqual(self.control(cookie,{"csrf":token,"action":"set_weekly_reserve","percent":"100"})[0],400)

    def test_pilot_count_and_dry_run_feedback(self):
        cookie, token, _ = self.session()
        self.assertEqual(self.control(cookie, {"csrf": token, "action": "pilot", "count": "2"})[0], 303)
        self.assertEqual(self.store.calls[-1], ("pilot", {"count": 2}))
        self.assertEqual(self.control(cookie, {"csrf": token, "action": "dry_run"})[0], 303)
        headers = {**self.auth, "Cookie": cookie}
        self.assertIn("Trockenlauf: 1 startbereite Aufgaben. sample-1", self.request("GET", "/?saved=1", headers)[2])
        self.assertNotIn("sample-1", self.request("GET", "/?saved=1", headers)[2])

    def test_dashboard_sends_pilot_target_and_scope_confirmation(self):
        cookie, token, body = self.session()
        self.assertIn('name="task_id"',body)
        for action,fields,expected in (
            ("pilot",{"count":"1","task_id":"fixture.one"},{"count":1,"task_id":"fixture.one"}),
            ("pilot",{"count":"1","task_id":"fixture.one, fixture.two"},{"task_ids":["fixture.one","fixture.two"]}),
            ("approve_scope",{"task_id":"fixture.one"},{"task_id":"fixture.one"}),
            ("regression",{"task_id":"fixture.one","reason":"Synthetic fixture"},{"task_id":"fixture.one","reason":"Synthetic fixture"}),
        ):
            status,_,_=self.control(cookie,{"csrf":token,"action":action,**fields})
            self.assertEqual(status,303)
            self.assertEqual(self.store.calls[-1],(action,expected))

    def test_dashboard_links_to_older_events(self):
        _, _, body = self.session()
        self.assertIn('href="/?events_before=2#events"', body)
        status, _, older = self.request("GET", "/?events_before=2", self.auth)
        self.assertEqual(status, 200)
        self.assertIn('id="events-1"', older)
        self.assertIn('href="/#events"', older)
        self.assertNotIn('id="events-2"', older)
        self.assertEqual(self.request("GET", "/?events_before=invalid", self.auth)[0], 400)

if __name__ == "__main__":
    unittest.main()
