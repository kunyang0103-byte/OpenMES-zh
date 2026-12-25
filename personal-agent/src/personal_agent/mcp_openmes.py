"""OpenMES 只读、PDF 直发及欠料审批准备。"""

from .dingtalk_a2ui import build_approval_card
from .mcp_framework import BOOL, ID, OBJ, PAGE, STR, MCPServer, Runtime, ToolError, array, choice, parallel

server = MCPServer("openmes")
runtime = Runtime()


@server.tool("openmes_work_orders", "查询工单、工单详情或排程看板", wo_id=ID, search=STR,
             status=STR, line_id=ID, schedule=BOOL, **PAGE)
def work_orders(wo_id=None, schedule=False, **params):
    mes = runtime.mes
    if wo_id:
        return mes.get_work_order(wo_id)
    if schedule:
        return mes.get_schedule_board(**params)
    return mes.list_work_orders(**{"per_page": 20, **params})


@server.tool("openmes_order_readiness", "查询工单齐套情况和缺口", ["wo_id"], wo_id=ID)
def readiness(wo_id):
    return runtime.mes.get_order_readiness(wo_id)


@server.tool("openmes_pending_shortages", "查询当前账号可审批的欠料申请", **PAGE)
def shortages(**params):
    return runtime.mes.list_pending_shortages(**params)


@server.tool("openmes_lineside_summary", "查询线边仓目录、项目余料汇总或指定仓库存量",
             view=choice("summary", "warehouses", "balances"), project_ref=STR, warehouse_id=ID,
             line_id=ID, q=STR, **PAGE)
def lineside(view="summary", **params):
    mes = runtime.mes
    if view == "warehouses":
        return mes.list_lineside_warehouses()
    if view == "balances":
        if not (params.get("warehouse_id") or params.get("line_id")):
            raise ToolError("查询库存明细需要仓库编号或产线编号")
        return mes.get_lineside_balances(**params)
    return mes.get_lineside_summary(**{k: v for k, v in params.items() if k not in PAGE})


@server.tool("openmes_vouchers", "查询发料单或明细", voucher_id=ID, work_order_id=ID, status=STR, q=STR, **PAGE)
def vouchers(voucher_id=None, **params):
    return runtime.mes.get_voucher(voucher_id) if voucher_id else runtime.mes.list_vouchers(**params)


@server.tool("openmes_quality_overview", "汇总质量、冻结、来料检验和异常。可按批号查冻结影响",
             date_from=STR, date_to=STR, line_id=ID, lot_number=STR, inspection_filters=OBJ, issue_filters=OBJ)
def quality(date_from=None, date_to=None, line_id=None, lot_number=None, inspection_filters=None, issue_filters=None):
    mes = runtime.mes
    return parallel(summary=mes.get_quality_summary, holds=mes.get_quality_holds,
                    analytics=lambda: mes.get_quality_analytics(date_from, date_to, line_id),
                    inspections=lambda: mes.list_inspections(**(inspection_filters or {})),
                    statistics=mes.get_inspection_stats, issues=lambda: mes.list_issues(**(issue_filters or {})),
                    impact=(lambda: mes.get_lot_hold_impact(lot_number)) if lot_number else None)


@server.tool("openmes_ipqc_queue", "查询巡检队列", status=STR, q=STR)
def ipqc(**params):
    return runtime.mes.get_ipqc_queue(**params)


@server.tool("openmes_bad_parts", "查询不良件", status=STR, q=STR)
def bad_parts(**params):
    return runtime.mes.list_bad_parts(**params)


@server.tool("openmes_trace_search", "按序列号、工单或批号追溯，也可查序列单元详情",
             q=STR, trace_type=STR, unit_id=ID, units=BOOL)
def trace(q=None, trace_type=None, unit_id=None, units=False):
    if unit_id:
        return runtime.mes.get_serial_unit(unit_id)
    if units:
        return runtime.mes.list_serial_units(search=q)
    if not q:
        raise ToolError("请指定追溯关键词")
    return runtime.mes.trace_search(q, trace_type)


@server.tool("openmes_lot_genealogy", "查询批次正反向谱系和装机去向", ["lot_id"], lot_id=ID)
def genealogy(lot_id):
    mes = runtime.mes
    return parallel(forward=lambda: mes.lot_genealogy_forward(lot_id),
                    backward=lambda: mes.lot_genealogy_backward(lot_id),
                    where_used=lambda: mes.lot_where_used(lot_id))


@server.tool("openmes_oee_downtime", "按产线和日期查询设备效率及停机", line_id=ID, date_from=STR, date_to=STR)
def efficiency(**params):
    mes = runtime.mes
    return parallel(oee=lambda: mes.get_oee(**params), downtimes=lambda: mes.list_downtimes(**params))


@server.tool("openmes_alerts_and_calibration", "汇总系统预警、数量及校准提醒", alert_type=STR)
def alerts(alert_type="all"):
    mes = runtime.mes
    return parallel(alerts=lambda: mes.get_alerts(alert_type), counts=mes.get_alert_counts,
                    calibration=mes.get_calibration_alerts)


@server.tool("openmes_team_day", "查询指定日期的班组工作", ["date_str"], date_str=STR)
def team_day(date_str):
    return runtime.mes.get_team_day(date_str)


@server.tool("openmes_send_factory_test_report_pdf", "下载出厂检测报告 PDF 并发至本人钉钉", ["serial"], serial=STR)
def send_report(serial):
    raw = runtime.mes.download_factory_test_report_pdf(serial)
    return runtime.send_file(("出厂检测报告.pdf", "application/pdf", raw), target=serial)


@server.tool("openmes_send_voucher_pdf", "将出库单或备料清单 PDF 发至本人钉钉", ["voucher_id"],
             voucher_id=ID, kind=choice("outbound", "prep"), transfer_ids=array(ID))
def send_voucher(voucher_id, kind="outbound", transfer_ids=None):
    if kind == "prep":
        if transfer_ids:
            raise ToolError("备料清单不支持指定出库批次")
        label, raw = "备料清单", runtime.mes.download_voucher_prep_list(voucher_id)
    else:
        label, raw = "出库单", runtime.mes.download_voucher_outbound_pdf(voucher_id, transfer_ids)
    return runtime.send_file((f"{label}-{voucher_id}.pdf", "application/pdf", raw), target=str(voucher_id))


def _find_shortage(shortage_id):
    page = 1
    while True:
        result = runtime.mes.list_pending_shortages(page, 100)
        for row in result["data"]:
            if row["id"] == shortage_id:
                return row
        if page >= result.get("meta", {}).get("last_page", 1):
            raise ToolError("该申请不在可审批的待办中")
        page += 1


@server.tool("openmes_prepare_shortage_decision", "仅发起欠料审批确认。驳回需填写原因，确认后才提交",
             ["shortage_id", "decision"], shortage_id=ID, decision=choice("approve", "reject"), reason=STR)
def prepare_shortage(shortage_id, decision, reason=""):
    reject = decision == "reject"
    if reject and not reason.strip():
        raise ToolError("驳回时必须填写原因")
    row = _find_shortage(shortage_id)
    verb = "驳回" if reject else "批准"
    title = f"待确认{verb}欠料申请 {shortage_id}"
    metrics = {"工单": row.get("order_no"), "物料": row.get("material_code"),
               "缺口": row.get("qty_short"), "序列号": row.get("unit_label")}
    highlights = [f"申请原因　{row['reason']}"] if row.get("reason") else []
    if reject:
        highlights.append("驳回原因　" + reason)
    return runtime.prepare(
        f"openmes.{decision}_shortage", str(shortage_id), {"shortage_id": shortage_id, "reason": reason}, title,
        lambda surface, key: build_approval_card(
            surface, title, "待确认", "orange", row.get("step_name") or "",
            {k: v for k, v in metrics.items() if v is not None}, highlights, key, "确认" + verb),
    )


if __name__ == "__main__":
    server.run()
