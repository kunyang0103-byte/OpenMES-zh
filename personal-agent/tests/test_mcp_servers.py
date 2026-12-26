"""真实子进程通过 stdio 通信，所有远程交互仅到回环 HTTP 服务。"""

import base64
import json
import os
import subprocess
import sys
from pathlib import Path
from uuid import UUID

import pytest

from personal_agent.gate_store import GateStore
from . import local_api, synthetic

OPENMES = "mcp_openmes"
BOM = "mcp_bom_final"
CROSS = "mcp_cross_domain"
PROJECT, ENTITY = "P-DEMO", "DEMO"
ORDER, MATERIAL, SERIAL = "PO-DEMO-001", "MAT-DEMO", "SN-DEMO-001"
ITEM = {"order_number": ORDER, "project_code": "PRJ", "material_code": MATERIAL}
ROW = {"project_id": PROJECT, "batch_id": "BATCH", "project_code": "PRJ",
       "req_number": "REQ-DEMO", "line_number": "1"}
FILES = {"contract.download": "rtf", "requisition_compliance.download": "rtf",
         "supplier_sn.label_pdf": "pdf", "orders.delivery_note": "xlsx"}


class Services:
    def __init__(self):
        self.fail = set()
        self.sha = synthetic() * 2
        self.preview_id = synthetic()

    def __call__(self, call):
        path = call.path
        if path in self.fail:
            return 503, {"message": "不可转发的上游详情"}, {}
        if path == "/api/v1/auth/login":
            return 200, {"csrf_token": synthetic()}, {"Set-Cookie": f"session={synthetic()}; HttpOnly; Path=/api"}
        if path.startswith("/api/v1/actions/"):
            return {"data": self.bom(path.split("/actions/")[1].removeprefix("procurement.")), "meta": {}}
        if path == "/v1.0/oauth2/accessToken":
            return {"accessToken": synthetic(), "expireIn": 7200}
        if path.startswith("/v1.0/card/"):
            return {"success": True, "result": {"outTrackId": call.body["outTrackId"]}}
        if path == "/media/upload":
            return {"media_id": synthetic(), "errcode": 0}
        if path.endswith("batchSend"):
            return {"processQueryKey": synthetic()}
        if path.endswith(("factory-test-report", "outbound-pdf", "prep-list/export")):
            return 200, b"%PDF-demo", {"Content-Type": "application/pdf"}
        return {"ok": True, "data": self.mes(path.removeprefix("/api/v1/"))}

    def bom(self, name):
        if name in FILES:
            kind = FILES[name]
            return {"file_name": "demo." + kind, "mime_type": "application/" + kind,
                    "content_base64": base64.b64encode(b"demo-file").decode()}
        if name == "contract.generate_plan":
            return {"fields": [{"name": "order_number", "label": "订单", "value": ORDER}]}
        if name in ("contract.generate", "requisition_compliance.preview"):
            return {"preview_id": self.preview_id, "preview_sha256": self.sha}
        if name == "contract.confirm":
            return {"generation_id": synthetic()}
        if name == "projects.list":
            return {"sources": [{"project": {"id": PROJECT, "code": "PRJ", "entity": ENTITY}}]}
        if name == "orders.view":
            return {"orders": [{"order": {"order_number": ORDER}, "order_lines": [ITEM]},
                               {"order": {"order_number": "OTHER"}, "order_lines": [{"material_code": "OTHER"}]}]}
        if name == "orders.received_payables":
            return {"rows": [{"order_number": ORDER, "outstanding": "10"}, {"order_number": "OTHER"}]}
        if name == "supplier_portal.queue":
            return {"rows": [{"number": ORDER}]}
        if name == "supplier_portal.overview":
            return {"shipments": [{"number": n, "declaration": [ITEM]} for n in ("D1", "D2", "D3")],
                    "sn_records": [{"shipment_number": "D1", "sn_code": SERIAL}]}
        return {"rows": [ITEM], "name": name}

    def mes(self, path):
        lot = {"id": 3, "lot_number": "LOT-DEMO", "supplier_reference": "D1", "material": {"code": MATERIAL}}
        mapping = {
            "agent/shortages/pending": [{"id": 7, "material_code": MATERIAL, "qty_short": 1, "reason": "缺件"}],
            "agent/lineside/warehouses": {"warehouses": [{"id": 1}]},
            "agent/lineside/summary": {"balances": [ITEM]},
            "agent/warehouse/vouchers": {"vouchers": [{"work_order": {"erp_project_no": "PRJ"}}]},
            "inspections": [{**ITEM, "delivery_no": "D2", "lot_number": "B", "status": "pending"}],
            "material-lots": [lot], "material-lots/3": lot,
            "agent/trace/search": {"lot": lot, "materials": [{"lot_id": 3, "material_code": MATERIAL}]},
            "serial-units": [{"serial_no": SERIAL, "extra_data": {"received_lot_id": 3}}],
            "material-lots/3/where-used": {"units": [{"serial_no": SERIAL}]},
        }
        return mapping.get(path, {"path": path})


@pytest.fixture
def fixture(tmp_path):
    services = Services()
    with local_api(services) as (base, calls):
        services.calls = calls
        services.db = tmp_path / "state.sqlite3"
        services.env = {
            "PATH": os.environ["PATH"], "PYTHONDONTWRITEBYTECODE": "1",
            "PYTHONPATH": str(Path(__file__).parents[1] / "src"),
            "OPENMES_BASE_URL": base, "OPENMES_API_TOKEN": synthetic(),
            "BOM_FINAL_BASE_URL": base, "BOM_FINAL_USERNAME": synthetic(), "BOM_FINAL_PASSWORD": synthetic(),
            "DINGTALK_API_BASE": base, "DINGTALK_OAPI_BASE": base,
            "DINGTALK_CLIENT_ID": synthetic(), "DINGTALK_CLIENT_SECRET": synthetic(),
            "DINGTALK_OWNER_USER_ID": "owner", "PERSONAL_AGENT_DB_PATH": str(services.db),
            "PERSONAL_AGENT_HTTP_TIMEOUT": "4",
        }
        yield services


def _run(fixture, module, messages):
    proc = subprocess.run([sys.executable, "-m", "personal_agent." + module], env=fixture.env,
                          input="\n".join(messages) + "\n", capture_output=True, text=True, timeout=25)
    assert proc.returncode == 0 and not proc.stderr, proc.stderr
    return [json.loads(line) for line in proc.stdout.splitlines()]


def rpc(fixture, module, *tools):
    def msg(index, method, **args):
        obj = {"jsonrpc": "2.0", "method": method, "params": args}
        if index is not None:
            obj["id"] = index
        return json.dumps(obj)

    messages = [msg(0, "initialize", protocolVersion="2025-06-18", capabilities={},
                    clientInfo={"name": "demo", "version": "1"}),
                msg(None, "notifications/initialized"), msg(1, "ping"), msg(2, "tools/list")]
    messages.extend(msg(i, "tools/call", name=name, arguments=args) for i, (name, args) in enumerate(tools, 3))
    responses = _run(fixture, module, messages)
    assert [r["id"] for r in responses] == list(range(len(messages)-1))
    assert all(r["jsonrpc"] == "2.0" for r in responses)
    assert responses[0]["result"]["protocolVersion"] == "2025-06-18"
    assert responses[1]["result"] == {}
    catalog = responses[2]["result"]["tools"]
    assert len(catalog) == {OPENMES: 16, BOM: 12, CROSS: 7}[module]
    assert {t[0] for t in tools} <= {t["name"] for t in catalog}
    assert all(t["inputSchema"]["additionalProperties"] is False for t in catalog)
    return [r["result"] for r in responses[3:]]


def value(result):
    assert result["isError"] is False, result
    return json.loads(result["content"][0]["text"])


def decision(fixture, prepared, button="confirm"):
    delivery = next(r for r in reversed(fixture.calls) if r.path.endswith("createAndDeliver"))
    messages = list(map(json.loads, delivery.body["a2uiMessages"]))
    confirm = next(c for c in messages[-1]["updateComponents"]["components"] if c["id"] == button)
    context = confirm["action"]["event"]["context"]
    assert context["action_id"] == prepared["action_id"]
    assert context["confirmation_code"] not in json.dumps(prepared)
    return {"action_id": prepared["action_id"], "operator_user_id": "owner",
            "confirmation_code": context["confirmation_code"]}


def test_rpc_errors_and_no_silent_writes(fixture):
    req = {"jsonrpc": "2.0", "method": "tools/call",
           "params": {"name": "openmes_send_factory_test_report_pdf", "arguments": {"serial": SERIAL}}}
    replies = _run(fixture, OPENMES, ["{", "[]", json.dumps({**req, "id": 1}),
                    json.dumps({**req, "id": 2, "method": "initialize"}), json.dumps(req),
                    json.dumps({**req, "id": 3, "method": "missing"}),
                    json.dumps({**req, "id": 4, "params": {"name": "unknown"}})])
    assert [r["error"]["code"] for r in replies if "error" in r] == [-32700, -32600, -32002, -32601, -32602]
    assert not fixture.calls


def test_mes_read_and_owner_only_file_tools(fixture):
    results = rpc(fixture, OPENMES,
        ("openmes_work_orders", {"search": "DEMO"}), ("openmes_order_readiness", {"wo_id": 1}),
        ("openmes_pending_shortages", {}), ("openmes_lineside_summary", {}), ("openmes_vouchers", {}),
        ("openmes_quality_overview", {}), ("openmes_ipqc_queue", {}), ("openmes_bad_parts", {}),
        ("openmes_trace_search", {"q": SERIAL}), ("openmes_lot_genealogy", {"lot_id": 3}),
        ("openmes_oee_downtime", {}), ("openmes_alerts_and_calibration", {}),
        ("openmes_team_day", {"date_str": "2025-01-01"}),
        ("openmes_send_factory_test_report_pdf", {"serial": SERIAL}),
        ("openmes_send_voucher_pdf", {"voucher_id": 1}),
        ("openmes_send_voucher_pdf", {"voucher_id": 1, "user_id": "other"}))
    assert all(value(r) for r in results[:-1])
    assert results[-1]["isError"]
    sent = [r.body for r in fixture.calls if r.path.endswith("batchSend")]
    assert len(sent) == 2 and all(b["userIds"] == ["owner"] for b in sent)


def test_bom_read_and_files(fixture):
    scope = {"entity": ENTITY}
    results = rpc(fixture, BOM,
        ("bom_projects_and_coverage", {"project_id": PROJECT}),
        ("bom_inbox_and_shortages", {"project_id": PROJECT}),
        ("bom_orders_and_srm", {**scope, "order_number": ORDER, "project_id": PROJECT}),
        ("bom_cost_down_and_prices", scope), ("bom_budget_and_invoices", scope),
        ("bom_supplier_portal_and_sync", {**scope, "order_number": ORDER}),
        ("bom_rd_tc_progress_and_diff", {"project_id": PROJECT, "cabin_id": synthetic()}),
        ("bom_parse_supplier_quote", {"project_id": PROJECT, "material_key": MATERIAL, "text": "合成报价"}),
        ("bom_send_sn_label_pdf", {"sn_codes": [SERIAL]}),
        ("bom_send_delivery_note_xlsx", {**scope, "batch_id": "BATCH", "rules_version": fixture.sha,
         "title": "送货单", "supplier_code": "SUP-DEMO", "shipment_date": "2025-01-01",
         "lines": [{"order_number": ORDER, "line_number": "1", "allocation_number": "1", "quantity": 2}]}))
    assert all("errors" not in value(r) for r in results)
    assert value(results[7])["name"] == "sourcing.quote_parse"
    assert [value(r)["filename"] for r in results[-2:]] == ["demo.pdf", "demo.xlsx"]
    assert sum(r.path.endswith("auth/login") for r in fixture.calls) == 1
    assert all(r.headers["X-Bom-Csrf-Token"] for r in fixture.calls if "/actions/" in r.path and r.method == "POST")


@pytest.mark.parametrize("decision_name", ["approve", "reject"])
def test_prepare_authorize_replay(fixture, decision_name):
    args = {"shortage_id": 7, "decision": decision_name, "reason": "请复核"}
    prepared = value(rpc(fixture, OPENMES, ("openmes_prepare_shortage_decision", args))[0])
    params = decision(fixture, prepared)
    assert not any(r.path.endswith(("approve", "reject")) for r in fixture.calls)
    tool = "gate_commit_pending_action"
    listing, forged, other, mutated, ok, replay = rpc(fixture, CROSS,
        ("gate_list_pending", {}), (tool, {**params, "confirmation_code": synthetic()}),
        (tool, {**params, "operator_user_id": "other"}), (tool, {**params, "shortage_id": 8}),
        (tool, params), (tool, params))
    assert value(listing)["actions"][0]["action_id"] == params["action_id"]
    assert params["confirmation_code"] not in str(listing)
    assert all(x["isError"] for x in [forged, other, mutated, replay])
    assert value(ok)["status"] == "COMMITTED" and value(ok)["card_updated"]
    writes = [r for r in fixture.calls if r.path.endswith(("approve", "reject"))]
    assert len(writes) == 1 and writes[0].path.endswith("/7/" + decision_name)
    assert UUID(writes[0].headers["Idempotency-Key"]).hex == params["action_id"]
    assert writes[0].body == ({"reason": "请复核"} if decision_name == "reject" else {})
    create, update = [r.body for r in fixture.calls if "/card/" in r.path]
    assert create["outTrackId"] == update["outTrackId"]
    delta = json.loads(update["a2uiMessages"][0])["updateComponents"]
    assert delta["components"][0]["theme"] == "green"


@pytest.mark.parametrize("kind", ["contract", "letter"])
def test_bom_two_phase_bound_preview(fixture, kind):
    tool, args, path = (
        ("bom_prepare_contract_confirmation", {"entity": ENTITY, "order_key": "KEY"}, "contract.confirm")
        if kind == "contract" else
        ("bom_prepare_compliance_letter", {"rows": [ROW], "supplier_id": "SUP-DEMO"}, "requisition_compliance.download"))
    prepared = value(rpc(fixture, BOM, (tool, args))[0])
    params = decision(fixture, prepared)
    assert not any(r.path.endswith((path, "batchSend")) for r in fixture.calls)
    committed = value(rpc(fixture, CROSS, ("gate_commit_pending_action",
                                         {**params, "fields": {"note": "已核对", "order_key": "OTHER"}}))[0])
    assert committed["status"] == "COMMITTED" and committed["result"]["filename"].endswith(".rtf")
    requests = [r for r in fixture.calls if "/actions/" in r.path]
    confirm, = [r for r in requests if r.path.endswith(path)]
    assert confirm.body["preview_sha256"] == fixture.sha
    if kind == "contract":
        assert [r.path.rsplit(".", 1)[-1] for r in requests] == ["generate_plan", "generate", "confirm", "download"]
        assert confirm.body["preview_id"] == fixture.preview_id
        assert confirm.body["order_key"] == requests[-1].body["order_key"] == "KEY"
    else:
        assert confirm.body["rows"] == [ROW] and confirm.body["supplier_id"] == "SUP-DEMO"
    assert sum(r.path.endswith("batchSend") for r in fixture.calls) == 1


def test_cancellation_and_card_types(fixture):
    results = rpc(fixture, CROSS, *(("dingtalk_send_interactive_card", {"card_type": t, "title": "核对"})
                                   for t in ("alert", "summary", "confirm_form", "approval")))
    assert all(value(r) for r in results)
    params = decision(fixture, value(results[-1]), "cancel")
    approve = decision(fixture, value(results[-1]))
    confused, cancel, replay = rpc(fixture, CROSS, ("gate_commit_pending_action", params),
                                   ("gate_cancel_pending_action", params),
                                   ("gate_commit_pending_action", approve))
    assert confused["isError"] and value(cancel)["status"] == "CANCELLED" and replay["isError"]
    assert not any("/actions/" in r.path for r in fixture.calls)


@pytest.mark.parametrize("failure", ["update", "business", "create"])
def test_uncertain_write_is_not_replayed(fixture, failure):
    fixture.fail.add({"update": "/v1.0/card/ai/instances/update", "business": "/api/v1/agent/shortages/7/approve",
                      "create": "/v1.0/card/ai/instances/createAndDeliver"}[failure])
    result, = rpc(fixture, OPENMES, ("openmes_prepare_shortage_decision", {"shortage_id": 7, "decision": "approve"}))
    gate = GateStore(fixture.db)
    if failure == "create":
        assert result["isError"] and not gate.list_pending()
        assert not any(r.path.endswith("approve") for r in fixture.calls)
        return
    params = decision(fixture, value(result))
    commit = ("gate_commit_pending_action", params)
    first, replay = rpc(fixture, CROSS, commit, commit)
    assert replay["isError"] and sum(r.path.endswith("approve") for r in fixture.calls) == 1
    if failure == "business":
        assert first["isError"] and gate.get(params["action_id"]).status == "FAILED"
    else:
        assert value(first)["status"] == "COMMITTED" and not value(first)["card_updated"]


def test_three_links_and_evidence(fixture):
    lifecycle, containment, qualified, reconciliation, serial = rpc(fixture, CROSS,
        ("cross_material_lifecycle", {"project_id": PROJECT, "material_code": MATERIAL, "push_card": True}),
        ("cross_quality_containment_impact", {"lot_number": "LOT-DEMO", "entity": ENTITY}),
        ("cross_quality_containment_impact", {"serial": SERIAL, "entity": ENTITY}),
        ("cross_delivery_reconcile", {"entity": ENTITY}),
        ("cross_delivery_reconcile", {"entity": ENTITY, "order_number": ORDER, "serial": SERIAL}))
    material = value(lifecycle)
    assert material["card_sent"] and material["scope"]["project_code"] == "PRJ"
    assert len(material["orders"]) == len(material["srm"]) == len(material["vouchers"]) == 1
    assert material["shortages"][0]["material_code"] == MATERIAL
    for result in (containment, qualified):
        impact = value(result)
        assert impact["where_used_3"]["data"]["units"][0]["serial_no"] == SERIAL
        assert impact["payables"] == [{"order_number": ORDER, "outstanding": "10"}]
    assert [r["status"] for r in value(reconciliation)["rows"]] == [
        "已查到入库批次", "已到厂待检滞留", "已发未收（待核实）"]
    assert len(value(serial)["rows"]) == 1 and value(serial)["serial"]["received_lot_ids"] == [3]
    assert not any(r.method != "GET" and "/actions/" in r.path for r in fixture.calls)


def test_partial_data_never_confirms_absence(fixture):
    fixture.fail.update({"/api/v1/material-lots", "/api/v1/actions/procurement.orders.srm_tracking"})
    delivery, single, invalid = rpc(fixture, CROSS, ("cross_delivery_reconcile", {"entity": ENTITY}),
                                    ("cross_material_lifecycle", {"project_id": PROJECT}),
                                    ("cross_quality_containment_impact", {}))
    assert value(delivery)["partial"] and value(delivery)["rows"][2]["status"] == "收货状态待核实"
    assert "srm" in value(single)["errors"] and "不可转发的上游详情" not in str(single)
    assert invalid["isError"]


def test_serial_binding_resolves_lot_and_scoped_entity(fixture):
    original = fixture.mes

    def serial_source(path):
        if path == "agent/trace/search":
            return {"type": "serial", "materials": [{"material": MATERIAL, "lot_number": "LOT-DEMO"}]}
        if path == "serial-units":
            return []
        return original(path)

    fixture.mes = serial_source
    result, = rpc(fixture, CROSS, ("cross_quality_containment_impact", {"serial": SERIAL}))
    impact = value(result)
    assert impact["material_codes"] == [MATERIAL] and impact["lot_ids"] == [3]
    assert impact["entity"] == ENTITY and impact["payables"][0]["order_number"] == ORDER
    lookup, = [r for r in fixture.calls if r.path.endswith("/material-lots")]
    assert lookup.query["lot_number"] == ["LOT-DEMO"]


def test_lost_file_receipt_after_confirmation_is_terminal(fixture):
    fixture.fail.add("/v1.0/robot/oToMessages/batchSend")
    prepared, = rpc(fixture, BOM, ("bom_prepare_contract_confirmation", {"entity": ENTITY, "order_key": "KEY"}))
    params = decision(fixture, value(prepared))
    commit = ("gate_commit_pending_action", params)
    first, replay = rpc(fixture, CROSS, commit, commit)
    assert first["isError"] and replay["isError"]
    assert GateStore(fixture.db).get(params["action_id"]).status == "FAILED"
    for path in ("contract.confirm", "contract.download", "batchSend"):
        assert sum(c.path.endswith(path) for c in fixture.calls) == 1


def test_payload_tampering_cannot_retarget_an_approval(fixture):
    import sqlite3

    prepared, = rpc(fixture, OPENMES, ("openmes_prepare_shortage_decision", {"shortage_id": 7, "decision": "approve"}))
    params = decision(fixture, value(prepared))
    payload = GateStore(fixture.db).get(params["action_id"]).payload
    payload["shortage_id"] = 8
    with sqlite3.connect(fixture.db) as db:
        db.execute("UPDATE pending_actions SET payload_json=?", (json.dumps(payload),))
    rejected, = rpc(fixture, CROSS, ("gate_commit_pending_action", params))
    assert rejected["isError"]
    assert not any(r.path.endswith("approve") for r in fixture.calls)


def test_receiving_lot_identity_is_required_to_link_pending_material(fixture):
    original = fixture.mes
    fixture.mes = lambda path: ([{"lot_number": "RCV-DEMO", "material": {"code": MATERIAL}, "status": "pending"}]
                                if path == "inspections" else original(path))
    args = {"entity": ENTITY, "delivery_no": "D2"}
    possible, exact = rpc(fixture, CROSS, ("cross_delivery_reconcile", args),
                          ("cross_delivery_reconcile", {**args, "lot_number": "RCV-DEMO"}))
    candidate, = value(possible)["rows"]
    assert candidate["status"] == "收货状态待核实" and candidate["possible_inspection_lots"] == ["RCV-DEMO"]
    linked, = value(exact)["rows"]
    assert linked["status"] == "已到厂待检滞留" and linked["inspection_link"] == "指定收料批号"
    assert any(c.path.endswith("inspections") and c.query.get("lot_number") == ["RCV-DEMO"] for c in fixture.calls)
