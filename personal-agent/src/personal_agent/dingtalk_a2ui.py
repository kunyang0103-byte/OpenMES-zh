"""钉钉 A2UI 消息与机器人单聊文件。卡片使用公共目录，不依赖模板。"""

import json
import re
import threading
import time
from uuid import uuid4

from .clients import ClientError, http_opener, json_bytes, request

CATALOG = "https://dingtalk.com/card/a2ui/catalogs/public/catalog.json"


class DingTalkA2UIClient:
    def __init__(self, client_id, client_secret, direct_connect=True, timeout=15.0,
                 api_base="https://api.dingtalk.com", oapi_base="https://oapi.dingtalk.com"):
        self.client_id, self._secret = client_id, client_secret
        self.api_base, self.oapi_base = api_base, oapi_base
        self.timeout = timeout
        self._opener = http_opener(direct=direct_connect)
        self._token = None
        self._expiry = 0
        self._lock = threading.Lock()

    def _request(self, path, body, *, method="POST", upload_type=None, auth=True):
        headers, query, base = {}, {}, self.api_base
        if upload_type:
            base = self.oapi_base
            query = {"type": "file", "access_token": self.get_access_token()}
            headers["Content-Type"] = upload_type
        elif auth:
            headers["x-acs-dingtalk-access-token"] = self.get_access_token()
        data = request(self._opener, base, path, timeout=self.timeout, method=method,
                       headers=headers, query=query, body=body)
        if (not isinstance(data, dict) or data.get("success") is False
                or data.get("errcode", 0) not in (0, "0") or data.get("invalidStaffIdList")
                or data.get("flowControlledStaffIdList")):
            raise ClientError("钉钉请求未成功，请检查应用权限和接收人")
        return data

    def get_access_token(self):
        with self._lock:
            if self._token and time.monotonic() < self._expiry:
                return self._token
            if not self.client_id or not self._secret:
                raise ClientError("请配置钉钉应用信息")
            data = self._request("/v1.0/oauth2/accessToken",
                                 {"appKey": self.client_id, "appSecret": self._secret}, auth=False)
            if not data.get("accessToken"):
                raise ClientError("钉钉授权失败")
            lifetime = float(data.get("expireIn", 7200))
            self._expiry = time.monotonic() + max(0, lifetime - min(120, lifetime * 0.1))
            self._token = data["accessToken"]
            return self._token

    def send_a2ui_card(self, user_id, a2ui_messages, summary, flow_status="PROCESSING",
                       *, out_track_id=None) -> dict:
        if not user_id or not summary:
            raise ValueError("请指定卡片接收人和摘要")
        track_id = out_track_id or uuid4().hex
        result = self._request("/v1.0/card/ai/instances/createAndDeliver", {
            "outTrackId": track_id, "protocolVersion": "1.0", "callbackType": "STREAM",
            "openSpaceId": f"dtv1.card//im_robot.{user_id}", "userIdType": 1,
            "imRobotOpenDeliverModel": {"robotCode": self.client_id},
            "imRobotOpenSpaceModel": {"supportForward": False},
            "a2uiMessages": _serialize(a2ui_messages), "summary": summary, "flowStatus": flow_status,
        })
        receipt = result.get("result") or {}
        if (result.get("success") is not True
                or receipt.get("outTrackId", track_id) != track_id
                or any(r.get("success") is False for r in receipt.get("deliverResults", []))):
            raise ClientError("钉钉卡片投递未确认")
        return {**result, "outTrackId": track_id, "out_track_id": track_id}

    def update_a2ui_card(self, out_track_id, a2ui_messages, flow_status="FINISH") -> dict:
        result = self._request("/v1.0/card/ai/instances/update", {
            "outTrackId": out_track_id, "outUpdateId": uuid4().hex,
            "a2uiMessages": _serialize(a2ui_messages), "flowStatus": flow_status,
        }, method="PUT")
        if result.get("success") is not True:
            raise ClientError("钉钉卡片更新未确认")
        return result

    def send_file_bytes(self, user_id, filename, file_bytes, file_type,
                        content_type="application/octet-stream") -> dict:
        kind = file_type.lower().lstrip(".")
        if (kind not in {"rtf", "pdf", "xlsx", "csv"} or not filename.lower().endswith("." + kind)
                or re.search(r'[\x00-\x1f\x7f"/\\]', filename)
                or not re.fullmatch(r"[\w.+-]+/[\w.+-]+", content_type)
                or not user_id or not file_bytes):
            raise ValueError("文件名、类型、接收人或文件内容无效")
        boundary = uuid4().hex
        header = (f'--{boundary}\r\nContent-Disposition: form-data; name="media"; filename="{filename}"'
                  f'\r\nContent-Type: {content_type}\r\n\r\n').encode()
        body = header + file_bytes + f"\r\n--{boundary}--\r\n".encode()
        upload = self._request("/media/upload", body, upload_type=f"multipart/form-data; boundary={boundary}")
        if not upload.get("media_id"):
            raise ClientError("钉钉未返回文件标识")
        params = {"mediaId": upload["media_id"], "fileName": filename, "fileType": kind}
        result = self._request("/v1.0/robot/oToMessages/batchSend", {
            "robotCode": self.client_id, "userIds": [user_id], "msgKey": "sampleFile",
            "msgParam": json_bytes(params).decode(),
        })
        if not result.get("processQueryKey") and result.get("success") is not True:
            raise ClientError("钉钉文件发送未确认")
        return result


def _serialize(messages):
    return [json_bytes(json.loads(m) if isinstance(m, str) else m).decode() for m in messages]


def _message(surface, command, **fields):
    return {"version": "v1.0", command: {"surfaceId": surface, **fields}}


def _tag(text, theme):
    colors = {"red", "orange", "gray", "blue", "green", "black"}
    aliases = {"critical": "red", "high": "red", "warning": "orange", "success": "green",
               "error": "red", "严重": "red", "紧急": "red", "警告": "orange"}
    color = theme.lower()
    return {"id": "status", "component": "Tag", "text": text,
            "theme": color if color in colors else aliases.get(color, "blue")}


def _text(key, value, **props):
    return {"id": key, "component": "Text", "text": str(value), **props}


def _lines(values):
    if isinstance(values, dict):
        values = values.items()
    if isinstance(values, str):
        return [values]
    result = []
    for value in values:
        if isinstance(value, dict):
            value = (value.get("label", value.get("title", "")), value.get("value", value.get("text", "")))
        result.append("　".join(map(str, value)) if isinstance(value, (tuple, list)) else str(value))
    return result


def _card(surface, title, tag, theme, subtitle, lines, *, fields=(), action_id=None,
          approve="确认执行", reject="取消", form=False):
    parts = [_text("title", title, bold=True), _tag(tag, theme)]
    if subtitle:
        parts.append(_text("subtitle", subtitle, variant="caption"))
    parts.extend(_text(f"line{i}", line) for i, line in enumerate(lines))
    model, labels = {}, []
    if action_id:
        context = {"action_id": action_id}
        if form:
            model["form"] = {}
            for index, field in enumerate(fields):
                key = field.get("key") or field.get("name") or field.get("id")
                if not key or not re.fullmatch(r"[a-zA-Z0-9_-]+", key) or key in model["form"]:
                    raise ValueError("确认字段名称无效或重复")
                model["form"][key] = str(field.get("value", field.get("default", "")))
                parts.append({"id": f"field{index}", "component": "TextField",
                              "label": field.get("label", key), "value": {"path": "/form/" + key},
                              "disabled": bool(field.get("readonly", False))})
            context["fields"] = {"path": "/form"}
        parts.append(_text("foot", "请核对后操作", variant="caption"))
        for key, label in (("confirm", approve), ("cancel", reject)):
            event = {"name": "gate_commit_pending_action" if key == "confirm" else "gate_cancel_pending_action",
                     "context": context if key == "confirm" else {"action_id": action_id}}
            labels.append(_text(key + "Label", label, bold=key == "confirm"))
            parts.append({"id": key, "component": "Button", "child": key + "Label",
                          "action": {"event": event}, "variant": "default"})
    root = {"id": "root", "component": "Column", "gap": 8, "children": [p["id"] for p in parts]}
    return [_message(surface, "createSurface", catalogId=CATALOG),
            _message(surface, "updateDataModel", path="/", value=model),
            _message(surface, "updateComponents", components=[root, *parts, *labels])]


def build_approval_card(surface_id, title, tag_text, tag_theme, subtitle, metrics, highlights,
                        action_id, approve_label="确认执行", reject_label="取消"):
    return _card(surface_id, title, tag_text, tag_theme, subtitle, _lines(metrics) + _lines(highlights),
                 action_id=action_id, approve=approve_label, reject=reject_label)


def build_confirm_form_card(surface_id, title, subtitle, summary_metrics, fields, action_id,
                            submit_label="确认并执行"):
    return _card(surface_id, title, "待确认", "orange", subtitle, _lines(summary_metrics),
                 fields=fields, action_id=action_id, approve=submit_label, form=True)


def build_alert_card(surface_id, title, severity, subtitle, bullets, action_hint=""):
    lines = ["• " + b for b in _lines(bullets)]
    if action_hint:
        lines.append(action_hint)
    severity_text = {"critical": "紧急", "high": "严重", "warning": "预警", "info": "提示",
                     "error": "异常"}.get(severity.lower(), severity)
    return _card(surface_id, title, severity_text, severity, subtitle, lines)


def build_summary_card(surface_id, title, tag_text, subtitle, sections):
    lines = []
    for section in sections:
        if isinstance(section, dict):
            if section.get("title"):
                lines.append(section["title"])
            lines.extend(_lines(section.get("lines") or section.get("items") or section.get("text", "")))
        elif isinstance(section, (tuple, list)):
            lines.extend([str(section[0]), *_lines(section[1])])
        else:
            lines.append(str(section))
    return _card(surface_id, title, tag_text, "blue", subtitle, lines)


def build_status_update_delta(surface_id, status_text, status_theme, foot_text):
    components = [_tag(status_text, status_theme), _text("foot", foot_text, variant="caption")]
    for button in ("confirm", "cancel"):
        components.append({"id": button, "component": "Button", "child": button + "Label",
                           "disabled": True, "action": {"event": {"name": "inactive"}}})
    return [_message(surface_id, "updateComponents", components=components)]
