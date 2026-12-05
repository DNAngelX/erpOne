"""Authenticated local operator dashboard for the ERP orchestrator."""

from __future__ import annotations

import base64
import hashlib
import hmac
import ipaddress
import json
import os
import re
import secrets
import socket
import ssl
import threading
from collections import OrderedDict
from datetime import datetime, timezone
from html import escape
from http import HTTPStatus
from http.cookies import CookieError, SimpleCookie
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlencode, urlsplit

from .runner import profile_escalation, routing_policy
from .state import MODEL_ROLES, MODEL_SCOPES

DEFAULT_HOST = "127.0.0.1"
DEFAULT_PORT = 8090
SESSION_COOKIE = "erp_orchestrator_session"
MAX_BODY_BYTES = 65536
ASSET = Path(__file__).with_name("dashboard.css")
SECURITY_POLICY = (
    "default-src 'none'; style-src 'self'; form-action 'self'; "
    "base-uri 'none'; frame-ancestors 'none'"
)

# Accepted actions are deliberately closed even if the store supports other commands.
ACTIONS = {
    "start": {},
    "resume": {},
    "pause": {},
    "stop": {},
    "dry_run": {},
    "pilot": {"count": 3, "task_id": 3872},
    "priority": {"task_id": 160, "priority": 5},
    "pause_task": {"task_id": 160},
    "retry": {"task_id": 160},
    "integrate": {"task_id": 160, "pull_request": 10},
    "approve_scope": {"task_id": 160},
    "regression": {"task_id": 160, "reason": 800},
    "decision": {"decision_id": 160, "operation": 16, "value": 5000},
    "set_concurrency": {"concurrency": 3},
    "set_weekly_reserve": {"percent": 2},
    "worker": {"worker_id": 160, "operation": 16},
    "model": {"scope": 24, "key": 160, "model": 120, "effort": 24},
    "backup": {},
    "restore": {"backup_id": 160},
}
LABELS = {
    "start": "Starten",
    "resume": "Fortsetzen",
    "pause": "Pausieren",
    "stop": "Geordnet stoppen",
    "dry_run": "Trockenlauf",
    "pilot": "Pilot",
    "priority": "Priorität setzen",
    "pause_task": "Aufgabe pausieren",
    "retry": "Erneut versuchen",
    "integrate": "Integration freigeben",
    "approve_scope": "Paketumfang freigeben",
    "regression": "Regression erfassen",
    "decision": "Speichern",
    "set_concurrency": "Übernehmen",
    "set_weekly_reserve": "Reserve speichern",
    "worker": "Übernehmen",
    "model": "Modell setzen",
    "backup": "Backup erstellen",
    "restore": "Wiederherstellen",
}
OPERATION_LABELS = {
    "answer": "Beantworten", "reject": "Ablehnen", "research": "Recherchieren",
    "question": "Rückfrage", "correct": "Korrigieren",
    "pause": "Pausieren", "stop": "Stoppen", "resume": "Fortsetzen", "start": "Starten",
}
DECISION_OPERATIONS = ("answer", "reject", "research", "question", "correct")
WORKER_OPERATIONS = ("start", "pause", "stop", "resume")
PROFILE_LABELS = {"routine":"Routine","standard":"Standard","complex":"Complex","critical":"Critical"}


def _text(value):
    if value is None or value == "":
        return "—"
    if isinstance(value, bool):
        return "Ja" if value else "Nein"
    if isinstance(value, (dict, list, tuple)):
        value = json.dumps(value, ensure_ascii=False, default=str)
    return escape(str(value), quote=True)


def _record_value(record, fields):
    for field in fields:
        if field not in record or record[field] is None:
            continue
        value = record[field]
        if field in {"started", "finished", "at", "created", "timestamp", "lease_until", "resets_at", "checked_at", "retry_after"} and isinstance(value, (int, float)):
            return datetime.fromtimestamp(value, tz=timezone.utc).strftime("%Y-%m-%d %H:%M:%S UTC")
        if field == "result" and not isinstance(value, (str, int, float, bool)):
            continue
        return value
    return None


def _records(value):
    if isinstance(value, list):
        return [record for record in value if isinstance(record, dict)]
    if isinstance(value, dict):
        return [
            {"id": key, **record}
            for key, record in value.items()
            if isinstance(record, dict)
        ]
    return []


def _form(action, token, values=None, field_html="", label=None, anchor=None, disabled=False):
    hidden = {"action": action, "csrf": token, **(values or {})}
    if anchor:
        hidden["return_to"] = anchor
    fields = "".join(
        f'<input type="hidden" name="{key}" value="{escape(str(value), quote=True)}">'
        for key, value in hidden.items()
    )
    return (
        f'<form class="action" method="post" action="/control">{fields}{field_html}'
        f'<button type="submit"{" disabled" if disabled else ""}>{label or LABELS[action]}</button></form>'
    )


def _table(title, key, rows, columns, actions=None):
    if rows:
        headings = "".join(f'<th scope="col">{label}</th>' for label, _ in columns)
        if actions:
            headings += '<th scope="col">Aktionen</th>'
        body = []
        for record in rows:
            cells = "".join(f"<td>{fields(record) if callable(fields) else _text(_record_value(record, fields))}</td>"
                            for _, fields in columns)
            if actions:
                cells += f"<td>{actions(record)}</td>"
            anchor = f' id="{key}-{_text(record["id"])}"' if record.get("id") is not None else ""
            body.append(f"<tr{anchor}>{cells}</tr>")
        content = (
            '<div class="table-wrap"><table>'
            f'<thead><tr>{headings}</tr></thead><tbody>{"".join(body)}</tbody></table></div>'
        )
    else:
        content = '<p class="empty">Keine Einträge vorhanden.</p>'
    return f'<section id="{key}"><h2>{title}</h2>{content}</section>'


def _route_choice(catalog, current=None, required=False):
    current=current or {}
    groups=[]
    matched=False
    for model in catalog:
        options=[]
        for effort in model["efforts"]:
            selected=model["model"]==current.get("model") and effort==current.get("effort")
            matched=matched or selected
            options.append(f'<option value="{_text(model["model"])}:{_text(effort)}"{" selected" if selected else ""}>'
                           f'{_text(model["model"])} / {_text(effort)}</option>')
        groups.append(f'<optgroup label="{_text(model["display_name"])}">{"".join(options)}</optgroup>')
    if required:
        placeholder=f'<option value="" disabled{" selected" if not matched else ""}>Modell und Reasoning wählen</option>'
    else:
        placeholder=f'<option value="inherit"{" selected" if not matched else ""}>Konfiguration übernehmen</option>'
    return f'<label>Modell und Reasoning <select name="route"{" required" if required else ""}>{placeholder}{"".join(groups)}</select></label>'


def _model_panel(settings, token):
    routing=settings.get("routing") or {}
    overrides=settings.get("overrides") or {}
    policy=routing_policy(routing,overrides)
    catalog_info=settings.get("model_catalog") or {}
    catalog=_records(catalog_info.get("models"))
    profile_blocks=[]
    for key, route in policy.get("profiles",{}).items():
        stages=[("Erster Versuch","profiles",key,route)]
        retries=profile_escalation(policy,key)
        stages.extend((f"Wiederholung {rank}","profile_fallbacks",f"{key}.{rank}",
                       retries[rank-1] if len(retries)>=rank else {}) for rank in (1,2))
        rows=[]
        for label, scope, target, active in stages:
            custom=overrides.get(scope,{}).get(target)
            form=_form("model",token,{"scope":scope,"key":target},_route_choice(catalog,active,required=True),
                       label="Regel speichern",anchor="settings",disabled=not catalog)
            if custom:
                form+=_form("model",token,{"scope":scope,"key":target,"route":"inherit"},
                            label="Regel zurücksetzen",anchor="settings")
            display=f'{_text(active.get("model"))} / {_text(active.get("effort"))}'
            rows.append(f'<div class="routing-stage" id="rule-{target}-{scope}"><h4>{label}</h4><p>{display}</p>{form}</div>')
        profile_blocks.append(f'<details id="profile-{key}"><summary>{PROFILE_LABELS[key]} · '
                              f'{_text(route["model"])} / {_text(route["effort"])}</summary>{"".join(rows)}</details>')
    scopes={"roles":"Rolle","domains":"Domain","modules":"Modul","tasks":"Aufgabe","workers":"Worker"}
    selector=''.join(f'<option value="{key}">{scopes[key]}</option>' for key in MODEL_SCOPES)
    override_input=(f'<label>Geltung <select name="scope">{selector}</select></label>'
                    '<label>Schlüssel <input name="key" maxlength="120" required></label>'
                    +_route_choice(catalog,required=True))
    rules=[]
    for scope in MODEL_SCOPES:
        for key,route in policy.get(scope,{}).items():
            remove=""
            if key in overrides.get(scope,{}):
                remove=_form("model",token,{"scope":scope,"key":key,"route":"inherit"},
                             label="Override entfernen",anchor="settings")
            rules.append(f'<li>{scopes[scope]} · {_text(key)} · {_text(route.get("model"))} / {_text(route.get("effort"))}{remove}</li>')
    rules_html=f'<ul>{"".join(rules)}</ul>' if rules else '<p class="empty">Keine Overrides vorhanden.</p>'
    choices_note=f'<p class="empty">Rollen: {_text(", ".join(MODEL_ROLES))}</p>'
    providers=_table("Verfügbare Modelle", "models", catalog, [
        ("Modell",("model",)),("Name",("display_name",)),("Reasoning-Stufen",("efforts",)),
        ("Standard-Reasoning",("default_effort",)),
    ])
    catalog_date=_record_value(catalog_info,("checked_at",))
    return (
        f'{providers}<p>Modellkatalog geprüft {_text(catalog_date)}.</p>'
        f'<h3>Routing-Profile und Eskalation</h3>{"".join(profile_blocks)}'
        f'<h3>Rollenspezifische und manuelle Overrides</h3>{choices_note}'
        f'{_form("model",token,field_html=override_input,anchor="settings",disabled=not catalog)}{rules_html}'
    )


def _dependency_graph(tasks):
    items={task["id"]:task for task in tasks}
    rows=[]
    for task in tasks:
        prerequisites=task.get("dependencies",[])
        if not prerequisites:
            continue
        links="".join(f'<li><a href="#tasks-{_text(parent)}">{_text(parent)}</a>'
                      f' <span>{_text(items.get(parent,{}).get("status"))}</span></li>' for parent in prerequisites)
        key=_text(task["id"])
        rows.append(f'<li id="dependency-{key}"><ul>{links}</ul><span aria-label="ist Voraussetzung für">→</span>'
                    f'<div><a href="#tasks-{key}">{key}</a> <span>{_text(task.get("status"))}</span></div></li>')
    content=f'<ol class="dependency-graph">{"".join(rows)}</ol>' if rows else '<p class="empty">Keine Abhängigkeiten vorhanden.</p>'
    return f'<section id="dependencies"><h2>Abhängigkeiten</h2>{content}</section>'


def _render(snapshot, token, result=None):
    tasks = _records(snapshot.get("tasks"))
    decisions = _records(snapshot.get("decisions"))
    workers = _records(snapshot.get("workers"))
    settings = snapshot.get("settings") or {}
    coverage = snapshot.get("coverage") or {}
    test_runs = _records(snapshot.get("test_runs"))
    attempts = _records(snapshot.get("attempts"))
    mode = settings.get("mode")
    paused = mode == "paused" or bool(settings.get("paused", snapshot.get("paused", False)))
    mode_label = {
        "running": "Aktiv", "stopped": "Gestoppt", "paused": "Pausiert",
        "pilot": "Pilot", "draining": "Wird beendet",
    }.get(mode)
    mode_label = mode_label or ("Pausiert" if paused else "Unbekannt")
    concurrency = settings.get("concurrency", settings.get("max_workers"))
    rollout = settings.get("rollout_enabled",True) and not settings.get("recovery_required")
    pilot = settings.get("pilot_enabled",True) and not settings.get("recovery_required")
    controls=(
        ("start",not rollout or mode!="stopped"),
        ("pause",mode not in {"running","pilot"}),
        ("resume",not paused or not (pilot if settings.get("resume_mode")=="pilot" else rollout)),
        ("stop",mode in {"stopped","draining"}),
        ("dry_run",False),
    )
    launch_controls = "".join(_form(action,token,anchor="overview",disabled=disabled) for action,disabled in controls)
    concurrency_input = (
        '<label for="concurrency">Parallelität</label>'
        f'<input id="concurrency" name="concurrency" type="number" min="1" max="{_text(settings.get("max_workers",32))}" '
        f'value="{_text(concurrency) if concurrency is not None else ""}" required>'
    )
    launch_controls += _form("pilot", token, field_html=(
        f'<label>Pilot-Aufgaben ohne Paketliste <input name="count" type="number" min="1" max="{_text(settings.get("pilot_cap",3))}" value="1" required></label>'
        '<label>Paket-IDs, durch Komma getrennt <input name="task_id" maxlength="3872"></label>'
    ),anchor="overview",disabled=not pilot or mode in {"running","draining"})
    rollout_note='<p>Die Vollvergabe ist gesperrt. Der begrenzte Pilot kann separat gestartet werden.</p>' if not rollout and pilot else ""
    pilot_targets=", ".join(settings.get("pilot_targets") or [])
    pilot_note=(f'<p>Pilotkontingent {settings.get("pilot_remaining",0)} · Pakete {_text(pilot_targets)}</p>'
                if mode=="pilot" else "")

    backup_input = '<label>Backup-ID <input name="backup_id" maxlength="160" required></label>'
    backup_values = snapshot.get("backups", settings.get("backups"))
    backups = _records(backup_values)
    backup_list = ""
    if backups:
        backup_list = "<ul>" + "".join(
            f'<li>{_text(item.get("id"))} {_form("restore", token, {"backup_id": item["id"]})}</li>'
            for item in backups if item.get("id")
        ) + "</ul>"
    limits=settings.get("limits",{})
    priced=bool((settings.get("routing") or {}).get("prices"))
    uncached=limits.get("token_basis")=="uncached"
    day,total=settings.get("daily",{}),settings.get("total",{})
    usage_rows=[
        {"metric":"Gemeldete Tokens","day":day.get("tokens") if day.get("token_observations") else None,
         "total":total.get("tokens") if total.get("token_observations") else None,
         "day_limit":None if uncached else limits.get("daily_tokens"),"total_limit":None if uncached else limits.get("total_tokens")},
        {"metric":"Cache-Eingabetokens","day":day.get("cached_tokens"),"total":total.get("cached_tokens")},
        {"metric":"Tokens ohne Cache-Eingaben","day":day.get("uncached_tokens"),"total":total.get("uncached_tokens"),
         "day_limit":limits.get("daily_tokens") if uncached else None,"total_limit":limits.get("total_tokens") if uncached else None},
        {"metric":"Modellaufrufe","day":day.get("turns"),"total":total.get("turns"),
         "day_limit":limits.get("daily_turns"),"total_limit":limits.get("max_turns")},
        {"metric":"Reasoning-Ausgabetokens","day":day.get("reasoning_output_tokens"),"total":total.get("reasoning_output_tokens")},
        {"metric":"Phasen ohne vollständige Token-Zähler","day":day.get("unknown_token_turns"),
         "total":total.get("unknown_token_turns")},
        {"metric":"Geschätzte Kosten","day":day.get("cost") if priced and day.get("cost_observations") else None,
         "total":total.get("cost") if priced and total.get("cost_observations") else None,
         "day_limit":limits.get("daily_cost"),"total_limit":limits.get("total_cost")},
    ]
    cost_warning = (
        '<p class="notice">Für einzelne Versuche liegen keine Kostenangaben vor.</p>'
        if settings.get("cost_warning") else ""
    )
    if not priced:
        cost_warning='<p>Für diesen Zugang sind keine Geldbeträge hinterlegt. Verbrauch und Kontingent werden separat erfasst.</p>'
    budget = settings.get("budget_status")
    reset=settings.get("budget_retry_at")
    budget_reasons={
        "daily token limit":"Token-Tageslimit erreicht.",
        "daily turn limit":"Tageslimit für Modellaufrufe erreicht.",
        "daily cost limit":"Tageslimit für geschätzte Kosten erreicht.",
        "provider cooldown":"Anbieterkontingent vorübergehend ausgeschöpft.",
        "weekly reserve":"Die eingestellte Wochenreserve ist erreicht.",
        "weekly quota unavailable":"Das Wochenkontingent wird erneut beim Anbieter abgefragt.",
    }
    retry_note=(f' Automatischer Wiederanlauf ab {datetime.fromtimestamp(reset,timezone.utc):%d.%m.%Y %H:%M} UTC, sobald das Limit es zulässt.'
                if reset else "")
    budget_notice=(f'<p class="notice">Modellstarts zurückgestellt. {_text(budget_reasons.get(budget,budget))}{retry_note}</p>'
                   if budget else "")
    quota = settings.get("provider_quota") or {}
    quota_rows=[{"name":name,**window} for name,window in (quota.get("windows") or {}).items()]
    quota_table=_table("Codex-Kontingent","quota",quota_rows,[
        ("Fenster",("name",)),("Minuten",("window_minutes",)),
        ("Verbraucht in %",("used_percent",)),("Rücksetzung",("resets_at",)),
    ])
    weekly=settings.get("weekly_quota")
    weekly_panel=""
    if weekly:
        remaining=f'{weekly["remaining_percent"]} %' if weekly.get("fresh") else "Messwert ausstehend"
        reserve_input=(
            '<label>Wochenreserve in % <input name="percent" type="number" min="1" max="99" '
            f'value="{_text(weekly.get("reserve_percent"))}" required></label>'
        )
        weekly_panel=f'<p>Codex-Wochenkontingent verfügbar: {remaining}</p>'+_form(
            "set_weekly_reserve",token,field_html=reserve_input,anchor="settings")
    usage_totals=_table("Nutzung und Budgets","usage-totals",usage_rows,[
        ("Messwert",("metric",)),("Heute",("day",)),("Gesamt",("total",)),
        ("Tageslimit",("day_limit",)),("Gesamtlimit",("total_limit",)),
    ])
    usage_tables = "".join(
        _table(title, "usage-"+dimension, _records((settings.get("usage_by") or {}).get(dimension)), [
            ("Name", ("name",)), ("Phasen", ("phases",)), ("Phasen mit Token-Zählern", ("token_observations",)),
            ("Eingabetokens", ("input_tokens",)),
            ("Ausgabetokens", ("output_tokens",)), ("Sekunden", ("seconds",)),
            ("Geschätzte Kosten", ("estimated_cost",)), ("Phasen mit Kostenschätzung", ("cost_observations",)),
        ])
        for dimension,title in (("model","Verbrauch nach Modell"),("module","Verbrauch nach Modul"))
    )
    run_seconds=limits.get("run_seconds")
    if weekly:
        run_label="Modellstarts nach Wochenkontingent"
    else:
        run_label=f'Laufzeitlimit {_text(run_seconds)} Sekunden' if run_seconds is not None else 'Dauerbetrieb'
    config_panel = (
        '<section id="settings"><h2>Modelle und Nutzung</h2>'
        f'<p>Backend {_text(settings.get("backend"))} · Tokenreservierung {_text(limits.get("reserve_tokens"))} · '
        f'{run_label}</p>'
        f'<p>Worker-Inaktivitätslimit {_text(settings.get("phase_idle_seconds"))} Sekunden</p>'
        f'{weekly_panel}{_model_panel(settings,token)}{usage_totals}{cost_warning}{budget_notice}{quota_table}{usage_tables}'
        '<h3>Backups</h3><div class="controls">'
        f'{_form("backup", token)}{_form("restore", token, field_html=backup_input)}</div>{backup_list}</section>'
    )

    def operation_select(operations):
        options = "".join(
            f'<option value="{operation}">{OPERATION_LABELS[operation]}</option>'
            for operation in operations
        )
        return f'<label>Aktion <select name="operation">{options}</select></label>'

    def task_actions(task):
        task_id = _record_value(task, ("id", "task_id", "key"))
        if task_id is None:
            return "—"
        values = {"task_id": task_id}
        anchor=f"tasks-{task_id}"
        status = task.get("status")
        priority = _text(task.get("priority", 0))
        priority_input = (
            f'<label>Priorität <input name="priority" type="number" min="0" max="4" value="{priority}" required></label>'
        )
        forms = []
        if status in {"queued", "paused"}:
            label = "Aufgabe fortsetzen" if status == "paused" else None
            forms.append(_form("pause_task", token, values, label=label, anchor=anchor))
        if status in {"blocked", "failed", "paused"}:
            forms.append(_form("retry", token, values, anchor=anchor))
        if status == "awaiting_integration":
            pr_field=('<label>GitHub-Pull-Request <input name="pull_request" type="number" min="1" '
                      'max="2147483647" required></label>') if settings.get("backend")=="codex" else ""
            forms.append(_form("integrate", token, values, field_html=pr_field, anchor=anchor))
        if status == "awaiting_scope":
            forms.append(_form("approve_scope", token, values, anchor=anchor))
        if status == "done":
            forms.append(_form("regression", token, values,
                '<label>Reproduktion <input name="reason" maxlength="800" required></label>',anchor=anchor))
        forms.append(_form("priority", token, values, priority_input,anchor=anchor))
        return "".join(forms)

    def decision_actions(decision):
        decision_id = _record_value(decision, ("id", "decision_id", "key"))
        if decision_id is None:
            return "—"
        details = decision.get("details") or {}
        options = details.get("options", []) if isinstance(details, dict) else []
        answered=decision.get("status")=="answered"
        anchor=f"decisions-{decision_id}"
        choice = ""
        if options:
            action = "correct" if answered else "answer"
            choices = "".join(f'<option value="{_text(option)}">{_text(option)}</option>' for option in options)
            choice = _form("decision", token, {"decision_id": decision_id, "operation": action},
                           f'<label>Option <select name="value" required>{choices}</select></label>',
                           label="Option speichern",anchor=anchor)
        return choice + _form("decision", token, {"decision_id": decision_id}, (
            operation_select(("correct",) if answered else ("answer","research","question","reject"))
            + '<label>Freitext <textarea name="value" maxlength="4000" rows="2" required></textarea></label>'
        ),anchor=anchor)

    def worker_actions(worker):
        worker_id = _record_value(worker, ("id", "worker_id", "name"))
        if worker_id is None:
            return "—"
        operations={"stopped":("start",),"paused":("resume","stop"),"running":("pause","stop")}.get(worker.get("mode"),())
        anchor=f"worker-status-{worker_id}"
        forms="".join(_form("worker",token,{"worker_id":worker_id,"operation":operation},
                            label=OPERATION_LABELS[operation],anchor=anchor) for operation in operations)
        override=(settings.get("overrides") or {}).get("workers",{}).get(worker_id)
        catalog=(settings.get("model_catalog") or {}).get("models") or []
        forms+=_form("model",token,{"scope":"workers","key":worker_id},_route_choice(catalog,override),
                     anchor=anchor,disabled=not catalog)
        return forms

    def task_links(task_ids):
        return " · ".join(f'<a href="#tasks-{_text(key)}">{_text(key)}</a>' for key in task_ids) or "—"

    def worker_logs(worker):
        rows=[attempt for attempt in attempts if attempt.get("worker")==worker.get("id")][:5]
        if not rows:
            return "—"
        entries="".join(f'<li><a href="#attempts-{_text(row["id"])}">{_text(row.get("role"))} · '
                        f'{_text(row.get("result") or "Aktiv")}</a> {_text(row.get("summary"))}</li>' for row in rows)
        return f'<details><summary>Letzte Phasen</summary><ul>{entries}</ul></details>'

    def record_details(record, key, label):
        value=record.get(key)
        return f'<details><summary>{label}</summary><div>{_text(value)}</div></details>' if value else "—"

    coverage_rows = _records(coverage)
    if not coverage_rows and isinstance(coverage, dict):
        coverage_rows = [
            {"id": key, "value": value}
            for key, value in coverage.items()
            if isinstance(value, (int, float, str))
        ]

    summaries = {}
    for kind in ("domain", "module"):
        grouped = {}
        for task in tasks:
            name = task.get(kind) or "—"
            item = grouped.setdefault(name, {"name":name,"done":0,"total":0,"blocked":0,"waiting":0})
            item["total"] += 1
            item["done"] += task.get("status") == "done"
            item["blocked"] += task.get("status") in {"blocked","failed","awaiting_scope"}
            item["waiting"] += task.get("status")=="queued" and bool(task.get("waiting_on"))
        summaries[kind] = sorted(grouped.values(), key=lambda row: row["name"])
    for row in workers:
        row.setdefault("lease_until", max(
            (task.get("lease_until") for task in tasks if task.get("worker") == row.get("id") and task.get("lease_until")),
            default=None,
        ))
    status_columns = [("Status", ("status", "state", "mode"))]
    progress_columns=[("Fertig",("done",)),("Gesamt",("total",)),("Wartet auf Abhängigkeiten",("waiting",)),
                      ("Blockiert",("blocked",))]
    coverage_totals=_table("Coverage nach Status","coverage-status",
        [{"status":key,"count":count} for key,count in sorted((snapshot.get("coverage_counts") or {}).items())],
        [("Status",("status",)),("Einträge",("count",))])
    coverage_detail=_table("Coverage-Register","coverage-register",coverage_rows,[
        ("Funktion",("title","id")),("Art",("kind",)),("Paket",lambda row: task_links([row["package_id"]]) if row.get("package_id") else "—"),
        *status_columns,("REST-Freigabe",("compatibility_scope",)),("Offene Evidenz",("limitation",)),
    ])
    workers_table=_table("Worker-Status","worker-status",workers,[
        ("Worker",("id",)),("Slot aktiviert",("configured",)),*status_columns,
        ("Aktive Aufgaben",lambda row: task_links(row.get("active",[]))),("Lease bis",("lease_until",)),
        ("Protokoll",worker_logs),
    ],worker_actions)
    event_page=snapshot.get("event_pagination",{})
    event_links=[]
    if event_page.get("before") is not None:
        event_links.append('<a href="/#events">Neueste Ereignisse</a>')
    if event_page.get("older") is not None:
        event_links.append(f'<a href="/?events_before={_text(event_page["older"])}#events">Ältere Ereignisse</a>')
    tables = [
        _table("Fortschritt nach Domain", "domains", summaries["domain"], [
            ("Domain", ("name",)),*progress_columns,
        ]),
        _table("Fortschritt nach Modul", "modules", summaries["module"], [
            ("Modul", ("name",)),*progress_columns,
        ]),
        _table("Testergebnisse","tests",test_runs,[
            ("Prüfung",("stage",)),("Aufgabe",lambda row: task_links([row["task_id"]]) if row.get("task_id") else "—"),
            ("Commit",("sha",)),("Status",("status",)),("Ende",("finished",)),
            ("Ergebnis",("summary",)),("Testdateien",lambda row: record_details(row,"files",f'{len(row.get("files",[]))} Dateien')),
        ]),
        f'<section id="coverage"><h2>Feature Coverage</h2>{coverage_totals}'
        f'<details><summary>{len(coverage_rows)} Registereinträge anzeigen</summary>{coverage_detail}</details></section>',
        f'<section id="workers"><h2>Worker Management</h2>'
        f'{_form("set_concurrency",token,field_html=concurrency_input,anchor="workers")}{workers_table}</section>',
        _dependency_graph(tasks),
        _table("Aufgaben", "tasks", tasks, [
            ("Aufgabe", ("title", "name", "id", "task_id")),
            ("Modul", ("module", "area")), ("Bereich", ("domain",)), *status_columns,
            ("Priorität", ("priority",)), ("Commit", ("sha",)),
            ("Abhängigkeiten", lambda row: task_links(row.get("dependencies",[]))),
            ("Offene Funktionsnachweise", lambda row: record_details(row,"waiting_on_features","Nachweise anzeigen")),
            ("Ergebnis", ("summary", "result_summary")),
            ("Paketdetails",lambda row: record_details(row,"details","Paket öffnen")),
        ], task_actions),
        _table("Worker- und Modellprotokoll", "attempts", attempts, [
            ("Versuch", ("id", "attempt_id")), ("Aufgabe", ("task_id", "task")),
            ("Worker",("worker",)),("Sitzung",("session_id",)),
            ("Geprüfter Commit",("candidate_commit",)),("Review-Entscheid",("review_decision",)),
            ("Rolle", ("role",)), ("Modell", ("model",)), ("Aufwand", ("effort",)), ("Status", ("result",)), ("Fehlerklasse", ("error_type",)),
            ("Eingabetokens", ("input_tokens",)), ("Ausgabetokens", ("output_tokens",)), ("Kosten", ("cost",)), ("Kostenbasis", ("cost_kind",)), ("CPU s", ("cpu_seconds",)), ("Peak RSS KiB", ("peak_rss_kib",)),
            ("Beginn", ("started", "started_at", "created_at")), ("Ende", ("finished", "ended_at", "finished_at")),
            ("Sekunden", ("duration",)),
            ("Ergebnis", ("summary", "result_summary", "result")),
        ]),
        _table("Entscheidungen", "decisions", decisions, [
            ("ID", ("id",)), ("Anfrage", ("title", "question")), ("Modul", ("module",)),
            ("Domain", ("domain",)), ("Priorität", ("priority",)),
            *status_columns,("Antwort",("answer",)),("Details",lambda row: record_details(row,"details","Belege und Optionen")),
            ("Voraussetzungen",lambda row: record_details(row,"prerequisite_gates","Gates zum Zeitpunkt der Frage")),
            ("Auswirkung",lambda row: task_links((row.get("impact") or {}).get("affected_tasks",[]))),
            ("Verlauf",lambda row: record_details(row,"history","Entscheidungsverlauf")),
        ], decision_actions),
        _table("Ereignisse", "events", _records(snapshot.get("events")), [
            ("Zeitpunkt", ("created_at", "timestamp", "at")),
            ("Ereignis", ("type", "event", "kind", "action")),
            ("Bezug", ("entity", "task_id", "task")), ("Meldung", ("message", "summary", "details")),
        ]) + (f'<p>{" · ".join(event_links)}</p>' if event_links else ""),
    ]
    open_decisions = sum(row.get("status") in {"pending", "requested", "open", "research", "clarification"} for row in decisions)
    banner = f'<p class="notice" role="status">{_text(result)}</p>' if result else ""
    done=sum(row.get("status")=="done" for row in tasks)
    queued=sum(row.get("status")=="queued" for row in tasks)
    waiting=sum(row.get("status")=="queued" and bool(row.get("waiting_on")) for row in tasks)
    blocked=sum(row.get("status") in {"blocked","failed","awaiting_scope"} for row in tasks)
    tests_passed=(settings.get("test_counts") or {}).get("passed",0)
    tests_failed=(settings.get("test_counts") or {}).get("failed",0)
    title="ERP Orchestrator · Dry Run" if settings.get("backend")=="dry_run" else "ERP Orchestrator"
    return (
        '<!doctype html><html lang="de"><head><meta charset="utf-8">'
        '<meta name="viewport" content="width=device-width, initial-scale=1">'
        f'<title>{title}</title><link rel="stylesheet" href="/dashboard.css"></head><body>'
        f'<header><div class="frame"><h1>{title}</h1><a href="/">Aktualisieren</a></div></header>'
        '<main class="frame"><nav aria-label="Ansichten">'
        '<a href="#overview">Übersicht</a><a href="#workers">Worker</a><a href="#tasks">Aufgaben</a>'
        '<a href="#dependencies">Abhängigkeiten</a><a href="#decisions">Entscheidungen</a>'
        '<a href="#coverage">Coverage</a><a href="#tests">Tests</a><a href="#attempts">Protokoll</a>'
        '<a href="#settings">Modelle und Nutzung</a><a href="#events">Ereignisse</a></nav>'
        f'{banner}<section class="overview" id="overview"><h2>Projektübersicht</h2>'
        f'<dl><div><dt>Ausführung</dt><dd>{_text(mode_label)}</dd></div>'
        f'<div><dt>Abgeschlossen</dt><dd>{done} / {len(tasks)}</dd></div>'
        f'<div><dt>In der Queue</dt><dd>{queued}</dd></div><div><dt>Wartet auf Abhängigkeiten</dt><dd>{waiting}</dd></div>'
        f'<div><dt>Blockiert oder fehlgeschlagen</dt><dd>{blocked}</dd></div>'
        f'<div><dt>Offene Entscheidungen</dt><dd>{open_decisions}</dd></div>'
        f'<div><dt>Aktive Worker</dt><dd>{sum(bool(worker.get("active")) for worker in workers)} / {_text(concurrency)}</dd></div>'
        f'<div><dt>Coverage-Einträge</dt><dd>{len(coverage_rows)}</dd></div>'
        f'<div><dt>Prüfungen bestanden / fehlgeschlagen</dt><dd>{tests_passed} / {tests_failed}</dd></div></dl>'
        f'<p>Integration <code>{_text(settings.get("integration_ref"))}</code> · '
        f'<code>{_text(settings.get("integration_head"))}</code></p>{rollout_note}{pilot_note}'
        f'<h3>Systemsteuerung</h3><div class="controls">{launch_controls}</div></section>'
        f'{"".join(tables)}{config_panel}</main></body></html>'
    ).encode()


def _bind_address(host):
    if host == "localhost":
        host = DEFAULT_HOST
    address = ipaddress.ip_address(host)
    if address.is_unspecified or address.is_multicast or not (address.is_loopback or address.is_private):
        raise ValueError("Provide a loopback address or an explicit private LAN address")
    return address


def create_server(store, host=DEFAULT_HOST, port=DEFAULT_PORT, cert_file=None, key_file=None):
    """Build the dashboard server. Call serve_forever() to run it."""
    password = os.environ.get("ERP_ORCHESTRATOR_PASSWORD")
    if not password:
        raise ValueError("Set ERP_ORCHESTRATOR_PASSWORD before starting the dashboard")
    address = _bind_address(host)
    if bool(cert_file) != bool(key_file) or (not address.is_loopback and not cert_file):
        raise ValueError("A private LAN bind requires both a TLS certificate and key.")
    tls = None
    if cert_file:
        tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        tls.minimum_version = ssl.TLSVersion.TLSv1_2
        tls.load_cert_chain(cert_file, key_file)
    scheme = "https" if tls else "http"
    origin_override = os.environ.get("ERP_ORCHESTRATOR_ORIGIN")
    if origin_override:
        origin = urlsplit(origin_override)
        if origin.scheme not in {"http", "https"} or not origin.hostname or origin.username or origin.password or origin.path or origin.query or origin.fragment:
            raise ValueError("ERP_ORCHESTRATOR_ORIGIN must be an HTTP(S) origin without a path")
    else:
        origin = None
    auth_bytes = f"operator:{password}".encode()
    signing_key = secrets.token_bytes(32)
    stylesheet = ASSET.read_bytes()
    notices = OrderedDict()
    notice_lock = threading.Lock()

    def control_notice(outcome):
        if not isinstance(outcome, dict):
            return "Aktion übernommen."
        if isinstance(outcome.get("ready"), list):
            ready = [value for value in outcome["ready"] if isinstance(value, str)]
            preview = ", ".join(ready[:20])
            return f"Trockenlauf: {len(ready)} startbereite Aufgaben." + (f" {preview}" if preview else "")
        if isinstance(outcome.get("backup_id"), str):
            return f'Backup erstellt. ID {outcome["backup_id"]}'
        if isinstance(outcome.get("restored"), str):
            return f'Backup {outcome["restored"]} wiederhergestellt.'
        return "Aktion übernommen."

    def signature(session):
        return hmac.new(signing_key, session.encode("ascii"), hashlib.sha256).hexdigest()

    class DashboardServer(ThreadingHTTPServer):
        address_family = socket.AF_INET6 if address.version == 6 else socket.AF_INET

    class Handler(BaseHTTPRequestHandler):
        def setup(self):
            self.request.settimeout(10)
            super().setup()

        def log_message(self, _format, *args):
            pass

        def _send(self, status, content=b"", content_type="text/plain; charset=utf-8", headers=None):
            self.send_response(status)
            self.send_header("Content-Type", content_type)
            self.send_header("Content-Length", str(len(content)))
            self.send_header("Cache-Control", "no-store")
            self.send_header("Content-Security-Policy", SECURITY_POLICY)
            self.send_header("X-Content-Type-Options", "nosniff")
            self.send_header("X-Frame-Options", "DENY")
            self.send_header("Referrer-Policy", "same-origin")
            for key, value in (headers or {}).items():
                self.send_header(key, value)
            self.end_headers()
            self.wfile.write(content)

        def _auth(self):
            supplied_host = self.headers.get("Host", "").lower()
            literal = f"[{address}]" if address.version == 6 else str(address)
            port_number = self.server.server_port
            direct_hosts = {f"{literal}:{port_number}"}
            if address.is_loopback:
                direct_hosts.add(f"localhost:{port_number}")
            if port_number == 80:
                direct_hosts |= {value.removesuffix(":80") for value in direct_hosts}
            if supplied_host not in direct_hosts and (not origin or supplied_host != origin.netloc.lower()):
                self._send(HTTPStatus.BAD_REQUEST, "Ungültiger Host.".encode())
                return False
            scheme, _, credentials = self.headers.get("Authorization", "").partition(" ")
            try:
                value = base64.b64decode(credentials, validate=True) if scheme.lower() == "basic" else b""
            except ValueError:
                value = b""
            if hmac.compare_digest(auth_bytes, value):
                return True
            self._send(HTTPStatus.UNAUTHORIZED, headers={
                "WWW-Authenticate": 'Basic realm="ERP Orchestrator", charset="UTF-8"'
            })
            return False

        def _session(self):
            cookie = SimpleCookie()
            try:
                cookie.load(self.headers.get("Cookie", ""))
            except CookieError:
                return None
            if SESSION_COOKIE not in cookie:
                return None
            value = cookie[SESSION_COOKIE].value
            session, separator, proof = value.partition(".")
            if separator and re.fullmatch(r"[a-zA-Z0-9_-]{43}", session) and hmac.compare_digest(signature(session).encode(), proof.encode()):
                return session
            return None

        def _origin_matches(self):
            if self.headers.get("Sec-Fetch-Site") not in {None, "same-origin", "none"}:
                return False
            supplied_origin = self.headers.get("Origin")
            if supplied_origin is None:
                return True
            request_host = self.headers["Host"].lower()
            if origin and request_host == origin.netloc.lower():
                return supplied_origin.lower() == origin_override.lower()
            return supplied_origin.lower() == f"{scheme}://{request_host}"

        def do_GET(self):
            if not self._auth():
                return
            if not self.path.startswith("/") or self.path.startswith("//"):
                self._send(HTTPStatus.BAD_REQUEST)
                return
            target = urlsplit(self.path)
            if target.path == "/dashboard.css":
                self._send(HTTPStatus.OK, stylesheet, "text/css; charset=utf-8")
                return
            if target.path != "/":
                self._send(HTTPStatus.NOT_FOUND)
                return
            session = self._session() or secrets.token_urlsafe(32)
            cookie = f"{SESSION_COOKIE}={session}.{signature(session)}; Path=/; HttpOnly; SameSite=Strict"
            if tls or (origin and origin.scheme == "https" and self.headers["Host"].lower() == origin.netloc.lower()):
                cookie += "; Secure"
            with notice_lock:
                notice = notices.pop(session, None) if target.query == "saved=1" else None
            query=parse_qs(target.query)
            before=query.get("events_before")
            if before and (len(before)!=1 or not re.fullmatch(r"[1-9][0-9]{0,17}",before[0])):
                self._send(HTTPStatus.BAD_REQUEST)
                return
            try:
                snapshot=store.snapshot(events_before=int(before[0])) if before else store.snapshot()
                page = _render(snapshot, signature("form:" + session), notice)
            except Exception:
                self._send(HTTPStatus.INTERNAL_SERVER_ERROR, "Dashboard nicht verfügbar.".encode())
                return
            self._send(HTTPStatus.OK, page, "text/html; charset=utf-8", {"Set-Cookie": cookie})

        def do_POST(self):
            if not self._auth():
                return
            if self.path != "/control":
                self._send(HTTPStatus.NOT_FOUND)
                return
            session = self._session()
            if not session or not self._origin_matches():
                self._send(HTTPStatus.FORBIDDEN)
                return
            if self.headers.get_content_type() != "application/x-www-form-urlencoded" or self.headers.get("Transfer-Encoding"):
                self._send(HTTPStatus.UNSUPPORTED_MEDIA_TYPE)
                return
            try:
                length = int(self.headers.get("Content-Length", ""))
                if not 0 < length <= MAX_BODY_BYTES:
                    raise ValueError
                form = parse_qs(self.rfile.read(length).decode(), keep_blank_values=True, max_num_fields=12)
                if any(len(values) != 1 for values in form.values()):
                    raise ValueError
                fields = {key: values[0] for key, values in form.items()}
            except (UnicodeError, ValueError):
                self._send(HTTPStatus.BAD_REQUEST)
                return
            if not hmac.compare_digest(signature("form:" + session).encode(), fields.pop("csrf", "").encode()):
                self._send(HTTPStatus.FORBIDDEN)
                return
            action = fields.pop("action", "")
            fragment=fields.pop("return_to","")
            if fragment and not re.fullmatch(r"[a-z][a-zA-Z0-9._-]{0,159}",fragment):
                self._send(HTTPStatus.BAD_REQUEST)
                return
            if action=="model" and "route" in fields:
                if set(fields)!={"scope","key","route"}:
                    self._send(HTTPStatus.BAD_REQUEST)
                    return
                route=fields.pop("route")
                if route=="inherit":
                    fields.update(model="",effort="")
                else:
                    model,_,effort=route.partition(":")
                    fields.update(model=model,effort=effort)
            limits = ACTIONS.get(action)
            optional_empty = {"model","effort"} if action == "model" else {"value"} if action == "decision" else {"task_id"} if action=="pilot" else set()
            optional_missing = {"task_id"} if action == "pilot" else {"pull_request"} if action=="integrate" else set()
            if limits is None or not set(limits)-optional_missing <= set(fields) <= set(limits) or any(
                len(value) > limits[key] or (not value.strip() and key not in optional_empty)
                for key, value in fields.items()
            ):
                self._send(HTTPStatus.BAD_REQUEST)
                return
            operation = fields.get("operation")
            if (
                (action == "decision" and operation not in DECISION_OPERATIONS)
                or (action == "worker" and operation not in WORKER_OPERATIONS)
            ):
                self._send(HTTPStatus.BAD_REQUEST)
                return
            for key, pattern in (("concurrency", r"[1-9][0-9]{0,2}"), ("count", r"[1-9][0-9]{0,2}"),
                                 ("priority", r"[0-4]"), ("percent", r"[1-9][0-9]?"),
                                 ("pull_request", r"[1-9][0-9]{0,9}")):
                if key not in fields:
                    continue
                if not re.fullmatch(pattern, fields[key]):
                    self._send(HTTPStatus.BAD_REQUEST)
                    return
                fields[key] = int(fields[key])
            if action=="pilot" and "," in fields.get("task_id",""):
                fields["task_ids"]=[key.strip() for key in fields.pop("task_id").split(",")]
                fields.pop("count")
            try:
                outcome = store.control(action, fields)
            except ValueError as exc:
                self._send(HTTPStatus.CONFLICT, str(exc).encode())
                return
            except KeyError:
                self._send(HTTPStatus.CONFLICT, "Aktion für den aktuellen Zustand nicht verfügbar.".encode())
                return
            except Exception:
                self._send(HTTPStatus.INTERNAL_SERVER_ERROR, "Aktion fehlgeschlagen.".encode())
                return
            if isinstance(outcome, dict) and outcome.get("ok") is False:
                self._send(HTTPStatus.CONFLICT, "Aktion für den aktuellen Zustand nicht verfügbar.".encode())
                return
            with notice_lock:
                notices[session] = control_notice(outcome)
                notices.move_to_end(session)
                if len(notices) > 100:
                    notices.popitem(last=False)
            location="/?"+urlencode({"saved":1})+("#"+fragment if fragment else "")
            self._send(HTTPStatus.SEE_OTHER, headers={"Location":location})

    server = DashboardServer((str(address), port), Handler)
    if tls:
        server.socket = tls.wrap_socket(server.socket, server_side=True, do_handshake_on_connect=False)
    return server


def serve(store, host=DEFAULT_HOST, port=DEFAULT_PORT, cert_file=None, key_file=None):
    """Serve the dashboard until interrupted."""
    with create_server(store, host, port, cert_file, key_file) as server:
        server.serve_forever()
