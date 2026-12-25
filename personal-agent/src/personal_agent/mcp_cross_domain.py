"""跨系统证据汇总和待办执行。采购止付只给出核查清单。"""

import hmac
from uuid import uuid4

from .dingtalk_a2ui import build_alert_card, build_approval_card, build_confirm_form_card, build_summary_card
from .mcp_framework import (
    BOOL, ID, OBJ, STR, MCPServer, Runtime, ToolError, array, choice, confirmation_digest, parallel,
)

runtime = Runtime()
server = MCPServer("cross-domain")


def _rows(part, key="rows"):
    if isinstance(part, dict):
        part = part.get("data", part)
    if isinstance(part, dict):
        part = part.get(key, [])
    return part if isinstance(part, list) else []


def _material(row):
    material = row.get("material")
    return row.get("material_code") or (material.get("code") if isinstance(material, dict) else material)


def _orders(data, codes, project=None):
    matches = []
    for entry in _rows(data, "orders"):
        head = entry.get("order", entry)
        lines = [line for line in entry.get("order_lines", [entry])
                 if (not codes or _material(line) in codes)
                 and (not project or line.get("project_code") == project)]
        if lines:
            matches.append({"order": head, "lines": lines})
    return matches


def _push(result, title, reference, counts):
    # 失败分支不输出伪零值。
    summary = [f"{label}　{value}" for label, value in counts if value is not None]
    if result.get("errors"):
        summary.append("部分来源不可用，请核对明细")
    card = build_summary_card(uuid4().hex, title, "跨系统核查", reference, [{"lines": summary}])
    runtime.ding.send_a2ui_card(runtime.owner, card, title, "FINISH")
    runtime.gate.record_audit("SUMMARY_SENT", runtime.owner, reference, {"title": title})
    result["card_sent"] = True


def _project(project_id, project_code, entity):
    if entity and project_id and project_code:
        return project_id, project_code, entity, {}
    catalog = parallel(allow_empty=True, projects=runtime.bom.list_projects)
    projects = [s["project"] for s in catalog.get("projects", {}).get("sources", []) if
                (not project_id or s["project"]["id"] == project_id)
                and (not project_code or project_code in s["project"].get("code", "").split("、"))
                and (not entity or entity == s["project"].get("entity"))]
    if len(projects) == 1:
        project = projects[0]
        code = project.get("code") or ""
        return (project["id"], project_code or (code if code and "、" not in code else None),
                project.get("entity") or entity, {})
    entities = {p["entity"] for p in projects if p.get("entity")}
    if len(entities) == 1:
        entity = entities.pop()
    errors = catalog.get("errors", {})
    if not entity:
        errors["scope"] = "无法唯一确定采购主体，请补充主体"
    return project_id, project_code, entity, errors


@server.tool("cross_material_lifecycle", "按项目与物料核对漏单、采购、在途、余料、待检及发料缺口，可推送摘要",
             project_id=STR, project_code=STR, entity=STR, material_code=STR, warehouse_id=ID, push_card=BOOL)
def lifecycle(project_id=None, project_code=None, entity=None, material_code=None, warehouse_id=None, push_card=False):
    if not (project_id or project_code or material_code):
        raise ToolError("请提供项目编号、项目编码或物料编码")
    bom, mes = runtime.bom, runtime.mes
    project_id, project_code, entity, errors = _project(project_id, project_code, entity)
    ref = project_code or project_id
    result = parallel(
        comparison=(lambda: bom.get_comparison(project_id, material=material_code)) if project_id else None,
        coverage=(lambda: bom.get_coverage(project_id, order_query=material_code,
                                            order_project_code=project_code)) if project_id else None,
        arrivals=(lambda: bom.get_delivery_arrivals(project_id)) if project_id else None,
        orders=(lambda: bom.get_orders_view(entity)) if entity else None,
        srm=(lambda: bom.get_srm_tracking(entity)) if entity else None,
        lineside=lambda: mes.get_lineside_summary(ref, warehouse_id=warehouse_id, q=material_code),
        inspections=lambda: mes.list_inspections(status="pending", limit=200),
        vouchers=lambda: mes.list_vouchers(q=material_code or ref, per_page=100),
        shortages=lambda: mes.list_pending_shortages(per_page=100),
    )
    result["scope"] = {"project_id": project_id, "project_code": project_code, "material_code": material_code,
                       "entity": entity}
    if errors:
        result.setdefault("errors", {}).update(errors)
    if "orders" in result:
        result["orders"] = _orders(result["orders"], {material_code} if material_code else set(), project_code)
    numbers = {o["order"]["order_number"] for o in result.get("orders", [])}
    for key in ("srm", "inspections", "shortages"):
        if key in result:
            result[key] = [r for r in _rows(result[key])
                           if (not material_code or _material(r) == material_code)
                           and (key != "srm" or not project_code or r.get("order_number") in numbers)]
    if "vouchers" in result:
        result["vouchers"] = [v for v in _rows(result["vouchers"], "vouchers")
                              if not project_code or (v.get("work_order") or {}).get("erp_project_no") == project_code]
    if "arrivals" in result and material_code:
        result["arrivals"] = [r for r in _rows(result["arrivals"], "lines") if _material(r) == material_code]
    result["scope_note"] = "待检取最近 200 条，欠料与发料单取前 100 条。待检和欠料按物料核查，可能涉及其他项目。"
    if push_card:
        _push(result, "物料供应与生产进度", material_code or ref, [
            (label, len(result[key]) if key in result else None)
            for label, key in (("采购订单", "orders"), ("在途跟踪行", "srm"), ("待检", "inspections"),
                               ("发料单", "vouchers"), ("待审批欠料", "shortages"))])
    return result


@server.tool("cross_quality_containment_impact", "按批次或序列号追溯装机去向，按物料和采购订单筛出应付复核项，不执行止付",
             lot_id=ID, lot_number=STR, serial=STR, entity=STR, material_code=STR, push_card=BOOL)
def containment(lot_id=None, lot_number=None, serial=None, entity=None, material_code=None, push_card=False):
    if not (lot_id or lot_number or serial):
        raise ToolError("请指定批次编号、批号或序列号")
    mes, bom = runtime.mes, runtime.bom
    source = parallel(
        lot=(lambda: mes.get_material_lot(lot_id)) if lot_id else None,
        trace=(lambda: mes.trace_search(lot_number or serial, "lot" if lot_number else "serial"))
        if lot_number or serial else None,
        serial_units=(lambda: mes.list_serial_units(serial_no=serial)) if serial else None,
    )
    trace = source.get("trace", {}).get("data", {})
    lot = source.get("lot", {}).get("data") or trace.get("lot") or {}
    if lot_number and lot.get("lot_number") not in (None, lot_number):
        raise ToolError("批次编号与批号不一致")
    lot_number = lot_number or lot.get("lot_number")
    bindings = trace.get("materials") or trace.get("bindings") or []
    if material_code:
        bindings = [r for r in bindings if _material(r) == material_code]
    lot_ids = {i for i in [lot_id, lot.get("id")] if i}
    if not lot_ids:
        lot_ids = {r.get("lot_id") or r.get("material_lot_id") for r in bindings}
        lot_ids.update((r.get("extra_data") or {}).get("received_lot_id") for r in _rows(source.get("serial_units")))
        lot_ids.discard(None)
        # 整机履历中的零件绑定只有批号，单独按批号精确查询后再追溯。
        numbers = {r["lot_number"] for r in bindings if r.get("lot_number")
                   and not (r.get("lot_id") or r.get("material_lot_id"))}
        if len(numbers) > 10:
            raise ToolError("涉及批号较多，请提供物料或批次缩小范围")
        if numbers:
            resolved = parallel(allow_empty=True, **{
                f"lookup_{i}": lambda n=n: mes.list_material_lots(lot_number=n, per_page=100)
                for i, n in enumerate(sorted(numbers))})
            for group in resolved.values():
                for row in _rows(group):
                    if row.get("lot_number") in numbers and (not material_code or _material(row) == material_code):
                        lot_ids.add(row["id"])
            if resolved.get("errors"):
                source.setdefault("errors", {}).update(resolved["errors"])
    if len(lot_ids) > 10:
        raise ToolError("序列号涉及多个批次，请指定物料或批次缩小范围")
    codes = {_material(row) for row in [lot, *bindings] if _material(row)}
    if material_code and codes and material_code not in codes:
        raise ToolError("物料与所选批次不符")
    if material_code:
        codes = {material_code}
    jobs = {}
    for key in sorted(lot_ids):
        jobs[f"forward_{key}"] = lambda i=key: mes.lot_genealogy_forward(i)
        jobs[f"backward_{key}"] = lambda i=key: mes.lot_genealogy_backward(i)
        jobs[f"where_used_{key}"] = lambda i=key: mes.lot_where_used(i)
        if not codes:
            jobs[f"material_{key}"] = lambda i=key: mes.get_material_lot(i)
    if lot_number:
        jobs["hold_impact"] = lambda: mes.get_lot_hold_impact(lot_number)
    if not entity:
        _, _, entity, errors = _project(None, None, None)
        if errors:
            source.setdefault("errors", {}).update(errors)
    if entity:
        jobs.update(orders=lambda: bom.get_orders_view(entity), payables=lambda: bom.get_received_payables(entity))
    result = parallel(allow_empty=True, **jobs)
    if source.get("errors"):
        result.setdefault("errors", {}).update(source.pop("errors"))
    for key in lot_ids:
        code = _material(result.get(f"material_{key}", {}).get("data", {}))
        if code:
            codes.add(code)
    if "orders" in result:
        result["orders"] = _orders(result["orders"], codes) if codes else []
    numbers = {x["order"]["order_number"] for x in result.get("orders", [])}
    if "payables" in result:
        result["payables"] = [p for p in _rows(result["payables"]) if p.get("order_number") in numbers]
    result.update(source=source, entity=entity, material_codes=sorted(codes), lot_ids=sorted(lot_ids),
                  advice="同物料订单仅供核实供应批次、未付节点和索赔依据，未执行止付。")
    if not entity or not codes or not numbers:
        result["reconciliation_note"] = "缺少采购主体、物料或对应订单，无法确认应付关联。"
    if push_card:
        _push(result, "质量影响与止付复核", lot_number or serial or str(lot_id),
              [("涉及批次", len(lot_ids)), ("候选订单", len(numbers) if "orders" in result else None),
               ("应付复核行", len(result["payables"]) if "payables" in result and numbers else None)])
    return result


def _shipments(entity, order_number):
    bom = runtime.bom
    if order_number:
        numbers, more = [order_number], False
    else:
        queue = bom.get_supplier_portal_queue(entity, kind="shipments")
        numbers = [r["number"] for r in queue["rows"]]
        more = queue.get("has_more", False)
    details = parallel(**{f"order_{i}": lambda number=n: bom.get_supplier_portal_overview(entity, number)
                          for i, n in enumerate(numbers)})
    shipments = []
    for i, number in enumerate(numbers):
        if f"order_{i}" not in details:
            continue
        data = details[f"order_{i}"]
        for shipment in data.get("shipments", []):
            codes = [r["sn_code"] for r in data.get("sn_records", [])
                     if r.get("shipment_number") == shipment["number"] and r.get("status") != "scrapped"]
            shipments.append({"order_number": number, "delivery_no": shipment["number"],
                              "settled": bool(shipment.get("settled_at")),
                              "materials": sorted({r["material_code"] for r in shipment.get("declaration", [])
                                                   if r.get("material_code")}), "sn_codes": codes})
    return {"rows": shipments, "partial": more or bool(details.get("errors")), "errors": details.get("errors", {})}


def _receipt_lots():
    lots = []
    for page in range(1, 11):
        part = runtime.mes.list_material_lots(page=page, per_page=100)
        lots.extend(part["data"])
        if page >= part.get("meta", {}).get("last_page", 1):
            return {"rows": lots, "partial": False}
    return {"rows": lots, "partial": True}


@server.tool("cross_delivery_reconcile", "按采购订单、送货单或 SN 核对收料。已知送货单对应的收料批号时可提供 lot_number",
             ["entity"], entity=STR, order_number=STR, delivery_no=STR, serial=STR, material_code=STR,
             lot_number=STR, push_card=BOOL)
def reconcile(entity, order_number=None, delivery_no=None, serial=None, material_code=None, lot_number=None,
              push_card=False):
    if lot_number and not delivery_no:
        raise ToolError("按收料批号核对时，请同时指定对应的送货单号")
    mes, bom = runtime.mes, runtime.bom
    data = parallel(
        portal=lambda: _shipments(entity, order_number), srm=lambda: bom.get_srm_tracking(entity),
        lots=_receipt_lots, inspections=lambda: mes.list_inspections(status="pending", limit=200,
                                                                    lot_number=lot_number),
        vouchers=lambda: mes.list_vouchers(q=material_code or delivery_no or order_number or serial, per_page=100),
        units=(lambda: mes.list_serial_units(serial_no=serial)) if serial else None,
    )
    rows = []
    portal = data.get("portal", {})
    lots = data.get("lots", {})
    inspections = _rows(data.get("inspections"))
    observed = {(r.get("extra_data") or {}).get("received_lot_id") for r in _rows(data.get("units"))}
    observed.discard(None)
    for shipment in portal.get("rows", []):
        number, codes = shipment["delivery_no"], shipment["materials"]
        if ((delivery_no and delivery_no != number) or (material_code and material_code not in codes)
                or (serial and serial not in shipment["sn_codes"])):
            continue
        matches = [r for r in lots.get("rows", []) if r.get("supplier_reference") == number
                   and (not codes or _material(r) in codes) and (not material_code or _material(r) == material_code)]
        pending = [i for i in inspections if ((i.get("delivery_no") or i.get("supplier_reference")) == number
                   or (lot_number and i.get("lot_number") == lot_number and not i.get("delivery_no")
                       and not i.get("supplier_reference")))
                   and (not codes or _material(i) in codes) and (not material_code or _material(i) == material_code)]
        possible = [i["lot_number"] for i in inspections if _material(i) in codes and i.get("lot_number")
                    and not (i.get("delivery_no") or i.get("supplier_reference")) and i not in pending]
        if pending:
            status = "已到厂待检滞留"
        elif matches:
            status = "已查到入库批次"
            if serial and not any(r.get("id") in observed for r in matches):
                status = "送货单已入库，SN 待核实"
        elif (shipment["settled"] or possible or lots.get("partial") or "lots" not in data
              or "inspections" not in data or observed or len(inspections) >= 200 or lot_number):
            status = "收货状态待核实"
        else:
            status = "已发未收（待核实）"
        rows.append({**shipment, "status": status, "received_lots": [r["lot_number"] for r in matches],
                     "pending_inspections": pending, "possible_inspection_lots": possible,
                     "inspection_link": "指定收料批号" if lot_number else "送货单号"})
    numbers = {r["order_number"] for r in rows}
    result = {"rows": rows, "errors": {**data.get("errors", {}), **portal.get("errors", {})},
              "partial": bool(data.get("errors") or portal.get("partial") or lots.get("partial")
                              or len(inspections) >= 200),
              "srm": [r for r in _rows(data.get("srm")) if r.get("order_number") in numbers
                      and (not material_code or _material(r) == material_code)],
              "vouchers": _rows(data.get("vouchers"), "vouchers"),
              "scope_note": "未指定订单时取门户首批申报。入库按送货单号匹配最近 1000 个批次，待检取最近 200 条。"
                            "同物料待检和发料单仅供核实，未查到入库批次不能证明货物未到厂。"}
    if serial:
        result["serial"] = {"sn": serial, "received_lot_ids": sorted(observed)}
    if push_card:
        _push(result, "送货单与入库核对", delivery_no or order_number or serial or entity,
              [("匹配送货单", len(rows) if "portal" in data else None),
               ("待核实或待检", sum(r["status"] != "已查到入库批次" for r in rows) if rows else None)])
    return result


@server.tool("dingtalk_send_interactive_card", "向本人发送预警、摘要、表单或审批卡。通用互动仅记录反馈，无业务写权限",
             ["card_type", "title"], card_type=choice("alert", "summary", "confirm_form", "approval"),
             title=STR, subtitle=STR, tag_text=STR, tag_theme=STR, severity=STR, bullets=array(STR), action_hint=STR,
             sections=array(OBJ), metrics=OBJ, highlights=array(STR), fields=array(OBJ))
def send_card(card_type, title, subtitle="", tag_text="摘要", tag_theme="blue", severity="warning",
              bullets=None, action_hint="", sections=None, metrics=None, highlights=None, fields=None):
    surface = uuid4().hex
    if card_type == "alert":
        messages = build_alert_card(surface, title, severity, subtitle, bullets or [], action_hint)
    elif card_type == "summary":
        messages = build_summary_card(surface, title, tag_text, subtitle, sections or [])
    else:
        def build(sid, key):
            if card_type == "confirm_form":
                return build_confirm_form_card(sid, title, subtitle, metrics or {}, fields or [], key, "提交反馈")
            return build_approval_card(sid, title, tag_text, tag_theme, subtitle,
                                       metrics or {}, highlights or [], key, "确认已阅")
        return runtime.prepare("dingtalk.acknowledge", title, {"card_type": card_type}, title, build)
    receipt = runtime.ding.send_a2ui_card(runtime.owner, messages, title, "FINISH")
    runtime.gate.record_audit("CARD_SENT", runtime.owner, surface, {"type": card_type})
    return {"out_track_id": receipt["outTrackId"], "surface_id": surface}


@server.tool("gate_list_pending", "仅列出当前配置确认人的待办摘要，不包含确认码或业务载荷")
def list_pending():
    return {"actions": [{"action_id": a.action_id, "action_type": a.action_type, "target_ref": a.target_ref,
                         "status": a.status, "expires_at": a.expires_at}
                        for a in runtime.gate.list_pending(runtime.owner)]}


def _authenticate(action_id, operator_user_id, confirmation_code, decision):
    gate = runtime.gate
    action = gate.get(action_id)
    if action and runtime.owner == operator_user_id == action.expected_user_id:
        payload = action.payload
        proofs = payload.pop("_proof", {})
        digest = confirmation_digest(confirmation_code, action_id, action.action_type, operator_user_id,
                                     action.target_ref, payload)
        if hmac.compare_digest(proofs.get(decision, ""), digest):
            return
    gate.record_audit("DENIED", operator_user_id, action_id, {"reason": "确认人、决定或确认码不符"})
    raise ToolError("待办不存在或确认人、决定、确认码不符")


def _execute(action, fields):
    kind, params = action.action_type, action.payload
    params.pop("_proof")
    if kind == "dingtalk.acknowledge":
        runtime.gate.record_audit("FORM_CONFIRMED", runtime.owner, action.action_id, {"fields": fields})
        return {"message": "已记录反馈"}
    if kind == "openmes.approve_shortage":
        return runtime.mes.approve_shortage(params["shortage_id"], operation_id=action.action_id)
    if kind == "openmes.reject_shortage":
        return runtime.mes.reject_shortage(params["shortage_id"], params["reason"], operation_id=action.action_id)
    if params.get("preview_sha256") != action.preview_sha256:
        raise ToolError("预览校验值不符")
    if kind == "bom.confirm_contract":
        confirmed = runtime.bom.confirm_contract(**params)
        generation_id = confirmed["generation_id"]
        runtime.gate.record_audit("CONTRACT_CONFIRMED", runtime.owner, action.action_id,
                                  {"generation_id": generation_id})
        file = runtime.bom.export_contract_file(params["entity"], generation_id, order_key=params["order_key"])
    elif kind == "bom.download_compliance_letter":
        file = runtime.bom.download_compliance_letter(**params)
    else:
        raise ToolError("不支持此待办类型")
    return runtime.send_file(file, target=action.action_id)


DECISION = ["action_id", "operator_user_id", "confirmation_code"]


@server.tool("gate_commit_pending_action", "仅在本人明确确认后提交。confirmation_code 取自确认事件或本人回复的确认口令，操作人取自可信事件",
             DECISION, action_id=STR, operator_user_id=STR, confirmation_code=STR, note=STR, fields=OBJ)
def commit(action_id, operator_user_id, confirmation_code, note="", fields=None):
    _authenticate(action_id, operator_user_id, confirmation_code, "confirm")
    gate = runtime.gate
    fields = fields or {}
    ok, message, action = gate.claim_for_commit(action_id, operator_user_id, note or str(fields.get("note") or ""))
    if not ok:
        raise ToolError(message)
    try:
        result = _execute(action, fields)
    except Exception as exc:
        # 远端可能已经落单，即使投递或响应失败也不能重放。
        gate.mark_failed(action_id, type(exc).__name__)
        runtime.refresh(action, "需核实", "red", "执行或投递未确认，请人工核实，切勿重复提交")
        raise ToolError("执行或投递未确认，请核对上游记录和钉钉回执，勿重复提交") from None
    gate.mark_committed(action_id)
    updated = runtime.refresh(action, "已完成", "green", "操作已完成，无需重复确认")
    return {"status": "COMMITTED", "action_id": action_id, "result": result, "card_updated": updated}


@server.tool("gate_cancel_pending_action", "取消本人钉钉卡片对应的待办，保留审计记录",
             DECISION, action_id=STR, operator_user_id=STR, confirmation_code=STR, note=STR)
def cancel(action_id, operator_user_id, confirmation_code, note=""):
    _authenticate(action_id, operator_user_id, confirmation_code, "cancel")
    ok, message, action = runtime.gate.cancel(action_id, operator_user_id, note)
    if not ok:
        raise ToolError(message)
    updated = runtime.refresh(action, "已取消", "gray", "此待办已关闭")
    return {"status": "CANCELLED", "action_id": action_id, "card_updated": updated}


if __name__ == "__main__":
    server.run()
