"""只存投递指纹和统计，确认送达后才开始冷却。"""

import fcntl
import hashlib
import json
import sqlite3
import time
from contextlib import closing
from pathlib import Path


def fingerprint(value) -> str:
    raw = json.dumps(value, sort_keys=True, allow_nan=False, separators=(",", ":"))
    return hashlib.sha256(raw.encode()).hexdigest()


class SentinelState:
    def __init__(self, db_path: Path | str):
        self.path = Path(db_path).expanduser()
        self.path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
        self.path.touch(mode=0o600, exist_ok=True)
        with closing(sqlite3.connect(self.path, timeout=10)) as db:
            db.execute("""
                CREATE TABLE IF NOT EXISTS sentinel_deliveries (
                    dedup_key TEXT PRIMARY KEY, source TEXT NOT NULL, severity TEXT NOT NULL,
                    payload_hash TEXT NOT NULL, sent_at REAL NOT NULL, cooldown_until REAL NOT NULL,
                    count INTEGER NOT NULL
                )""")

    def should_emit(self, dedup_key, payload_hash, cooldown_seconds) -> bool:
        with closing(sqlite3.connect(self.path, timeout=10)) as db:
            row = db.execute("""SELECT payload_hash, sent_at, cooldown_until
                                FROM sentinel_deliveries WHERE dedup_key=?""", (dedup_key,)).fetchone()
        return (row is None or row[0] != payload_hash
                or time.time() >= min(row[2], row[1] + cooldown_seconds))

    def record_sent(self, dedup_key, source, severity, payload_hash, cooldown_seconds):
        now = time.time()
        with closing(sqlite3.connect(self.path, timeout=10)) as db, db:
            db.execute("""
                INSERT INTO sentinel_deliveries
                    (dedup_key, source, severity, payload_hash, sent_at, cooldown_until, count)
                VALUES (?, ?, ?, ?, ?, ?, 1)
                ON CONFLICT(dedup_key) DO UPDATE SET
                    source=excluded.source, severity=excluded.severity, payload_hash=excluded.payload_hash,
                    sent_at=excluded.sent_at, cooldown_until=excluded.cooldown_until, count=count+1
                """, (dedup_key, source, severity, payload_hash, now, now + cooldown_seconds))

    def deliver(self, dedup_key, source, severity, payload_hash, cooldown_seconds, send) -> bool:
        # 同一键的并发请求和重叠的定时任务必须串行。分 16 组锁，避免网络等待占用闸门库写锁。
        lock = self.path.with_name(f"{self.path.name}.sentinel-{fingerprint(dedup_key)[0]}.lock")
        with lock.open("a") as handle:
            fcntl.flock(handle, fcntl.LOCK_EX)
            if not self.should_emit(dedup_key, payload_hash, cooldown_seconds):
                return False
            send()
            self.record_sent(dedup_key, source, severity, payload_hash, cooldown_seconds)
            return True
