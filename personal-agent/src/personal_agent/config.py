"""只从进程环境和显式指定的 OpenClaw 配置获取运行参数。"""

import json
import math
import os
from dataclasses import dataclass, field
from pathlib import Path


@dataclass(frozen=True, slots=True)
class AgentConfig:
    openmes_base_url: str = ""
    openmes_token: str = field(default="", repr=False)
    bom_base_url: str = ""
    bom_username: str = field(default="", repr=False)
    bom_password: str = field(default="", repr=False)
    bom_origin: str = ""
    dingtalk_client_id: str = field(default="", repr=False)
    dingtalk_client_secret: str = field(default="", repr=False)
    dingtalk_owner_user_id: str = field(default="", repr=False)
    dingtalk_direct_connect: bool = True
    state_db_path: Path = field(default_factory=lambda: Path(
        "~/.local/share/openmes-personal-agent/state.sqlite3").expanduser())
    http_timeout_sec: float = 20.0

    @classmethod
    def from_env(cls):
        env = os.environ.get
        direct = env("DINGTALK_DIRECT_CONNECT", "true").strip().lower()
        if direct not in ("true", "1", "yes", "on", "false", "0", "no", "off"):
            raise ValueError("钉钉直连开关无效")
        try:
            timeout = float(env("PERSONAL_AGENT_HTTP_TIMEOUT", "20"))
            if not math.isfinite(timeout) or timeout <= 0:
                raise ValueError
        except ValueError:
            raise ValueError("请求超时必须为正数") from None
        app, secret = env("DINGTALK_CLIENT_ID"), env("DINGTALK_CLIENT_SECRET")
        config_path = env("OPENCLAW_CONFIG_PATH")
        if config_path and not (app and secret):
            try:
                settings = json.loads(Path(config_path).expanduser().read_text(encoding="utf-8"))
                channels = settings.get("channels", {})
                channel = channels.get("dingtalk-connector") or channels.get("dingtalk") or {}
                app = app or channel.get("clientId") or channel.get("appKey")
                secret = secret or channel.get("clientSecret") or channel.get("appSecret")
            except (OSError, ValueError, AttributeError):
                raise ValueError("无法读取 OpenClaw 钉钉配置") from None
        bom_url = env("BOM_FINAL_BASE_URL", "").rstrip("/")
        return cls(
            openmes_base_url=env("OPENMES_BASE_URL", "").rstrip("/"),
            openmes_token=env("OPENMES_API_TOKEN", ""),
            bom_base_url=bom_url,
            bom_username=env("BOM_FINAL_USERNAME", ""),
            bom_password=env("BOM_FINAL_PASSWORD", ""),
            bom_origin=env("BOM_FINAL_ORIGIN", "").rstrip("/") or bom_url,
            dingtalk_client_id=app or "",
            dingtalk_client_secret=secret or "",
            dingtalk_owner_user_id=env("DINGTALK_OWNER_USER_ID", "").strip(),
            dingtalk_direct_connect=direct in ("true", "1", "yes", "on"),
            state_db_path=Path(env("PERSONAL_AGENT_DB_PATH") or cls().state_db_path).expanduser(),
            http_timeout_sec=timeout,
        )
