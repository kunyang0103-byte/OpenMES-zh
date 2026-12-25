"""仅使用回环 HTTP、临时状态库、随机生成的测试凭据和合成业务数据。"""

import hashlib
import hmac
import json
import os
import re
import sqlite3
import stat
import subprocess
import sys
import time
from concurrent.futures import ThreadPoolExecutor
from contextlib import contextmanager
from dataclasses import replace
from datetime import datetime, timedelta, timezone
from http.client import HTTPConnection
from pathlib import Path
from threading import Thread
from unittest.mock import Mock

import pytest

from personal_agent.clients import ClientError
from personal_agent.config import AgentConfig
from personal_agent.dingtalk_a2ui import DingTalkA2UIClient
from personal_agent.sentinel import SentinelConfig
from personal_agent.sentinel.formatter import format_heartbeat_digest, format_openmes_webhook_alert
from personal_agent.sentinel.heartbeat_runner import run_once
from personal_agent.sentinel.state import SentinelState
from personal_agent.sentinel.webhook_server import create_server

from . import local_api, synthetic

ROOT = Path(__file__).resolve().parents[1]
SCRIPT = ROOT / "openclaw/scripts/bootstrap_openclaw.py"
ISSUE = {"id": 7, "severity": "HIGH", "status": "OPEN", "non_conforming_qty": 2}


@pytest.fixture
def config(tmp_path):
    return SentinelConfig(
        agent=AgentConfig(dingtalk_client_id=synthetic(), dingtalk_client_secret=synthetic(),
                          dingtalk_owner_user_id=synthetic(), state_db_path=tmp_path / "state.db"),
        webhook_secret=synthetic())


def test_state_expiry_and_persistent_count(config, monkeypatch):
    path = config.agent.state_db_path
    state = SentinelState(path)
    now = time.time()
    monkeypatch.setattr(time, "time", lambda: now)
    assert state.should_emit("a", "one", 60)
    state.record_sent("a", "webhook", "high", "one", 60)
    state = SentinelState(path)
    now += 59
    assert not state.should_emit("a", "one", 60)
    assert state.should_emit("b", "one", 60)
    assert state.should_emit("a", "two", 60)
    now += 1
    assert state.should_emit("a", "one", 60)
    state.record_sent("a", "webhook", "warning", "two", 60)
    with sqlite3.connect(path) as db:
        assert db.execute("SELECT severity,payload_hash,count FROM sentinel_deliveries").fetchone() == (
            "warning", "two", 2)
    assert stat.S_IMODE(path.stat().st_mode) == 0o600


@contextmanager
def receiver(config, ding):
    with create_server("localhost", 0, config=config, ding=ding) as server:
        thread = Thread(target=server.serve_forever, kwargs={"poll_interval": 0.01}, daemon=True)
        thread.start()

        def request(raw, headers, path="/webhooks/openmes"):
            http = HTTPConnection("localhost", server.server_port, timeout=5)
            try:
                http.request("GET" if raw is None else "POST", path, raw, headers)
                response = http.getresponse()
                return response.status, json.loads(response.read())
            finally:
                http.close()

        try:
            yield request
        finally:
            server.shutdown()
            thread.join()


def signed(config, data=ISSUE, event="quality_issue.created", *, skew=0, legacy=False, stamp=""):
    raw = json.dumps({"event": event, "timestamp": stamp, "data": data},
                     ensure_ascii=False, separators=(",", ":")).encode()
    timestamp = str(int(time.time()) + skew)
    body = raw if legacy else timestamp.encode() + b"." + raw
    signature = hmac.new(config.webhook_secret.encode(), body, hashlib.sha256).hexdigest()
    return raw, {"X-OpenMES-Signature": "sha256=" + signature, "X-OpenMES-Timestamp": timestamp,
                 "X-OpenMES-Event": event, "Content-Type": "application/json"}


def test_webhook_raw_utf8_signature_and_dingtalk_receipt(config):
    hidden = synthetic()

    def dispatch(call):
        if call.path.endswith("accessToken"):
            return {"accessToken": synthetic(), "expireIn": 7200}
        return {"success": True, "result": {"outTrackId": call.body["outTrackId"]}}

    with local_api(dispatch) as (url, calls):
        ding = DingTalkA2UIClient(synthetic(), synthetic(), api_base=url)
        with receiver(config, ding) as request:
            assert request(None, {}, "/health") == (200, {"ok": True})
            assert request(*signed(config, {**ISSUE, "title": "异常/" + hidden})) == (200, {"ok": True})
        assert len(calls) == 2
        card = calls[-1].body
        assert calls[-1].path.endswith("/createAndDeliver")
        assert card["flowStatus"] == "FINISH" and len(card["a2uiMessages"]) == 3
        assert card["openSpaceId"].endswith(config.agent.dingtalk_owner_user_id)
        assert "质量异常" in card["summary"] and hidden not in repr(card)


@pytest.mark.parametrize("fault", ["bad", "missing", "timestamp", "past", "future", "legacy", "payload", "secret"])
def test_webhook_rejects_before_delivery(config, fault):
    raw, headers = signed(config, skew={"past": -400, "future": 400}.get(fault, 0), legacy=fault == "legacy")
    if fault == "bad":
        headers["X-OpenMES-Signature"] = "sha256=" + synthetic() * 2
    if fault == "missing":
        headers.pop("X-OpenMES-Signature")
    if fault == "timestamp":
        headers.pop("X-OpenMES-Timestamp")
    if fault == "payload":
        raw += b" "
    if fault == "secret":
        config = replace(config, webhook_secret="")
    ding = Mock()
    with receiver(config, ding) as request:
        assert request(raw, headers)[0] == 401
    ding.send_a2ui_card.assert_not_called()


def test_legacy_is_explicit_and_no_mixed_signatures(config):
    config = replace(config, legacy_signature=True)
    ding = Mock()
    with receiver(config, ding) as request:
        assert request(*signed(config))[0] == 401
        assert request(*signed(config, legacy=True))[0] == 200
    ding.send_a2ui_card.assert_called_once()


def test_webhook_concurrency_cooldown_change_and_failure(config):
    ding = Mock()
    with receiver(config, ding) as request:
        ding.send_a2ui_card.side_effect = ClientError(synthetic())
        assert request(*signed(config))[0] == 503
        ding.send_a2ui_card.side_effect = None
        with ThreadPoolExecutor(max_workers=5) as pool:
            codes = list(pool.map(lambda i: request(*signed(config, stamp=str(i)))[0], range(5)))
        assert sorted(codes) == [200, 202, 202, 202, 202]
        assert request(*signed(config, {**ISSUE, "updated_at": "变更"}))[0] == 202
        assert request(*signed(config, {**ISSUE, "non_conforming_qty": 3}))[0] == 200
        assert request(*signed(config, {**ISSUE, "id": 8}))[0] == 200
    assert ding.send_a2ui_card.call_count == 4


def test_webhook_noise_and_event_integrity(config):
    ding = Mock()
    with receiver(config, ding) as request:
        raw, headers = signed(config)
        headers["X-OpenMES-Event"] = "issue.created"
        assert request(raw, headers)[0] == 400
        assert request(*signed(config, ISSUE, "work_order.progress"))[0] == 202
        assert request(*signed(config, {**ISSUE, "severity": "LOW"}))[0] == 202
        assert request(*signed(config, {"id": 7, "work_order_id": 2}, "issue.created"))[0] == 202
        assert request(*signed(config, {"id": 7}, "issue.created"))[0] == 200
        assert request(*signed(config, {"id": 7, "status": "DONE"}, "work_order.status_changed"))[0] == 202
        for status in ("BLOCKED", "PAUSED"):
            assert request(*signed(config, {"id": 7, "status": status}, "work_order.status_changed"))[0] == 200
        for missing, code in ((0, 202), (1, 200)):
            data = {"id": 7, "totals": {"missing": missing}}
            assert request(*signed(config, data, "shipment.confirmed"))[0] == code
        # 只声明超限长度，服务端应在读取任何正文之前拒绝。
        assert request(b"", {"Content-Length": str(1024 * 1024 + 1)})[0] == 413
    assert ding.send_a2ui_card.call_count == 4


def text_lines(card):
    parts = card[-1]["updateComponents"]["components"]
    return [part["text"] for part in parts if part["component"] == "Text"]


def test_four_line_format_and_priority():
    jargon = "MCP SQLite JSON API asOf"
    items = [{"kind": k, "count": 2, "severity": s, "title": jargon} for k, s in (
        ("portal", "warning"), ("ipqc", "high"), ("shortages", "high"),
        ("overdue", "critical"), ("stale", "info"))]
    assert format_heartbeat_digest(items[-1:]) == ("", [])
    title, card = format_heartbeat_digest(items)
    lines = text_lines(card)
    assert title.startswith("有 4 类") and len(lines) == 4 and "校准已逾期" in lines[1]
    assert "单据" not in str(lines)
    shipment = {"totals": dict(missing=1, unexpected_scans=2, duplicate_scans=3, blocked_scans=4),
                "driver_name": jargon, "id": jargon}
    _, alert = format_openmes_webhook_alert("shipment.confirmed", shipment)
    assert len(text_lines(alert)) == 4
    assert not any(word in repr(lines + text_lines(alert)) for word in jargon.split())


def systems(config, *, mes=False, bom=False):
    c = replace(config.agent, openmes_base_url="http://localhost", bom_base_url="http://localhost",
                openmes_token=synthetic() if mes else "", bom_username=synthetic(),
                bom_password=synthetic() if bom else "")
    return replace(config, agent=c, bom_entities=("DEMO",))


def green_clients():
    mes, bom = Mock(), Mock()
    mes.list_pending_shortages.return_value = {"data": [], "meta": {"total": 0}}
    mes.get_ipqc_queue.return_value = {"counts": {"actionable": 0, "all": 3}, "data": []}
    mes.get_alert_counts.return_value = {"data": {"total": 0}}
    mes.get_calibration_alerts.return_value = {"data": {"overdue_count": 0, "due_soon_count": 0}}
    bom.get_collection_status.return_value = {"configured": True, "jobs": [{"status": "ok"}]}
    bom.get_sync_history.return_value = {"receipts": [{"kind": "erp", "complete": True},
                                                     {"kind": "erp", "outcome": "failed"}]}
    bom.get_supplier_portal_queue.return_value = {"counts": {"all": 10, "invoices": 0, "release": 3},
                                                  "rows": [{"number": "DEMO"}]}
    bom.get_budget_daily.return_value = {
        "today": "2030-01-01", "overdue": [{"days_overdue": 8, "handled": {"at": "2030-01-01"}},
                                           {"days_overdue": 2, "amount": "10"}],
        "days": [{"date": "2030-01-02", "amount": "120000", "lines": [{"amount": "60000"}] * 2},
                 {"date": "2030-01-05", "amount": "200000"}]}
    return mes, bom


def test_green_silent_and_missing_credentials_never_call(config):
    mes, bom = green_clients()
    ding = Mock()
    assert not run_once(systems(config), mes=mes, bom=bom, ding=ding)["sent"]
    assert not mes.mock_calls and not bom.mock_calls
    result = run_once(systems(config, mes=True, bom=True), mes=mes, bom=bom, ding=ding)
    assert result == {"sent": False, "findings": [], "errors": [], "skipped": []}
    assert not ding.mock_calls and len(mes.mock_calls) == len(bom.mock_calls) == 4


def test_mes_only_errors_do_not_hide_redlines(config, caplog):
    mes, bom = green_clients()
    cfg, ding = systems(config, mes=True), Mock()
    mes.get_ipqc_queue.side_effect = RuntimeError(cfg.agent.openmes_token)
    row = {"id": 9, "qty_short": 6}
    mes.list_pending_shortages.return_value = {"data": [row], "meta": {"total": 35}}
    mes.get_calibration_alerts.return_value = {"data": {"overdue_count": 1, "due_soon_count": 3}}
    mes.get_alert_counts.return_value = {"data": {"total": 5, "issues": 2}}
    result = run_once(cfg, mes=mes, bom=bom, ding=ding)
    assert result["sent"] and result["errors"] == ["巡检队列"]
    assert {f["kind"]: f["count"] for f in result["findings"]} == {
        "shortages": 35, "overdue": 1, "due_soon": 3, "alerts": 5}
    assert cfg.agent.openmes_token not in caplog.text + repr(result) and "巡检队列" in caplog.text
    mes.get_ipqc_queue.assert_called_once_with(status="actionable")
    assert not bom.mock_calls and ding.send_a2ui_card.call_count == 1
    assert ding.send_a2ui_card.call_args.kwargs == {"flow_status": "FINISH"}
    assert not run_once(cfg, mes=mes, bom=bom, ding=ding)["sent"]
    row["qty_short"] = 7
    assert run_once(cfg, mes=mes, bom=bom, ding=ding)["sent"]
    assert ding.send_a2ui_card.call_count == 2


def test_bom_only_per_entity_403_and_budget(config):
    mes, bom = green_clients()
    cfg = replace(systems(config, bom=True), bom_entities=("A", "B"))
    ding = Mock()
    bom.get_collection_status.side_effect = ClientError(synthetic(), 403)
    past = (datetime.now(timezone.utc) - timedelta(days=3)).isoformat()
    bom.get_sync_history.side_effect = [ClientError(synthetic(), 403),
                                       {"receipts": [{"kind": "srm", "captured_at": past, "current": True},
                                                     {"kind": "erp", "outcome": "failed"}]}]
    bom.get_supplier_portal_queue.side_effect = [RuntimeError(synthetic()), {"counts": {"invoices": 2}}]
    daily = bom.get_budget_daily.return_value
    daily["overdue"].append({"days_overdue": 7, "amount": "5"})
    daily["days"].append({"date": "2030-01-04", "lines": [{"amount": "100000.00"}]})
    result = run_once(cfg, mes=mes, bom=bom, ding=ding)
    assert result["sent"] and not mes.mock_calls
    assert result["skipped"] == ["采集", "同步 1"] and result["errors"] == ["供应商单据 1"]
    assert [call.args[0] for call in bom.get_budget_daily.call_args_list] == ["A", "B"]
    assert {f["kind"] for f in result["findings"]} == {
        "sync", "stale", "portal", "payable_overdue", "payable_soon"}
    ding.send_a2ui_card.assert_called_once()
    assert len(text_lines(ding.send_a2ui_card.call_args.args[1])) == 4


def test_heartbeat_failed_delivery_retries_and_discovers_entities(config):
    mes, bom = green_clients()
    cfg = replace(systems(config, mes=True, bom=True), bom_entities=())
    mes.get_ipqc_queue.return_value = {"counts": {"actionable": 4}, "data": []}
    bom.list_projects.return_value = {"sources": [{"project": {"entity": "A"}}] * 2}
    bom.get_collection_status.return_value = {"jobs": [{"status": "problem"}]}
    ding = Mock()
    ding.send_a2ui_card.side_effect = [ClientError(synthetic()), {}]
    result = run_once(cfg, mes=mes, bom=bom, ding=ding)
    assert not result["sent"] and result["errors"] == ["告警投递"]
    assert {f["kind"] for f in result["findings"]} == {"ipqc", "collection"}
    bom.get_supplier_portal_queue.assert_called_once_with("A")
    assert run_once(cfg, mes=mes, bom=bom, ding=ding)["sent"]
    assert not run_once(cfg, mes=mes, bom=bom, ding=ding)["sent"]


def test_shared_sync_round_is_counted_once_across_entities(config):
    _, bom = green_clients()
    cfg = replace(systems(config, bom=True), bom_entities=("A", "B"))
    ding = Mock()
    bom.get_sync_history.return_value = {
        "receipts": [{"kind": "erp", "complete": False}, {"kind": "tc", "outcome": "failed"}],
        "rounds": [{"id": "round-demo", "failed_count": 1, "incomplete_count": 2}],
    }
    result = run_once(cfg, bom=bom, ding=ding)
    assert not result["errors"] and result["sent"]
    assert sum(row["count"] for row in result["findings"]) == 5
    assert "数据同步异常 5 项" in str(text_lines(ding.send_a2ui_card.call_args.args[1]))
    assert not run_once(replace(cfg, bom_entities=("B", "A")), bom=bom, ding=ding)["sent"]


def test_configuration_and_cli_once(tmp_path, monkeypatch):
    monkeypatch.setattr(os, "environ", {"SENTINEL_BOM_ENTITIES": " A,B , A,",
                                      "SENTINEL_OPENMES_EVENTS": "issue.created",
                                      "OPENMES_WEBHOOK_SECRET": synthetic()})
    cfg = SentinelConfig.from_env()
    assert cfg.bom_entities == ("A", "B") and cfg.events == {"issue.created"}
    assert cfg.webhook_secret not in repr(cfg)
    monkeypatch.setenv("SENTINEL_COOLDOWN_SECONDS", "0")
    with pytest.raises(ValueError):
        SentinelConfig.from_env()
    run = subprocess.run([sys.executable, "-B", "-m", "personal_agent.sentinel.heartbeat_runner", "--once"],
                         env={"PYTHONPATH": str(ROOT / "src"), "HOME": str(tmp_path)},
                         capture_output=True, timeout=10)
    assert run.returncode == 0 and not run.stdout and not run.stderr


def bootstrap_env():
    env = {k: synthetic() for k in ("DINGTALK_CLIENT_ID", "DINGTALK_CLIENT_SECRET", "DINGTALK_OWNER_USER_ID",
                                   "BOM_FINAL_USERNAME", "BOM_FINAL_PASSWORD", "OPENMES_API_TOKEN",
                                   "OPENCLAW_GATEWAY_TOKEN", "INTRANET_MODEL_API_KEY", "DEVELOPMENT_MODEL_API_KEY")}
    return dict(env, OPENMES_BASE_URL="http://localhost", BOM_FINAL_BASE_URL="http://localhost",
                INTRANET_MODEL_BASE_URL="https://example.invalid/v1", INTRANET_MODEL_ID="simulation",
                DEVELOPMENT_MODEL_BASE_URL="https://example.invalid/v1", DEVELOPMENT_MODEL_ID="simulation-dev")


def test_cli_once_with_real_clients_on_loopback(tmp_path):
    def dispatch(call):
        if call.path == "/api/v1/auth/login":
            return 200, {"csrf_token": synthetic()}, {"Set-Cookie": f"test={synthetic()}; Path=/api"}
        if call.path.endswith("/accessToken"):
            return {"accessToken": synthetic()}
        if call.path.endswith("/createAndDeliver"):
            return {"success": True, "result": {"outTrackId": call.body["outTrackId"]}}
        if call.path.endswith("/procurement.sync.collection_status"):
            return 403, {}, {}
        if call.path.endswith("/procurement.supplier_portal.queue"):
            return {"data": {"counts": {"all": 11, "shipments": 2}}}
        if call.path.endswith("/shortages/pending"):
            return {"data": [{"id": 1, "qty_short": 1}], "meta": {"total": 6}}
        if call.path.endswith("/ipqc-queue"):
            return {"data": [], "counts": {"actionable": 0}}
        return {"data": {}}

    with local_api(dispatch) as (url, calls):
        env = {**bootstrap_env(), "HOME": str(tmp_path), "PYTHONPATH": str(ROOT / "src"),
               "SENTINEL_BOM_ENTITIES": "DEMO", "OPENMES_BASE_URL": url, "BOM_FINAL_BASE_URL": url,
               "DINGTALK_API_BASE": url}
        for _ in range(2):
            result = subprocess.run([sys.executable, "-B", "-m", "personal_agent.sentinel.heartbeat_runner",
                                     "--once"], env=env, capture_output=True, timeout=10)
            assert result.returncode == 0 and not result.stdout and not result.stderr
        cards = [call.body for call in calls if call.path.endswith("/createAndDeliver")]
        assert len(cards) == 1 and cards[0]["flowStatus"] == "FINISH"
        lines = text_lines([json.loads(message) for message in cards[0]["a2uiMessages"]])
        assert lines == ["有 2 类异常待处理", "• 欠料待审批 6 笔", "• 供应商单据待核 2 项"]


def bootstrap(tmp_path, *args, env=None, secrets=()):
    result = subprocess.run([sys.executable, "-B", str(SCRIPT), *args], text=True, cwd=tmp_path,
                            env={"HOME": str(tmp_path), **(env or {})}, capture_output=True, timeout=10)
    assert not any(value in result.stdout + result.stderr for value in secrets)
    return result


@pytest.mark.parametrize("profile", ["intranet", "development"])
def test_bootstrap_private_and_redacted(tmp_path, profile):
    env = bootstrap_env()
    secret_values = tuple(env.values())
    inputs = tmp_path / "settings.env"
    inputs.write_text("\n".join(f"{k}='{v}'" for k, v in env.items()), encoding="utf-8")
    inputs.chmod(0o600)
    target = tmp_path / "isolated" / "config.json"
    args = ("--output", target, "--env-file", inputs)
    options = dict(env={"PERSONAL_AGENT_MODEL_PROFILE": profile}, secrets=secret_values)
    result = bootstrap(tmp_path, *args, "--dry-run", **options)
    assert result.returncode == 0 and not target.parent.exists()
    assert bootstrap(tmp_path, *args, **options).returncode == 0
    assert stat.S_IMODE(target.stat().st_mode) == 0o600
    config = json.loads(target.read_text())
    assert set(config["models"]["providers"]) == {profile}
    defaults = config["agents"]["defaults"]
    assert defaults["model"]["primary"] == profile + "/" + env[profile.upper() + "_MODEL_ID"]
    assert defaults["model"]["fallbacks"] == [] and defaults["blockStreamingDefault"] == "off"
    assert defaults["systemAgent"] == {"agentId": "main"} and config["agents"]["ownership"] == "explicit"
    channel = config["channels"]["dingtalk-connector"]
    assert channel["clientSecret"] == env["DINGTALK_CLIENT_SECRET"]
    assert channel["allowFrom"] == [env["DINGTALK_OWNER_USER_ID"]] and channel["groupPolicy"] == "disabled"
    assert channel["experimentalMultiAgent"]["aliases"] == {
        "总管": "main", "MES": "mes", "采购": "procurement", "质量": "quality"}
    assert not channel["cardShowMetadata"] and channel["cardTemplateMode"] == "legacy"
    servers = config["mcp"]["servers"]
    assert set(servers) == {"openmes", "bom-final", "cross-domain"}
    for name, server in servers.items():
        assert server["command"] == "python3"
        assert server["args"] == ["-m", "personal_agent.mcp_" + name.replace("-", "_")]
    assert "BOM_FINAL_PASSWORD" not in servers["openmes"]["env"]
    assert "OPENMES_API_TOKEN" not in servers["bom-final"]["env"]
    for role in ("main", "mes", "procurement", "quality"):
        work = Path(config["agents"]["entries"][role]["workspace"])
        assert (work / "SOUL.md").read_bytes() == (ROOT / "openclaw/SOUL.md").read_bytes()
        if role != "main":
            assert (work / "AGENTS.md").read_bytes() == (ROOT / f"openclaw/agents/{role}.md").read_bytes()
    assert bootstrap(tmp_path, *args, **options).returncode != 0
    target.chmod(0o644)
    assert bootstrap(tmp_path, *args, "--overwrite", **options).returncode == 0
    assert stat.S_IMODE(target.stat().st_mode) == 0o600


def test_bootstrap_missing_invalid_and_repo_paths(tmp_path):
    env = bootstrap_env()
    secrets = tuple(env.values())
    for change in ({"DINGTALK_CLIENT_SECRET": ""}, {"DINGTALK_OWNER_USER_ID": "*"},
                   {"INTRANET_MODEL_BASE_URL": env["INTRANET_MODEL_API_KEY"]},
                   {"PERSONAL_AGENT_MODEL_PROFILE": "development", "OPENMES_BASE_URL": "https://example.invalid"}):
        assert bootstrap(tmp_path, env={**env, **change}, secrets=secrets).returncode != 0
    for args in (("--env-file", ROOT / ".env.example"), ("--output", ROOT / "openclaw/openclaw.example.json")):
        assert bootstrap(tmp_path, *args, "--dry-run", env=env, secrets=secrets).returncode != 0
    assert not (tmp_path / ".openclaw").exists()


def test_readme_inventory_matches_tool_registrations():
    names = set()
    for module in ("openmes", "bom_final", "cross_domain"):
        source = (ROOT / f"src/personal_agent/mcp_{module}.py").read_text(encoding="utf-8")
        names.update(re.findall(r'@server\.tool\("(\w+)"', source))
    assert len(names) == 35
    table = re.findall(r"^\| \x60(\w+)\x60 \|", (ROOT / "README.md").read_text(encoding="utf-8"), re.M)
    assert sorted(table) == sorted(names)
