"""告警只展示预设中文、业务编号和数量，不转发自由文本或员工信息。"""

from uuid import uuid4

from ..dingtalk_a2ui import build_alert_card, build_summary_card

PRIORITY = {"critical": 0, "high": 1, "warning": 2}
WORK_ORDER = {"BLOCKED": "受阻", "PAUSED": "暂停", "CHANGE_HOLD": "因变更暂挂",
              "REJECTED": "被驳回", "CANCELLED": "已取消"}
SHIPMENT = {"missing": "缺装", "blocked_scans": "拦截", "unexpected_scans": "计划外扫码",
            "duplicate_scans": "重复扫码"}
FINDINGS = {
    "shortages": "欠料待审批 {count} 笔",
    "ipqc": "首件或巡检待处理 {count} 项",
    "overdue": "校准已逾期 {count} 件",
    "due_soon": "七日内需校准 {count} 件",
    "alerts": "生产预警 {count} 项",
    "collection": "采集任务异常 {count} 项",
    "sync": "数据同步异常 {count} 项",
    "stale": "供应商数据已过期，涉及 {count} 个主体",
    "portal": "供应商单据待核 {count} 项",
    "payable_overdue": "高风险应付已逾期 {count} 笔",
    "payable_soon": "大额应付临期 {count} 笔",
}


def webhook_severity(event_type, data) -> str | None:
    severity = str(data.get("severity", "")).lower()
    status = str(data.get("status", "")).upper()
    if severity in {"low", "info"} or status in {"CLOSED", "RESOLVED"}:
        return None
    if event_type == "work_order.status_changed":
        if status not in WORK_ORDER or status == str(data.get("previous_status", "")).upper():
            return None
        return "high" if status in {"BLOCKED", "CHANGE_HOLD"} else "warning"
    if event_type == "shipment.confirmed":
        totals = data.get("totals", {})
        return "high" if any(int(totals.get(key, 0)) > 0 for key in SHIPMENT) else None
    return severity if severity in PRIORITY else "warning"


def format_openmes_webhook_alert(event_type, payload) -> tuple[str, list[dict]]:
    data = payload.get("data", payload)
    severity = webhook_severity(event_type, data)
    if not severity:
        return "", []
    number = str(data.get("id", ""))
    reference = f" #{number}" if number.isdecimal() and len(number) <= 18 else ""
    if event_type == "work_order.status_changed":
        title = f"工单{reference} {WORK_ORDER[data['status'].upper()]}，请跟进"
        bullets = ["请核对排程和交付影响"]
    elif event_type == "shipment.confirmed":
        title = f"装车单{reference} 存在差异，请复核"
        totals = data["totals"]
        bullets = [f"{label} {int(totals[key])} 项" for key, label in SHIPMENT.items()
                   if int(totals.get(key, 0)) > 0]
    else:
        label = "质量异常" if event_type == "quality_issue.created" else "生产异常"
        title = f"新增{label}{reference}，请核查"
        bullets = []
        for key, label in (("non_conforming_qty", "不合格数量"), ("qty_short", "欠料数量")):
            value = data.get(key)
            if type(value) in (int, float) and value > 0:
                bullets.append(f"{label} {value}")
        bullets.append("请核对受影响的生产范围")
    return title, build_alert_card(uuid4().hex, title, severity, "", bullets[:3])


def format_heartbeat_digest(findings: list[dict]) -> tuple[str, list[dict]]:
    # 同一类红线跨主体合并，严重度优先。仅接受已定义的红线，绝不透传上游描述。
    counts = {}
    for finding in findings:
        kind, severity, count = finding.get("kind"), finding.get("severity"), finding.get("count")
        if kind in FINDINGS and severity in PRIORITY and type(count) is int and count > 0:
            key = (PRIORITY[severity], kind)
            counts[key] = counts.get(key, 0) + count
    if not counts:
        return "", []
    keys = sorted(counts)
    title = f"有 {len(keys)} 类异常待处理" + ("，先看这三类" if len(keys) > 3 else "")
    bullets = [FINDINGS[kind].format(count=counts[rank, kind]) for rank, kind in keys[:3]]
    if keys[0][0] <= PRIORITY["high"]:
        severity = "critical" if keys[0][0] == 0 else "high"
        return title, build_alert_card(uuid4().hex, title, severity, "", bullets)
    return title, build_summary_card(uuid4().hex, title, "待关注", "", ["• " + line for line in bullets])
