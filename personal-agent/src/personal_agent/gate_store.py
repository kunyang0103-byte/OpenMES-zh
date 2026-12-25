"""SQLite 持久化待办。领取后永不自动重试，结果不明的写入须人工核对。"""

import hashlib
import json
import math
import secrets
import sqlite3
import time
from contextlib import contextmanager
from dataclasses import dataclass
from pathlib import Path


def _json(value):
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":"), allow_nan=False)


@dataclass(frozen=True, slots=True)
class PendingAction:
    action_id: str
    action_type: str
    system: str
    target_ref: str
    expected_user_id: str
    out_track_id: str
    surface_id: str
    payload_json: str
    preview_sha256: str
    status: str
    created_at: float
    expires_at: float
    decided_at: float | None
    decision_note: str

    @property
    def payload(self) -> dict:
        return json.loads(self.payload_json)


class GateStore:
    def __init__(self, db_path: Path | str):
        self.db_path = Path(db_path).expanduser()
        self.db_path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
        self.db_path.touch(mode=0o600, exist_ok=True)
        with self._transaction() as db:
            db.execute("""
                CREATE TABLE IF NOT EXISTS pending_actions (
                    action_id TEXT PRIMARY KEY, action_type TEXT NOT NULL, system TEXT NOT NULL,
                    target_ref TEXT NOT NULL, expected_user_id TEXT NOT NULL,
                    out_track_id TEXT NOT NULL, surface_id TEXT NOT NULL, payload_json TEXT NOT NULL,
                    preview_sha256 TEXT NOT NULL, status TEXT NOT NULL CHECK (status IN
                        ('PENDING','COMMITTING','COMMITTED','FAILED','EXPIRED','CANCELLED')),
                    created_at REAL NOT NULL, expires_at REAL NOT NULL, decided_at REAL,
                    decision_note TEXT NOT NULL DEFAULT ''
                )""")
            db.execute("""CREATE INDEX IF NOT EXISTS pending_lookup ON pending_actions
                       (status, expected_user_id, created_at DESC)""")
            db.execute("""
                CREATE TABLE IF NOT EXISTS audit_logs (
                    id INTEGER PRIMARY KEY, event_type TEXT NOT NULL, actor TEXT NOT NULL,
                    target_ref TEXT NOT NULL, detail_json TEXT NOT NULL, created_at REAL NOT NULL
                )""")

    @contextmanager
    def _transaction(self, *, write=True):
        db = sqlite3.connect(self.db_path, timeout=10, isolation_level=None)
        db.row_factory = sqlite3.Row
        try:
            with db:
                db.execute("BEGIN IMMEDIATE" if write else "BEGIN")
                yield db
        finally:
            db.close()

    @staticmethod
    def _audit(db, event, actor, target, detail):
        db.execute("""INSERT INTO audit_logs(event_type,actor,target_ref,detail_json,created_at)
                   VALUES(?,?,?,?,?)""", (event, actor, target, _json(detail), time.time()))

    def record_audit(self, event_type, actor, target_ref, detail):
        with self._transaction() as db:
            self._audit(db, event_type, actor, target_ref, detail)

    @staticmethod
    def _get(db, action_id):
        row = db.execute("SELECT * FROM pending_actions WHERE action_id=?", (action_id,)).fetchone()
        return PendingAction(**row) if row else None

    def get(self, action_id) -> PendingAction | None:
        with self._transaction(write=False) as db:
            return self._get(db, action_id)

    def create_pending(self, action_type: str, system: str, target_ref: str, expected_user_id: str,
                       payload: dict, out_track_id="", surface_id="", preview_sha256="",
                       ttl_minutes=120, *, action_id=None) -> PendingAction:
        if not all(isinstance(v, str) and v.strip() for v in
                   (action_type, system, target_ref, expected_user_id)):
            raise ValueError("待办类型、来源、目标与确认人不能为空")
        if not isinstance(payload, dict) or not math.isfinite(ttl_minutes):
            raise ValueError("待办参数或时效无效")
        action_id = action_id or secrets.token_hex(16)
        raw = _json(payload)
        digest = preview_sha256 or hashlib.sha256(raw.encode()).hexdigest()
        with self._transaction() as db:
            now = time.time()
            db.execute("""INSERT INTO pending_actions
                (action_id,action_type,system,target_ref,expected_user_id,out_track_id,surface_id,
                 payload_json,preview_sha256,status,created_at,expires_at)
                VALUES (?,?,?,?,?,?,?,?,?,'PENDING',?,?)""",
                (action_id, action_type, system, target_ref, expected_user_id, out_track_id,
                 surface_id, raw, digest, now, now + ttl_minutes * 60))
            self._audit(db, "PREPARED", system, target_ref,
                        {"action_id": action_id, "type": action_type, "preview_sha256": digest})
            return self._get(db, action_id)

    def _pending(self, user, action_type=None, *, latest=False):
        with self._transaction() as db:
            now = time.time()
            expired = db.execute("""UPDATE pending_actions SET status='EXPIRED', decided_at=?
                WHERE status='PENDING' AND expires_at<=? RETURNING action_id, target_ref""", (now, now))
            for row in expired:
                self._audit(db, "EXPIRED", "system", row["target_ref"], {"action_id": row["action_id"]})
            sql = "SELECT * FROM pending_actions WHERE status='PENDING'"
            values = []
            if user is not None:
                sql += " AND expected_user_id=?"
                values.append(user)
            if action_type is not None:
                sql += " AND action_type=?"
                values.append(action_type)
            sql += " ORDER BY created_at DESC, rowid DESC"
            if latest:
                sql += " LIMIT 1"
            return [PendingAction(**row) for row in db.execute(sql, values)]

    def get_latest_pending(self, action_type=None, expected_user_id=None) -> PendingAction | None:
        return next(iter(self._pending(expected_user_id, action_type, latest=True)), None)

    def list_pending(self, expected_user_id=None) -> list[PendingAction]:
        return self._pending(expected_user_id)

    def _decide(self, action_id, operator, note, status):
        with self._transaction() as db:
            action = self._get(db, action_id)
            now = time.time()
            detail = {"action_id": action_id, "requested": status}
            if not action:
                reason = "待办不存在"
            elif action.status != "PENDING":
                reason = "待办已过期" if action.status == "EXPIRED" else "待办已处理或正在执行"
            elif action.expires_at <= now:
                db.execute("""UPDATE pending_actions SET status='EXPIRED', decided_at=?
                           WHERE action_id=? AND status='PENDING'""", (now, action_id))
                self._audit(db, "EXPIRED", operator, action.target_ref, detail)
                reason = "待办已过期"
            elif not operator or action.expected_user_id != operator:
                reason = "当前操作人无权处理此待办"
            else:
                updated = db.execute("""UPDATE pending_actions SET status=?, decided_at=?, decision_note=?
                    WHERE action_id=? AND status='PENDING'""", (status, now, note, action_id))
                if updated.rowcount == 1:
                    self._audit(db, status, operator, action.target_ref, {**detail, "note": note})
                    return True, "已领取" if status == "COMMITTING" else "已取消", self._get(db, action_id)
                reason = "待办状态已变化"
            self._audit(db, "DENIED", operator or "", action.target_ref if action else action_id,
                        {**detail, "reason": reason})
            return False, reason, None

    def claim_for_commit(self, action_id, operator_user_id, note="") -> tuple[bool, str, PendingAction | None]:
        return self._decide(action_id, operator_user_id, note, "COMMITTING")

    def cancel(self, action_id, operator_user_id, note=""):
        return self._decide(action_id, operator_user_id, note, "CANCELLED")

    def _finish(self, action_id, status, note):
        with self._transaction() as db:
            row = db.execute("""UPDATE pending_actions SET status=?,
                decision_note=CASE WHEN ?='' THEN decision_note ELSE ? END
                WHERE action_id=? AND status='COMMITTING'
                RETURNING expected_user_id, target_ref""", (status, note, note, action_id)).fetchone()
            self._audit(db, status if row else "DENIED", row["expected_user_id"] if row else "system",
                        row["target_ref"] if row else action_id,
                        {"action_id": action_id, "requested": status, "note": note})
        if not row:
            raise ValueError("只有执行中的待办可以结束")

    def mark_committed(self, action_id, note=""):
        self._finish(action_id, "COMMITTED", note)

    def mark_failed(self, action_id, error=""):
        self._finish(action_id, "FAILED", error)
