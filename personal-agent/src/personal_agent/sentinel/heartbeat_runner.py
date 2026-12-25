"""定时读取红线。没有命中时不创建钉钉会话，也不发送健康消息。"""

import argparse
import logging
import time
from datetime import date, datetime, timedelta
from decimal import Decimal
from zoneinfo import ZoneInfo

from ..clients import ClientError
from ..clients.bom_final_client import BomFinalClient
from ..clients.openmes_client import OpenMESClient
from . import SentinelConfig
from .formatter import PRIORITY, format_heartbeat_digest
from .state import SentinelState, fingerprint

LOG = logging.getLogger(__name__)
LOCAL = ZoneInfo("Asia/Shanghai")
BAD = {"problem", "failed", "error", "blocked", "incomplete", "stale"}


def _hit(kind, count, severity="warning", detail=None):
    count = int(count)
    if count <= 0:
        return []
    return [{"kind": kind, "count": count, "severity": severity, "fingerprint": fingerprint(detail)}]


def _queue(result, kind):
    data = result.get("data", result) if isinstance(result, dict) else result
    meta = result.get("meta", {}) if isinstance(result, dict) else {}
    counts = result.get("counts", {}) if isinstance(result, dict) else {}
    if isinstance(data, dict):
        rows = data.get("rows", data.get("items", []))
        total = data.get("total", data.get("count", len(rows)))
    elif isinstance(data, list):
        rows, total = data, len(data)
    else:
        rows, total = [], int(data)
    total = meta.get("total", total)
    if kind == "ipqc":
        total = counts.get("actionable", total)
    # 翻页总数相同也可能有新申请、缺口变化或巡检转为不合格。
    detail = sorted(fingerprint([row.get(k) for k in ("id", "card_id", "step_no", "qty_short",
                                                       "status", "queue_state")]) for row in rows)
    return _hit(kind, total, "high", detail)


def _calibration(result):
    data = result.get("data", result)
    return (_hit("overdue", data.get("overdue_count", 0), "critical")
            + _hit("due_soon", data.get("due_soon_count", 0)))


def _alerts(result):
    data = result.get("data", result) if isinstance(result, dict) else result
    if not isinstance(data, dict):
        return _hit("alerts", data, "high")
    categories = {key: int(data.get(key, 0)) for key in (
        "issues", "maintenance", "machines", "overdue_orders", "blocked_orders", "blocking_issues")}
    total = data.get("total", data.get("high", data.get("high_count", sum(categories.values()))))
    return _hit("alerts", total, "high", categories)


def _collection(data):
    bad = [job.get("id") for job in data.get("jobs", [])
           if job.get("status") in BAD or job.get("schedule_status") == "inactive"
           or any(stage.get("status") in BAD for stage in job.get("stages", []))]
    return _hit("collection", len(bad) or int(data.get("status") in BAD), "high", bad)


def _sync(data, cfg, seen_rounds):
    # history 按接收时间倒序。既往失败已被后续成功覆盖时不再报错。
    latest = {}
    for row in data.get("receipts", []):
        latest.setdefault((row["kind"], row.get("scope")), row)
    rounds = data.get("rounds", [])
    failures = int(data.get("status") in BAD)
    for (kind, _), row in latest.items():
        if kind == "tc" and rounds:
            continue
        failures += int(row.get("complete") is False or row.get("outcome") in BAD or row.get("status") in BAD)
    srm = [row for (kind, _), row in latest.items() if kind == "srm"]
    stale = bool(data.get("srm_stale"))
    if srm:
        current = next((r for r in srm if r.get("current")), srm[0])
        stamp = current.get("captured_at") or current.get("received_at")
        if stamp:
            captured = datetime.fromisoformat(stamp)
            if not captured.tzinfo:
                captured = captured.replace(tzinfo=LOCAL)
            stale |= datetime.now(LOCAL) - captured > timedelta(hours=cfg.srm_max_age_hours)
    hits = _hit("sync", failures, "high") + _hit("stale", int(stale), "high")
    # 研发轮次受项目权限约束，同一轮会出现在多个采购主体的结果中。
    if rounds:
        latest_round = rounds[0]
        round_id = latest_round.get("id") or fingerprint(latest_round)
        if round_id not in seen_rounds:
            failed = int(latest_round.get("failed_count", 0)) + int(latest_round.get("incomplete_count", 0))
            hits.extend({**hit, "scope": "project"} for hit in _hit("sync", failed, "high", round_id))
            seen_rounds.add(round_id)
    return hits


def _portal(data):
    # counts.all 包含无待办的可见订单。这里统计有待核单据的订单分类项。
    if isinstance(data, list):
        data = {"rows": data}
    counts = data.get("counts", {})
    rows = data.get("rows", [])
    if counts:
        detail = [int(counts.get(k, 0)) for k in ("shipments", "invoices", "compliance")]
        if "compliance" not in counts:
            detail[2] = int(counts.get("compliance_returns", 0))
        return _hit("portal", sum(detail), detail=detail)
    if any("shipments" in row or "invoices" in row or "compliance_returns" in row for row in rows):
        count = sum(int(row.get(k, 0)) for row in rows for k in ("shipments", "invoices", "compliance_returns"))
    else:
        count = data.get("pending_count", data.get("total", len(rows)))
    return _hit("portal", count)


def _payables(data, cfg):
    today = date.fromisoformat(data["today"]) if data.get("today") else datetime.now(LOCAL).date()
    late, soon = [], []

    def large(row):
        return Decimal(str(row.get("amount") or 0)) >= cfg.large_amount

    def item(row):
        return fingerprint([row.get(k) for k in ("order_key", "position", "batch_id", "due_date",
                                                   "currency", "amount")])

    for row in data.get("overdue", []):
        if row.get("handled"):
            continue
        if (int(row.get("days_overdue", 0)) >= cfg.overdue_days or large(row)
                or row.get("risk") in {"high", "critical"}):
            late.append(item(row))
    for day in data.get("days", []):
        distance = (date.fromisoformat(day["date"]) - today).days
        if 0 <= distance <= cfg.due_soon_days:
            soon.extend(item(row) for row in day.get("lines", [day]) if large(row))
    return (_hit("payable_overdue", len(late), "critical", sorted(late))
            + _hit("payable_soon", len(soon), "warning", sorted(soon)))


def run_once(config=None, *, mes=None, bom=None, ding=None, state=None) -> dict:
    cfg = config or SentinelConfig.from_env()
    c = cfg.agent
    findings, errors, skipped = [], [], []

    def check(name, read, *, optional=False, scope=""):
        try:
            for finding in read():
                if scope and "scope" not in finding:
                    finding["scope"] = fingerprint(scope)
                findings.append(finding)
        except Exception as exc:
            if optional and isinstance(exc, ClientError) and exc.status == 403:
                skipped.append(name)
                LOG.info("%s无权限，已跳过", name)
                return
            # 上游异常可能包含地址、认证数据或单据明细，不写入日志及结果。
            errors.append(name)
            LOG.warning("%s巡检失败，继续检查其他项目", name)

    if c.openmes_base_url.strip() and c.openmes_token.strip():
        mes = mes or OpenMESClient(c.openmes_base_url, c.openmes_token, c.http_timeout_sec)
        check("欠料", lambda: _queue(mes.list_pending_shortages(), "shortages"))
        check("巡检队列", lambda: _queue(mes.get_ipqc_queue(status="actionable"), "ipqc"))
        check("校准", lambda: _calibration(mes.get_calibration_alerts()))
        check("生产预警", lambda: _alerts(mes.get_alert_counts()))

    if c.bom_base_url.strip() and c.bom_username.strip() and c.bom_password.strip():
        bom = bom or BomFinalClient(c.bom_base_url, c.bom_username, c.bom_password,
                                    c.bom_origin, c.http_timeout_sec)
        check("采集", lambda: _collection(bom.get_collection_status()), optional=True)
        entities = cfg.bom_entities
        if not entities:
            try:
                projects = bom.list_projects()["sources"]
                entities = sorted({p["project"]["entity"] for p in projects if p["project"].get("entity")})
            except Exception:
                errors.append("采购主体")
                LOG.warning("采购主体读取失败，继续检查同步记录")
        seen_rounds = set()
        if not entities:
            check("同步", lambda: _sync(bom.get_sync_history(), cfg, seen_rounds), optional=True)
        for index, entity in enumerate(entities, 1):
            check(f"同步 {index}", lambda: _sync(bom.get_sync_history(entity), cfg, seen_rounds),
                  optional=True, scope=entity)
            check(f"供应商单据 {index}", lambda: _portal(bom.get_supplier_portal_queue(entity)), scope=entity)
            check(f"应付 {index}", lambda: _payables(bom.get_budget_daily(entity), cfg), scope=entity)

    sent = False
    if findings:
        severity = min((f["severity"] for f in findings), key=PRIORITY.get)
        title, messages = format_heartbeat_digest(findings)
        digest = fingerprint(sorted(map(fingerprint, findings)))

        def send():
            (ding or cfg.dingtalk()).send_a2ui_card(c.dingtalk_owner_user_id, messages, title, flow_status="FINISH")

        try:
            state = state or SentinelState(c.state_db_path)
            sent = state.deliver("heartbeat", "heartbeat", severity, digest, cfg.cooldown_seconds, send)
        except Exception:
            errors.append("告警投递")
            LOG.error("巡检投递或状态写入未确认")
    return {"findings": findings, "errors": errors, "skipped": skipped, "sent": sent}


def main():
    parser = argparse.ArgumentParser(description="静默检查生产和采购红线")
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--once", action="store_true")
    mode.add_argument("--daemon", action="store_true")
    parser.add_argument("--interval", type=int, default=1800, help="巡检间隔（秒）")
    args = parser.parse_args()
    if args.interval <= 0:
        parser.error("巡检间隔必须为正数")
    config = SentinelConfig.from_env()
    try:
        while True:
            result = run_once(config)
            if args.once:
                return int(bool(result["errors"]))
            time.sleep(args.interval)
    except KeyboardInterrupt:
        return 0


if __name__ == "__main__":
    raise SystemExit(main())
