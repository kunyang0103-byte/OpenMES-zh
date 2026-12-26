"""OpenMES Sanctum 客户端。保留原始 JSON 分页信息，下载返回文件字节。"""

import re
import uuid

from . import ClientError, http_opener, request


def _id(value):
    if not re.fullmatch(r"[1-9][0-9]{0,15}", str(value)):
        raise ValueError("记录编号必须为正整数")
    return str(value)


class OpenMESClient:
    def __init__(self, base_url, token, timeout=20.0):
        self.base_url = base_url.rstrip("/")
        self._token = token
        self.timeout = timeout
        self._opener = http_opener()

    def _request(self, path, *, params=None, body=None, mime=None, operation_id=None):
        if not self._token:
            raise ClientError("请配置生产系统访问令牌")
        headers = {"Authorization": "Bearer " + self._token}
        if body is not None:
            headers["Idempotency-Key"] = str(uuid.UUID(operation_id) if operation_id else uuid.uuid4())
        result = request(self._opener, self.base_url, "/api/" + path, timeout=self.timeout,
                         method="GET" if body is None else "POST", headers=headers, query=params,
                         body=body, binary=mime)
        if mime == "application/pdf" and not result.startswith(b"%PDF-"):
            raise ClientError("下载的文件不是有效的 PDF")
        if isinstance(result, dict) and (result.get("ok") is False or result.get("success") is False):
            raise ClientError("生产系统拒绝操作，请核对权限和单据状态")
        return result

    def _get(self, path, **params):
        return self._request("v1/" + path, params=params)

    def me(self):
        return self._request("auth/me")

    def list_work_orders(self, **params):
        return self._get("work-orders", **params)

    def get_work_order(self, wo_id):
        return self._get(f"work-orders/{_id(wo_id)}")

    def get_order_readiness(self, wo_id):
        return self._get(f"agent/orders/{_id(wo_id)}/readiness")

    def list_pending_shortages(self, page=1, per_page=20):
        return self._get("agent/shortages/pending", page=page, per_page=per_page)

    def approve_shortage(self, shortage_id, *, operation_id=None):
        return self._request(f"v1/agent/shortages/{_id(shortage_id)}/approve", body={},
                             operation_id=operation_id)

    def reject_shortage(self, shortage_id, reason, *, operation_id=None):
        if not reason.strip():
            raise ValueError("驳回时必须填写原因")
        return self._request(f"v1/agent/shortages/{_id(shortage_id)}/reject", body={"reason": reason},
                             operation_id=operation_id)

    def list_lineside_warehouses(self):
        return self._get("agent/lineside/warehouses")

    def get_lineside_balances(self, **params):
        return self._get("agent/lineside/balances", **params)

    def get_lineside_summary(self, project_ref=None, *, warehouse_id=None, line_id=None, q=None):
        # 每次汇总必须指定仓库或产线。未指定时仅枚举当前账号可见的仓库。
        if warehouse_id is None and line_id is None:
            warehouses = self.list_lineside_warehouses()["data"]["warehouses"]
            return {"data": {"warehouses": [
                {"warehouse_id": row["id"], "summary": self.get_lineside_summary(
                    project_ref, warehouse_id=row["id"], q=q)["data"]}
                for row in warehouses if row.get("is_active", True)]}}
        return self._get("agent/lineside/summary", project_ref=project_ref,
                         lineside_warehouse_id=warehouse_id, line_id=line_id, q=q)

    def list_vouchers(self, **params):
        return self._get("agent/warehouse/vouchers", **params)

    def get_voucher(self, voucher_id):
        return self._get(f"agent/warehouse/vouchers/{_id(voucher_id)}")

    def download_voucher_outbound_pdf(self, voucher_id, transfer_ids=None):
        ids = ",".join(map(_id, transfer_ids)) if transfer_ids else None
        return self._request(f"v1/agent/warehouse/vouchers/{_id(voucher_id)}/outbound-pdf",
                             params={"transfer_ids": ids}, mime="application/pdf")

    def download_voucher_prep_list(self, voucher_id, fmt="pdf"):
        types = {"pdf": "application/pdf", "csv": "text/csv",
                 "xlsx": "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"}
        if fmt not in types:
            raise ValueError("备料清单仅支持 PDF、CSV 和 XLSX")
        return self._request(f"v1/agent/warehouse/vouchers/{_id(voucher_id)}/prep-list/export",
                             params={"format": fmt}, mime=types[fmt])

    def get_quality_summary(self):
        return self._get("agent/quality/summary")

    def get_quality_analytics(self, date_from=None, date_to=None, line_id=None):
        return self._get("agent/quality/analytics/overview",
                         **{"from": date_from, "to": date_to, "line_id": line_id})

    def get_ipqc_queue(self, status="actionable", q=None):
        return self._get("agent/quality/ipqc-queue", status=status, q=q)

    def get_quality_holds(self):
        return self._get("agent/quality/holds")

    def get_lot_hold_impact(self, lot_number):
        return self._get("agent/quality/holds/impact", lot_number=lot_number)

    def list_bad_parts(self, status=None, q=None):
        return self._get("agent/quality/bad-parts", status=status, q=q)

    def list_inspections(self, **params):
        return self._get("inspections", **params)

    def get_inspection_stats(self, **params):
        return self._get("inspections/stats", **params)

    def list_issues(self, **params):
        return self._get("issues", **params)

    def trace_search(self, q, trace_type=None):
        return self._get("agent/trace/search", q=q, type=trace_type)

    def download_factory_test_report_pdf(self, serial):
        return self._request("v1/agent/trace/factory-test-report", params={"serial": serial},
                             mime="application/pdf")

    def list_serial_units(self, **params):
        return self._get("serial-units", **params)

    def get_serial_unit(self, unit_id):
        return self._get(f"serial-units/{_id(unit_id)}")

    def list_material_lots(self, **params):
        return self._get("material-lots", **params)

    def get_material_lot(self, lot_id):
        return self._get(f"material-lots/{_id(lot_id)}")

    def lot_genealogy_forward(self, lot_id):
        return self._get(f"material-lots/{_id(lot_id)}/genealogy/forward")

    def lot_genealogy_backward(self, lot_id):
        return self._get(f"material-lots/{_id(lot_id)}/genealogy/backward")

    def lot_where_used(self, lot_id):
        return self._get(f"material-lots/{_id(lot_id)}/where-used")

    def get_oee(self, **params):
        return self._get("oee", **params)

    def list_downtimes(self, **params):
        return self._get("downtimes", **params)

    def get_calibration_alerts(self):
        return self._get("agent/maintenance/calibration-alerts")

    def get_alerts(self, alert_type="all"):
        return self._get("system/alerts", type=alert_type)

    def get_alert_counts(self):
        return self._get("system/alerts/counts")

    def get_team_day(self, date_str):
        return self._get("employee-activities/team-day", date=date_str)

    def get_schedule_board(self, **params):
        return self._get("schedule/board", **params)
