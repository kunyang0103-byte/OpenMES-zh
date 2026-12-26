"""逐行 JSON-RPC 2.0 stdio 服务和三个服务共用的操作边界。"""

import hashlib
import json
import os
import secrets
import sys
from concurrent.futures import ThreadPoolExecutor
from functools import cached_property
from uuid import uuid4

from . import __version__
from .clients import ClientError
from .clients.bom_final_client import BomFinalClient
from .clients.openmes_client import OpenMESClient
from .config import AgentConfig
from .dingtalk_a2ui import DingTalkA2UIClient, build_status_update_delta
from .gate_store import GateStore

STR = {"type": "string", "minLength": 1}
ID = {"type": "integer", "minimum": 1}
BOOL = {"type": "boolean"}
OBJ = {"type": "object"}
PAGE = {"page": ID, "per_page": {**ID, "maximum": 100}}


def choice(*values):
    return {"type": "string", "enum": list(values)}


def array(items, maximum=500):
    return {"type": "array", "items": items, "minItems": 1, "maxItems": maximum}


class ToolError(RuntimeError):
    """可展示给调用者的中文业务错误。"""


def _validate(value, schema, key="参数"):
    kind = schema["type"]
    if kind == "object" and isinstance(value, dict):
        props = schema.get("properties", {})
        if not schema.get("additionalProperties", True) and value.keys() - props.keys():
            raise ToolError("请移除未声明的参数")
        for name in schema.get("required", ()):
            if name not in value:
                raise ToolError(f"缺少参数 {name}")
        for name in props.keys() & value.keys():
            _validate(value[name], props[name], name)
        return
    if kind == "array" and isinstance(value, list) and schema["minItems"] <= len(value) <= schema["maxItems"]:
        for item in value:
            _validate(item, schema["items"], key)
        return
    if kind == "string" and isinstance(value, str) and value.strip() and value in schema.get("enum", (value,)):
        return
    if kind == "integer" and type(value) is int and schema["minimum"] <= value <= schema.get("maximum", 10**16-1):
        return
    if kind == "boolean" and type(value) is bool:
        return
    raise ToolError(f"{key} 的类型或取值无效")


def _public_error(exc):
    if isinstance(exc, (ClientError, ToolError)):
        return str(exc)
    return "操作异常，请核对参数、服务配置和上游响应"


def confirmation_digest(code, action_id, action_type, owner, target, payload):
    bound = json.dumps([action_id, action_type, owner, target, payload], sort_keys=True, ensure_ascii=False)
    return hashlib.sha256((code + bound).encode()).hexdigest()


def parallel(*, allow_empty=False, **jobs):
    """可独立读取的分支并发运行。保留部分结果，并逐项标明不可用的来源。"""
    result, errors = {}, {}
    with ThreadPoolExecutor(max_workers=8) as pool:
        futures = {name: pool.submit(job) for name, job in jobs.items() if job is not None}
        for name, future in futures.items():
            try:
                result[name] = future.result()
            except Exception as exc:
                errors[name] = _public_error(exc)
    if errors and not result and not allow_empty:
        raise ToolError("，".join(f"{name} {msg}" for name, msg in errors.items()))
    if errors:
        result["errors"] = errors
    return result


class MCPServer:
    def __init__(self, name):
        self.name = name
        self.tools = {}
        self.handlers = {}
        self.initialized = False

    def tool(self, name, description, required=(), **properties):
        def register(handler):
            self.tools[name] = {
                "name": name, "description": description,
                "inputSchema": {"type": "object", "properties": properties,
                                "required": list(required), "additionalProperties": False},
            }
            self.handlers[name] = handler
            return handler
        return register

    def _call(self, name, args):
        try:
            _validate(args, self.tools[name]["inputSchema"])
            value = self.handlers[name](**args)
            text = json.dumps(value, ensure_ascii=False, allow_nan=False, separators=(",", ":"))
            return {"content": [{"type": "text", "text": text}], "isError": False}
        except Exception as exc:
            return {"content": [{"type": "text", "text": _public_error(exc)}], "isError": True}

    def handle(self, msg):
        def error(code, message):
            return {**base, "error": {"code": code, "message": message}}

        base = {"jsonrpc": "2.0", "id": None}
        if not isinstance(msg, dict) or msg.get("jsonrpc") != "2.0" or not isinstance(msg.get("method"), str):
            return error(-32600, "无效的 JSON-RPC 请求")
        method, params = msg["method"], msg.get("params", {})
        if "id" not in msg:
            # 无回执通知绝不执行工具，避免静默触发写入。
            return None
        if type(msg["id"]) not in (str, int):
            return error(-32600, "请求编号无效")
        base["id"] = msg["id"]
        if not isinstance(params, dict):
            return error(-32602, "调用参数必须是对象")
        if method == "initialize":
            versions = ("2025-11-25", "2025-06-18", "2025-03-26", "2024-11-05")
            version = params.get("protocolVersion")
            result = {"protocolVersion": version if version in versions else versions[0],
                      "capabilities": {"tools": {"listChanged": False}},
                      "serverInfo": {"name": self.name, "version": __version__}}
            self.initialized = True
        elif method == "ping":
            result = {}
        elif method not in ("tools/list", "tools/call"):
            return error(-32601, "不支持此方法")
        elif not self.initialized:
            return error(-32002, "请先初始化服务")
        elif method == "tools/list":
            result = {"tools": list(self.tools.values())}
        else:
            name = params.get("name")
            if not isinstance(name, str) or name not in self.handlers:
                return error(-32602, "未知工具")
            result = self._call(name, params.get("arguments", {}))
        return {**base, "result": result}

    def run(self):
        for line in sys.stdin.buffer:
            try:
                response = self.handle(json.loads(line))
            except (ValueError, RecursionError):
                response = {"jsonrpc": "2.0", "id": None,
                            "error": {"code": -32700, "message": "无法解析 JSON"}}
            if response is not None:
                sys.stdout.buffer.write(json.dumps(response, ensure_ascii=False).encode() + b"\n")
                sys.stdout.buffer.flush()


class Runtime:
    """按需建立客户端。工具输入不允许替换认证信息、服务地址或接收人。"""

    @cached_property
    def config(self):
        return AgentConfig.from_env()

    @cached_property
    def mes(self):
        c = self.config
        return OpenMESClient(c.openmes_base_url, c.openmes_token, c.http_timeout_sec)

    @cached_property
    def bom(self):
        c = self.config
        return BomFinalClient(c.bom_base_url, c.bom_username, c.bom_password, c.bom_origin, c.http_timeout_sec)

    @cached_property
    def ding(self):
        c = self.config
        bases = {k: os.environ["DINGTALK_" + k.upper()] for k in ("api_base", "oapi_base")
                 if os.environ.get("DINGTALK_" + k.upper())}
        return DingTalkA2UIClient(c.dingtalk_client_id, c.dingtalk_client_secret,
                                  c.dingtalk_direct_connect, c.http_timeout_sec, **bases)

    @cached_property
    def gate(self):
        return GateStore(self.config.state_db_path)

    @property
    def owner(self):
        if not self.config.dingtalk_owner_user_id:
            raise ToolError("请配置钉钉确认人")
        return self.config.dingtalk_owner_user_id

    def send_file(self, file, *, target):
        filename, mime, raw = file
        kind = filename.rsplit(".", 1)[-1].lower()
        self.gate.record_audit("FILE_SENDING", self.owner, target, {"kind": kind, "size": len(raw)})
        try:
            self.ding.send_file_bytes(self.owner, filename, raw, kind, mime)
        except Exception:
            self.gate.record_audit("FILE_UNCONFIRMED", self.owner, target, {"kind": kind})
            raise
        self.gate.record_audit("FILE_SUBMITTED", self.owner, target, {"kind": kind})
        return {"filename": filename, "size": len(raw), "delivery": "钉钉已受理"}

    def prepare(self, action_type, target, payload, summary, build_card):
        owner = self.owner
        action_id, surface, track = uuid4().hex, uuid4().hex, uuid4().hex
        messages = build_card(surface, action_id)
        # 仅私聊卡片接收确认码，不通过 MCP 准备结果或列表暴露给模型。
        proofs = {"confirm": secrets.token_hex(8), "cancel": secrets.token_hex(8)}
        for item in messages[-1]["updateComponents"]["components"]:
            if item["component"] == "Button":
                item["action"]["event"]["context"]["confirmation_code"] = proofs[item["id"]]
            if item["id"] == "foot":
                item["text"] = (f"两小时内有效。按钮无响应时可回复对应口令。\n确认 {proofs['confirm']}"
                                f"\n取消 {proofs['cancel']}")
        bound = {**payload, "_proof": {
            key: confirmation_digest(code, action_id, action_type, owner, target, payload)
            for key, code in proofs.items()}}
        action = self.gate.create_pending(action_type, action_type.split(".")[0], target, owner, bound,
                                          track, surface, payload.get("preview_sha256", ""), action_id=action_id)
        try:
            self.ding.send_a2ui_card(owner, messages, summary, out_track_id=track)
        except Exception:
            self.gate.cancel(action_id, owner, "卡片投递未确认")
            raise
        return {"action_id": action_id, "status": action.status, "target_ref": target,
                "expires_at": action.expires_at, "message": "请在本人钉钉卡片中核对并确认"}

    def refresh(self, action, status, theme, foot):
        if not action.out_track_id:
            return False
        try:
            delta = build_status_update_delta(action.surface_id, status, theme, foot)
            self.ding.update_a2ui_card(action.out_track_id, delta)
        except Exception:
            self.gate.record_audit("CARD_UPDATE_FAILED", self.owner, action.target_ref,
                                   {"action_id": action.action_id, "status": status})
            return False
        return True
