"""OpenMES 出站事件接收器。按 DeliverWebhookJob 发送的原始字节验签。"""

import argparse
import hmac
import json
import logging
import re
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

from . import SentinelConfig
from .formatter import format_openmes_webhook_alert, webhook_severity
from .state import SentinelState, fingerprint

LOG = logging.getLogger(__name__)
MAX_BODY = 1024 * 1024
MAX_SKEW = 300


def _verified(config, headers, raw):
    secret = config.webhook_secret
    signatures = headers.get_all("X-OpenMES-Signature", [])
    if not secret.strip() or len(signatures) != 1 or not re.fullmatch(r"sha256=[0-9a-f]{64}", signatures[0]):
        return False
    # 仅显式开启旧签名时接受纯正文。新方案的时间戳每次重试都会重新签发。
    if not config.legacy_signature:
        stamps = headers.get_all("X-OpenMES-Timestamp", [])
        if len(stamps) != 1 or not re.fullmatch(r"[0-9]{1,12}", stamps[0]):
            return False
        if abs(int(time.time()) - int(stamps[0])) > MAX_SKEW:
            return False
        raw = stamps[0].encode() + b"." + raw
    expected = "sha256=" + hmac.digest(secret.encode(), raw, "sha256").hex()
    return hmac.compare_digest(expected, signatures[0])


def _dispatch(config, state, ding, raw, event_header):
    try:
        payload = json.loads(raw.decode("utf-8"))
        event = payload["event"]
        if not isinstance(event, str) or (event_header is not None and event_header != event):
            return 400
        if event not in config.events:
            return 202
        data = payload["data"]
        if not isinstance(data, dict) or not data:
            return 400
        # 工单上的同一问题会同时产生简版和质量版事件，订阅两者时只保留质量版。
        if (event == "issue.created" and data.get("work_order_id")
                and "quality_issue.created" in config.events):
            return 202
        severity = webhook_severity(event, data)
        if not severity:
            return 202
        # 排除投递时间、更新时间、人员和其他与异常无关的附带字段。
        business = {key: data[key] for key in (
            "id", "status", "severity", "title", "issue_type", "issue_type_id", "disposition",
            "non_conforming_qty", "qty_short", "quantity", "work_order_id", "work_order_no",
            "order_no", "planned_qty", "produced_qty", "shipment_no", "totals",
        ) if key in data}
        digest = fingerprint(business)
        identity = data.get("id") or data.get("order_no") or data.get("shipment_no") or digest
        key = f"openmes:{event}:" + fingerprint(identity)
        title, messages = format_openmes_webhook_alert(event, data)
    except (ValueError, KeyError, TypeError, AttributeError, OverflowError, RecursionError):
        return 400

    def send():
        ding.send_a2ui_card(config.agent.dingtalk_owner_user_id, messages, title, flow_status="FINISH")

    try:
        sent = state.deliver(key, event, severity, digest, config.cooldown_seconds, send)
    except Exception:
        LOG.error("告警投递或状态写入未确认，请检查后端重试记录")
        return 503
    return 200 if sent else 202


def create_server(host="127.0.0.1", port=8788, *, config=None, state=None, ding=None):
    config = config or SentinelConfig.from_env()
    state = state or SentinelState(config.agent.state_db_path)
    ding = ding or config.dingtalk()

    class Handler(BaseHTTPRequestHandler):
        timeout = 10

        def log_message(self, *args):
            # 禁止默认日志记录外部传入的路径和查询参数。
            pass

        def respond(self, status):
            body = json.dumps({"ok": status < 300}).encode()
            self.send_response(status)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)

        def do_GET(self):
            self.respond(200 if self.path == "/health" else 404)

        def do_POST(self):
            if self.path != "/webhooks/openmes":
                return self.respond(404)
            lengths = self.headers.get_all("Content-Length", [])
            if ("Transfer-Encoding" in self.headers or len(lengths) != 1
                    or not re.fullmatch(r"[0-9]{1,10}", lengths[0])):
                return self.respond(400)
            size = int(lengths[0])
            if size > MAX_BODY:
                return self.respond(413)
            raw = self.rfile.read(size)
            if len(raw) != size or not _verified(config, self.headers, raw):
                return self.respond(401)
            self.respond(_dispatch(config, state, ding, raw, self.headers.get("X-OpenMES-Event")))

    return ThreadingHTTPServer((host, port), Handler)


def main():
    parser = argparse.ArgumentParser(description="接收生产系统主动告警")
    parser.add_argument("--host", default="127.0.0.1")
    parser.add_argument("--port", type=int, default=8788)
    args = parser.parse_args()
    with create_server(args.host, args.port) as server:
        try:
            server.serve_forever()
        except KeyboardInterrupt:
            pass


if __name__ == "__main__":
    main()
