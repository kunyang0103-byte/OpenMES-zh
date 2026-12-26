"""采购动作总线。会话仅保存在内存，写入仅在明确收到 401 后重新登录一次。"""

import base64
import hashlib
import re
from http.cookiejar import CookieJar
from threading import Lock
from urllib.parse import unquote
from urllib.request import HTTPCookieProcessor

from . import ClientError, http_opener, request


def _check_preview(data, identifier="proposal_id"):
    if (not isinstance(data, dict) or not re.fullmatch(r"[a-fA-F0-9]{64}", data.get("preview_sha256") or "")
            or (identifier and not data.get(identifier))):
        raise ClientError("缺少有效的预览标识或校验值，请重新预览")
    return data


def _file(data, kind):
    name = data.get("filename") or data.get("file_name")
    mime = data.get("content_type") or data.get("mime_type")
    encoded = data.get("content_b64") or data.get("content_base64")
    if not (name and mime and encoded and name.lower().endswith("." + kind)):
        raise ClientError("导出文件信息不完整或类型不符")
    try:
        raw = base64.b64decode(encoded, validate=True)
    except (ValueError, TypeError):
        raise ClientError("导出文件编码异常") from None
    if not raw or (data.get("sha256") and hashlib.sha256(raw).hexdigest() != data["sha256"].lower()):
        raise ClientError("导出文件为空或校验失败")
    return name, mime, raw


class BomFinalClient:
    def __init__(self, base_url, username, password, origin=None, timeout=20.0):
        self.base_url = base_url.rstrip("/")
        self.username, self._password = username, password
        self.origin = (origin or self.base_url).rstrip("/")
        self.timeout = timeout
        self._lock = Lock()
        self._session = None

    def _login(self, previous):
        # 并行读取只轮换一次会话，CSRF 与对应的 CookieJar 一起发布。
        with self._lock:
            if self._session is not previous:
                return self._session
            if not (self.username and self._password):
                raise ClientError("请配置采购系统登录信息")
            jar = CookieJar()
            opener = http_opener(HTTPCookieProcessor(jar))
            result = request(opener, self.base_url, "/api/v1/auth/login", method="POST",
                             timeout=self.timeout, headers={"Origin": self.origin},
                             body={"username": self.username, "password": self._password})
            if result.get("must_change_password"):
                raise ClientError("请在采购系统修改初始密码后再登录")
            csrf = result.get("csrf_token") or result.get("csrfToken")
            if not csrf:
                csrf = next((unquote(c.value) for c in jar if "csrf" in c.name.lower()), None)
            if not csrf or not len(jar) or result.get("authenticated") is False:
                raise ClientError("采购系统登录未返回有效会话")
            self._session = (opener, csrf)
            return self._session

    def _call(self, action="", params=None, *, post=False):
        if action and not re.fullmatch(r"[a-z0-9_]+(?:\.[a-z0-9_]+)*", action):
            raise ValueError("动作名称无效")
        path = "/api/v1/actions" + ("/" + action if action else "")
        session = self._session or self._login(None)
        for attempt in range(2):
            opener, csrf = session
            try:
                result = request(opener, self.base_url, path, timeout=self.timeout,
                                 method="POST" if post else "GET",
                                 headers={"Origin": self.origin, "X-Bom-Csrf-Token": csrf} if post else {},
                                 query=None if post else params, body=(params or {}) if post else None)
                if not isinstance(result, dict) or (action and "data" not in result):
                    raise ClientError("采购动作响应缺少数据")
                return result
            except ClientError as exc:
                if exc.status != 401 or attempt:
                    raise
                session = self._login(session)

    def list_actions(self):
        return self._call()["actions"]

    def call_read(self, action, params=None):
        return self._call(action, params)

    def call_post(self, action, payload=None):
        return self._call(action, payload, post=True)

    def call_two_phase_preview(self, base_action, payload):
        response = self.call_post(base_action + ".preview", payload)
        _check_preview(response["data"])
        return response

    def call_two_phase_confirm(self, base_action, payload):
        return self.call_post(base_action + ".confirm", _check_preview(payload))

    def _read(self, name, **params):
        return self.call_read("procurement." + name, params)["data"]

    def _post(self, name, **payload):
        return self.call_post("procurement." + name, payload)["data"]

    def list_projects(self):
        return self._read("projects.list")

    def get_coverage(self, project_id, **params):
        return self._read("coverage.get", project_id=project_id, **params)

    def get_comparison(self, project_id, **params):
        return self._read("comparison.get", project_id=project_id, **params)

    def get_inbox_mine(self):
        return self._read("inbox.mine")

    def get_inbox_work_queue(self, project_id):
        return self._read("inbox.work_queue", project_id=project_id)

    def get_dashboard(self, project_id):
        return self._read("dashboard.get", project_id=project_id)

    def get_orders_view(self, entity, **params):
        return self._read("orders.view", entity=entity, **params)

    def get_srm_tracking(self, entity, **params):
        return self._read("orders.srm_tracking", entity=entity, **params)

    def get_delivery_arrivals(self, project_id, **params):
        return self._read("delivery.arrivals", project_id=project_id, **params)

    def get_order_price_history(self, entity, order_number):
        return self._read("orders.price_history", entity=entity, order_number=order_number)

    def get_cost_down_scope(self):
        return self._read("cost_down.scope")

    def get_cost_down_overview(self, entity, **params):
        return self._read("cost_down.overview", entity=entity, **params)

    def list_target_prices(self, **params):
        return self._read("target_prices.list", **params)

    def get_budget_monthly(self, entity, **params):
        return self._read("budget.monthly", entity=entity, **params)

    def get_budget_daily(self, entity, **params):
        return self._read("budget.daily", entity=entity, **params)

    def get_received_payables(self, entity, **params):
        return self._read("orders.received_payables", entity=entity, **params)

    def get_invoice_overview(self, entity, **params):
        return self._read("invoice.overview", entity=entity, **params)

    def list_invoices(self, entity, **params):
        return self._read("invoice.list", entity=entity, **params)

    def get_supplier_portal_queue(self, entity, **params):
        return self._read("supplier_portal.queue", entity=entity, **params)

    def get_supplier_portal_overview(self, entity, order_number):
        return self._read("supplier_portal.overview", entity=entity, order_number=order_number)

    def get_sync_history(self, entity=None):
        return self._read("sync.history", entity=entity)

    def get_collection_status(self):
        return self._read("sync.collection_status")

    def get_rd_demand_progress(self, project_id):
        return self.call_read("rd.demand.progress", {"project_id": project_id})["data"]

    def get_tc_bom_overview(self, project_id):
        return self.call_read("rd.tc_bom.overview", {"project_id": project_id})["data"]

    def get_tc_bom_diff(self, project_id, cabin_id):
        return self.call_read("rd.tc_bom.diff", {"project_id": project_id, "cabin_id": cabin_id})["data"]

    def parse_quote(self, project_id, material_key, text, **params):
        return self._post("sourcing.quote_parse", project_id=project_id, material_key=material_key,
                          text=text, **params)

    def plan_contract_generation(self, entity, order_key, choices=None):
        return self._post("contract.generate_plan", entity=entity, order_key=order_key, choices=choices or {})

    def generate_contract(self, entity, order_key, choices=None, refresh_request_id=None):
        params = {"entity": entity, "order_key": order_key, "choices": choices or {}}
        if refresh_request_id:
            params["refresh_request_id"] = refresh_request_id
        return _check_preview(self._post("contract.generate", **params), "preview_id")

    def confirm_contract(self, entity, order_key, preview_id, preview_sha256):
        params = dict(entity=entity, order_key=order_key, preview_id=preview_id, preview_sha256=preview_sha256)
        return self._post("contract.confirm", **_check_preview(params, "preview_id"))

    def export_contract_file(self, entity, generation_id, kind="rtf", *, order_key=""):
        if kind not in ("rtf", "pdf"):
            raise ValueError("合同仅支持 RTF 和 PDF 格式")
        return _file(self._post("contract.download", entity=entity, order_key=order_key,
                                generation_id=generation_id, kind=kind), kind)

    def preview_compliance_letter(self, rows, supplier_id):
        data = self._post("requisition_compliance.preview", rows=rows, supplier_id=supplier_id)
        return _check_preview(data, None)

    def download_compliance_letter(self, rows, supplier_id, preview_sha256):
        data = dict(rows=rows, supplier_id=supplier_id, preview_sha256=preview_sha256)
        return _file(self._post("requisition_compliance.download", **_check_preview(data, None)), "rtf")

    def allocate_delivery_note_number(self, entity, batch_id, **params):
        return self._post("orders.delivery_note.number", entity=entity, batch_id=batch_id, **params)["number"]

    def export_delivery_note_xlsx(self, entity, batch_id, **params):
        return _file(self._post("orders.delivery_note", entity=entity, batch_id=batch_id, **params), "xlsx")

    def export_sn_label_pdf(self, sn_codes):
        return _file(self._post("supplier_sn.label_pdf", sn_codes=sn_codes), "pdf")
