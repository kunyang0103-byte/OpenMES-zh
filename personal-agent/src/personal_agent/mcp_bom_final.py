"""采购、财务和研发工具。确认合同与合规函的执行入口仅在跨域服务。"""

from .dingtalk_a2ui import build_confirm_form_card
from .mcp_framework import BOOL, OBJ, STR, MCPServer, Runtime, ToolError, array, choice, parallel

server = MCPServer("bom-final")
runtime = Runtime()


@server.tool("bom_projects_and_coverage", "列出授权项目，指定项目可查覆盖、漏单对照和看板",
             project_id=STR, material_code=STR)
def projects(project_id=None, material_code=None):
    bom = runtime.bom
    if not project_id:
        return bom.list_projects()
    return parallel(projects=bom.list_projects, coverage=lambda: bom.get_coverage(project_id, order_query=material_code),
                    comparison=lambda: bom.get_comparison(project_id, material=material_code),
                    dashboard=lambda: bom.get_dashboard(project_id))


@server.tool("bom_inbox_and_shortages", "查询个人采购待办、项目工作队列及未下单物料", project_id=STR)
def inbox(project_id=None):
    bom = runtime.bom
    return parallel(mine=bom.get_inbox_mine,
                    work_queue=(lambda: bom.get_inbox_work_queue(project_id)) if project_id else None,
                    shortages=(lambda: bom.get_comparison(project_id, status="not_ordered")) if project_id else None)


@server.tool("bom_orders_and_srm", "查询订单及 SRM，指定项目查到货，指定订单查价格历史",
             ["entity"], entity=STR, order_number=STR, project_id=STR)
def orders(entity, order_number=None, project_id=None):
    bom = runtime.bom
    return parallel(orders=lambda: bom.get_orders_view(entity, order_number=order_number),
                    srm=lambda: bom.get_srm_tracking(entity),
                    arrivals=(lambda: bom.get_delivery_arrivals(project_id)) if project_id else None,
                    history=(lambda: bom.get_order_price_history(entity, order_number)) if order_number else None)


@server.tool("bom_cost_down_and_prices", "查询降本权限范围、统计与目标价", entity=STR,
             group_by=choice("project", "none", "buyer", "supplier", "material"),
             period_mode=choice("month", "quarter"), match_mode=choice("effective_date", "latest"))
def prices(entity=None, **params):
    bom = runtime.bom
    return parallel(scope=bom.get_cost_down_scope, prices=lambda: bom.list_target_prices(entities=entity),
                    overview=(lambda: bom.get_cost_down_overview(entity, **params)) if entity else None)


@server.tool("bom_budget_and_invoices", "查询月度预算、每日应付、已入库未付款与缺票明细",
             ["entity"], entity=STR, project_id=STR, date_from=STR, date_to=STR)
def budget(entity, project_id=None, date_from=None, date_to=None):
    bom = runtime.bom
    return parallel(monthly=lambda: bom.get_budget_monthly(entity, project_id=project_id),
                    daily=lambda: bom.get_budget_daily(entity, date_from=date_from, date_to=date_to),
                    payables=lambda: bom.get_received_payables(entity, project_id=project_id),
                    overview=lambda: bom.get_invoice_overview(entity, project_id=project_id),
                    invoices=lambda: bom.list_invoices(entity, project_id=project_id))


@server.tool("bom_supplier_portal_and_sync", "查询供应商协同、采集进度及同步记录，指定订单查送货申报",
             ["entity"], entity=STR, order_number=STR)
def portal(entity, order_number=None):
    bom = runtime.bom
    return parallel(queue=lambda: bom.get_supplier_portal_queue(entity, q=order_number),
                    overview=(lambda: bom.get_supplier_portal_overview(entity, order_number)) if order_number else None,
                    sync=lambda: bom.get_sync_history(entity), collection=bom.get_collection_status)


@server.tool("bom_rd_tc_progress_and_diff", "查询研发需求与 TC BOM，提供舱型编号后比较快照",
             ["project_id"], project_id=STR, cabin_id=STR)
def rd(project_id, cabin_id=None):
    bom = runtime.bom
    return parallel(progress=lambda: bom.get_rd_demand_progress(project_id),
                    overview=lambda: bom.get_tc_bom_overview(project_id),
                    diff=(lambda: bom.get_tc_bom_diff(project_id, cabin_id)) if cabin_id else None)


@server.tool("bom_parse_supplier_quote", "解析报价文本，不保存报价", ["project_id", "material_key", "text"],
             project_id=STR, material_key=STR, text=STR, material_source=choice("structure", "workbook"),
             unit=STR, material_name=STR)
def parse_quote(**params):
    return runtime.bom.parse_quote(**params)


@server.tool("bom_send_sn_label_pdf", "下载所选 SN 的矢量标签 PDF 并发至本人钉钉",
             ["sn_codes"], sn_codes=array(STR))
def sn_labels(sn_codes):
    return runtime.send_file(runtime.bom.export_sn_label_pdf(sn_codes), target="supplier_sn")


@server.tool("bom_send_delivery_note_xlsx", "生成带条码送货单并发至本人钉钉。明细需订单号、行号、分配号及数量",
             ["entity", "batch_id", "rules_version", "title", "supplier_code", "shipment_date", "lines"],
             entity=STR, batch_id=STR, srm_batch_id=STR, rules_version=STR, title=STR, title_confirmed=BOOL,
             delivery_person=STR, recipient_phone=STR, number=STR, supplier_code=STR, shipment_date=STR,
             quality_documents=choice("是", "否"), lines=array(OBJ, 200))
def delivery(**params):
    # 导出动作在无单号时自行取号，避免无效明细占用单号。
    return runtime.send_file(runtime.bom.export_delivery_note_xlsx(**params), target=params["batch_id"])


def _confirm_form(surface, key, title, metrics, fields):
    return build_confirm_form_card(
        surface, title, "仅发送到本人钉钉。业务字段如需修改，请取消后重新预览。",
        metrics, [*fields, {"key": "note", "label": "确认备注（选填）"}], key, "确认并获取文件")


@server.tool("bom_prepare_contract_confirmation", "按订单生成合同预览，待本人核对后确认并获取 RTF。需 ERP 核验时传入已完成的核验编号",
             ["entity", "order_key"], entity=STR, order_key=STR, choices=OBJ, refresh_request_id=STR)
def prepare_contract(entity, order_key, choices=None, refresh_request_id=None):
    bom = runtime.bom
    plan = bom.plan_contract_generation(entity, order_key, choices)
    if plan.get("supported") is False or plan.get("blocking_notice"):
        raise ToolError("制单存在阻断项，请先在采购系统核对")
    preview = bom.generate_contract(entity, order_key, choices, refresh_request_id)
    if preview.get("blocking_notice"):
        raise ToolError("合同预览存在阻断项，请核对后重新生成")
    payload = {"entity": entity, "order_key": order_key, "preview_id": preview["preview_id"],
               "preview_sha256": preview["preview_sha256"]}
    # 以实际生成的预览为准，避免将计划阶段的旧值展示为本次确认依据。
    useful = {"order_number", "buyer_name", "seller_name", "total_incl", "payment_sentence", "sign_date"}
    fields = [{"key": f["name"], "label": f["label"], "value": f["value"], "readonly": True}
              for f in preview.get("fields", plan.get("fields", [])) if f.get("name") in useful]
    metrics = {"主体": entity, "订单": order_key, "待核对项": len(preview.get("pending", [])),
               "预览摘要": preview["preview_sha256"][:12]}
    if preview.get("warnings"):
        metrics["提醒"] = preview["warnings"][0]
    title = "请确认采购合同"
    return runtime.prepare("bom.confirm_contract", order_key, payload, title,
                           lambda surface, key: _confirm_form(surface, key, title, metrics, fields))


REF = ["project_id", "batch_id", "project_code", "req_number", "line_number"]
ROW = {"type": "object", "required": REF, "properties": {k: STR for k in REF}, "additionalProperties": False}


@server.tool("bom_prepare_compliance_letter", "预览已选请购行的供应商合规函，待确认后获取 RTF",
             ["rows", "supplier_id"], rows=array(ROW, 1000), supplier_id=STR)
def prepare_letter(rows, supplier_id):
    preview = runtime.bom.preview_compliance_letter(rows, supplier_id)
    payload = {"rows": rows, "supplier_id": supplier_id, "preview_sha256": preview["preview_sha256"]}
    name = preview.get("supplier", {}).get("name") or supplier_id
    metrics = {"请购行": len(rows), "物料": len(preview.get("materials", [])),
               "首张请购单": rows[0]["req_number"], "预览摘要": preview["preview_sha256"][:12]}
    fields = [{"key": "supplier", "label": "供应商", "value": name, "readonly": True}]
    title = "请确认供应商合规函"
    return runtime.prepare("bom.download_compliance_letter", supplier_id, payload, title,
                           lambda surface, key: _confirm_form(surface, key, title, metrics, fields))


if __name__ == "__main__":
    server.run()
