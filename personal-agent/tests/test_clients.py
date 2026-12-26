import base64
import hashlib
import json
from uuid import UUID

import pytest

from personal_agent.clients import ClientError
from personal_agent.clients.bom_final_client import BomFinalClient
from personal_agent.clients.openmes_client import OpenMESClient
from personal_agent.config import AgentConfig
from . import local_api, synthetic


def test_env_defaults_and_overrides(tmp_path, monkeypatch):
    for key in ("DINGTALK_DIRECT_CONNECT", "BOM_FINAL_ORIGIN", "DINGTALK_CLIENT_ID",
                "DINGTALK_CLIENT_SECRET", "PERSONAL_AGENT_HTTP_TIMEOUT", "PERSONAL_AGENT_DB_PATH"):
        monkeypatch.delenv(key, raising=False)
    config_file, secret = tmp_path / "config.json", synthetic()
    config_file.write_text(json.dumps({"channels": {"dingtalk": {"clientId": synthetic(), "clientSecret": secret}}}))
    monkeypatch.setenv("OPENCLAW_CONFIG_PATH", str(config_file))
    monkeypatch.setenv("BOM_FINAL_BASE_URL", "https://demo.invalid/")
    cfg = AgentConfig.from_env()
    assert cfg.bom_origin == cfg.bom_base_url == "https://demo.invalid"
    assert cfg.state_db_path.name == "state.sqlite3" and cfg.http_timeout_sec == 20
    assert cfg.dingtalk_direct_connect and cfg.dingtalk_client_secret == secret and secret not in repr(cfg)
    monkeypatch.setenv("DINGTALK_DIRECT_CONNECT", "false")
    assert not AgentConfig.from_env().dingtalk_direct_connect
    monkeypatch.setenv("PERSONAL_AGENT_HTTP_TIMEOUT", "nan")
    with pytest.raises(ValueError):
        AgentConfig.from_env()


def test_sanctum_downloads_and_decisions():
    token = synthetic()

    def respond(call):
        if call.path.endswith(("outbound-pdf", "factory-test-report")):
            return 200, b"%PDF-demo", {"Content-Type": "application/pdf"}
        if call.path.endswith("/export"):
            return 200, b"PK-demo", {"Content-Type": "application/octet-stream"}
        return {"ok": True, "data": [1]}

    with local_api(respond) as (base, calls):
        mes = OpenMESClient(base, token)
        assert mes.me()["data"] == [1]
        mes.get_order_readiness(4)
        assert mes.download_factory_test_report_pdf("SN-DEMO-001") == b"%PDF-demo"
        assert mes.download_voucher_outbound_pdf(8, [1, 2]) == b"%PDF-demo"
        assert mes.download_voucher_prep_list(8, "xlsx") == b"PK-demo"
        mes.approve_shortage(2)
        mes.reject_shortage(3, "待核对")
        with pytest.raises(ValueError):
            mes.get_work_order("../4")
    assert all(r.headers["Authorization"] == "Bearer " + token for r in calls)
    assert [r.path for r in calls] == ["/api/auth/me", "/api/v1/agent/orders/4/readiness",
        "/api/v1/agent/trace/factory-test-report", "/api/v1/agent/warehouse/vouchers/8/outbound-pdf",
        "/api/v1/agent/warehouse/vouchers/8/prep-list/export", "/api/v1/agent/shortages/2/approve",
        "/api/v1/agent/shortages/3/reject"]
    assert calls[2].query == {"serial": ["SN-DEMO-001"]}
    assert calls[3].query == {"transfer_ids": ["1,2"]}
    assert calls[4].query == {"format": ["xlsx"]}
    assert all(c.method == "POST" and UUID(c.headers["Idempotency-Key"]) for c in calls[-2:])
    assert calls[-1].body == {"reason": "待核对"}


def test_paths_and_warehouse_resolution():
    def respond(call):
        if call.path.endswith("/warehouses"):
            return {"data": {"warehouses": [{"id": 2}, {"id": 3}]}}
        return {"data": []}

    with local_api(respond) as (base, calls):
        mes = OpenMESClient(base, synthetic())
        assert len(mes.get_lineside_summary("P-DEMO")["data"]["warehouses"]) == 2
        mes.get_quality_analytics("2025-01-01", "2025-01-10", 3)
        mes.trace_search("批次 A", "lot")
        mes.lot_genealogy_backward(6)
        mes.get_team_day("2025-01-01")
        mes.get_alert_counts()
    assert calls[1].query == {"lineside_warehouse_id": ["2"], "project_ref": ["P-DEMO"]}
    assert calls[3].path.endswith("/quality/analytics/overview")
    assert calls[3].query == {"from": ["2025-01-01"], "to": ["2025-01-10"], "line_id": ["3"]}
    assert calls[4].query == {"q": ["批次 A"], "type": ["lot"]}
    assert [r.path for r in calls[-3:]] == ["/api/v1/material-lots/6/genealogy/backward",
                                         "/api/v1/employee-activities/team-day", "/api/v1/system/alerts/counts"]


@pytest.mark.parametrize("status", [302, 403, 500])
def test_private_error_not_echoed_or_redirected(status):
    token = synthetic()
    with local_api(lambda req: (status, {"message": token}, {"Location": "/other"})) as (base, calls):
        with pytest.raises(ClientError) as error:
            OpenMESClient(base, token).list_work_orders()
        assert len(calls) == 1 and token not in str(error.value) and error.value.status == status


@pytest.mark.parametrize("from_cookie", [False, True])
def test_cookie_csrf_401_and_two_phase(from_cookie):
    keys = []
    digest = synthetic() + synthetic()
    proposal = {"proposal_id": synthetic(), "preview_sha256": digest}

    def respond(call):
        if call.path.endswith("/auth/login"):
            session, csrf = synthetic(), synthetic()
            keys.append((session, csrf))
            if from_cookie:
                return 200, {}, {"Set-Cookie": f"bom_csrf={csrf}; Path=/api; HttpOnly"}
            return 200, {"csrf_token": csrf}, {"Set-Cookie": f"bom_session={session}; HttpOnly; Path=/api"}
        if len(keys) == 1:
            return 401, {}, {}
        if call.path.endswith("/actions"):
            return {"actions": []}
        return {"data": proposal, "meta": {"batch_id": "DEMO"}}

    with local_api(respond) as (base, calls):
        bom = BomFinalClient(base, synthetic(), synthetic())
        assert bom.list_actions() == []
        bom.get_orders_view("DEMO", order_number="PO-DEMO-001")
        action = "procurement.target_prices.save"
        preview = bom.call_two_phase_preview(action, {"items": []})
        assert preview["meta"] == {"batch_id": "DEMO"}
        bom.call_two_phase_confirm(action, preview["data"])
        with pytest.raises(ClientError):
            bom.call_two_phase_confirm(action, {"proposal_id": proposal["proposal_id"]})
        assert calls[0].headers["Origin"] == base
    assert len(keys) == 2 and len(calls) == 7
    assert keys[0][int(from_cookie)] in calls[1].headers["Cookie"]
    assert calls[4].query == {"entity": ["DEMO"], "order_number": ["PO-DEMO-001"]}
    assert calls[5].path.endswith(".preview") and calls[6].path.endswith(".confirm")
    assert calls[6].body == proposal
    for call in calls[5:]:
        assert call.headers["Origin"] == base and keys[1][int(from_cookie)] in call.headers["Cookie"]
        assert call.headers["X-Bom-Csrf-Token"] == keys[1][1]


def test_relogin_post_once_and_never_retry_ambiguous_write():
    def respond(call):
        if call.path.endswith("/auth/login"):
            return 200, {"csrf_token": synthetic()}, {"Set-Cookie": f"session={synthetic()}; Path=/api"}
        return status, {}, {}

    for status, attempts in [(401, 2), (403, 1), (500, 1)]:
        with local_api(respond) as (base, calls):
            bom = BomFinalClient(base, synthetic(), synthetic())
            with pytest.raises(ClientError):
                bom.call_post("demo.confirm", {})
        assert len(calls) == attempts * 2
        if status == 401:
            assert calls[1].headers["X-Bom-Csrf-Token"] != calls[3].headers["X-Bom-Csrf-Token"]


def test_four_exports_and_digest_check():
    raw = b"DEMO\x00"
    encoded, digest = base64.b64encode(raw).decode(), hashlib.sha256(raw).hexdigest()

    def respond(call):
        if call.path.endswith("/auth/login"):
            return 200, {"csrf_token": synthetic()}, {"Set-Cookie": f"session={synthetic()}; Path=/api"}
        if call.path.endswith(".contract.download"):
            kind = call.body["kind"]
            return {"data": {"filename": "demo." + kind, "content_type": "application/" + kind,
                             "content_b64": encoded, "sha256": digest}}
        kind = {"requisition_compliance.download": "rtf", "orders.delivery_note": "xlsx",
                "supplier_sn.label_pdf": "pdf"}[call.path.split("procurement.")[-1]]
        return {"data": {"file_name": "demo." + kind, "mime_type": "application/" + kind,
                         "content_base64": encoded}}

    with local_api(respond) as (base, calls):
        bom = BomFinalClient(base, synthetic(), synthetic())
        assert bom.export_contract_file("DEMO", synthetic(), order_key="KEY") == ("demo.rtf", "application/rtf", raw)
        assert calls[-1].body["order_key"] == "KEY"
        assert bom.export_contract_file("DEMO", synthetic(), "pdf", order_key="KEY")[2] == raw
        assert bom.download_compliance_letter([{}], "SUP-DEMO", digest)[2] == raw
        assert bom.export_delivery_note_xlsx("DEMO", "batch")[2] == raw
        assert bom.export_sn_label_pdf(["SN-DEMO-001"])[2] == raw
        assert all(c.method == "POST" for c in calls)
        digest = synthetic() * 2
        with pytest.raises(ClientError, match="校验失败"):
            bom.export_contract_file("DEMO", synthetic())
        encoded = "*"
        with pytest.raises(ClientError, match="编码异常"):
            bom.export_sn_label_pdf(["SN-DEMO-001"])
