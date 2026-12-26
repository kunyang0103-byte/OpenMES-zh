"""主动异常通知。仅使用独立进程中的配置和固定的本人收件人。"""

import os
from dataclasses import dataclass, field
from decimal import Decimal, InvalidOperation

from ..config import AgentConfig
from ..dingtalk_a2ui import DingTalkA2UIClient

EVENTS = frozenset({"quality_issue.created", "issue.created", "work_order.status_changed",
                    "shipment.confirmed"})


def _csv(value):
    return tuple(dict.fromkeys(part.strip() for part in value.split(",") if part.strip()))


@dataclass(frozen=True, slots=True)
class SentinelConfig:
    agent: AgentConfig
    webhook_secret: str = field(default="", repr=False)
    dingtalk_api_base: str = field(default="", repr=False)
    legacy_signature: bool = False
    events: frozenset[str] = EVENTS
    cooldown_seconds: int = 3600
    bom_entities: tuple[str, ...] = field(default=(), repr=False)
    srm_max_age_hours: int = 36
    overdue_days: int = 7
    due_soon_days: int = 3
    large_amount: Decimal = Decimal("100000")

    @classmethod
    def from_env(cls):
        env = os.environ.get
        events = frozenset(_csv(env("SENTINEL_OPENMES_EVENTS", ",".join(EVENTS))))
        if not events <= EVENTS:
            raise ValueError("哨兵事件名称无效")
        legacy = env("SENTINEL_LEGACY_SIGNATURE", "false").strip().lower()
        if legacy not in {"true", "false", "1", "0"}:
            raise ValueError("旧签名开关无效")
        try:
            cooldown = int(env("SENTINEL_COOLDOWN_SECONDS", "3600"))
            age = int(env("SENTINEL_SRM_MAX_AGE_HOURS", "36"))
            overdue = int(env("SENTINEL_OVERDUE_DAYS", "7"))
            soon = int(env("SENTINEL_DUE_SOON_DAYS", "3"))
            amount = Decimal(env("SENTINEL_LARGE_AMOUNT", "100000"))
            if min(cooldown, age, overdue) < 1 or soon < 0 or not amount.is_finite() or amount <= 0:
                raise ValueError
        except (ValueError, InvalidOperation):
            raise ValueError("哨兵冷却时间、时限或金额阈值无效") from None
        return cls(agent=AgentConfig.from_env(), webhook_secret=env("OPENMES_WEBHOOK_SECRET", ""),
                   dingtalk_api_base=env("DINGTALK_API_BASE", ""),
                   legacy_signature=legacy in {"true", "1"}, events=events, cooldown_seconds=cooldown,
                   bom_entities=_csv(env("SENTINEL_BOM_ENTITIES", "")), srm_max_age_hours=age,
                   overdue_days=overdue, due_soon_days=soon, large_amount=amount)

    def dingtalk(self):
        c = self.agent
        # 与工具服务共用受控的卡片地址覆盖项，便于隔离环境的回环联调。
        bases = {"api_base": self.dingtalk_api_base} if self.dingtalk_api_base else {}
        return DingTalkA2UIClient(c.dingtalk_client_id, c.dingtalk_client_secret,
                                  c.dingtalk_direct_connect, c.http_timeout_sec, **bases)
