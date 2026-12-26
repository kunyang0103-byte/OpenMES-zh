import json
import sqlite3
from concurrent.futures import ThreadPoolExecutor
from threading import Barrier

import pytest

from personal_agent.gate_store import GateStore


@pytest.fixture
def gate(tmp_path):
    return GateStore(tmp_path / "state.sqlite3")


def prepare(gate, user="owner", **kwargs):
    return gate.create_pending("openmes.approve_shortage", "openmes", "DEMO", user,
                               {"shortage_id": 7}, **kwargs)


def events(gate):
    with sqlite3.connect(gate.db_path) as db:
        return [(event, json.loads(detail)) for event, detail in
                db.execute("SELECT event_type,detail_json FROM audit_logs ORDER BY id")]


def test_persist_claim_and_replay(gate):
    action = prepare(gate)
    assert action.expires_at - action.created_at == 7200
    assert action.payload["shortage_id"] == 7
    assert len(action.preview_sha256) == 64
    second = GateStore(gate.db_path)
    assert second.get(action.action_id) == action
    ok, _, row = second.claim_for_commit(action.action_id, "owner", "已核对")
    assert ok and row.status == "COMMITTING"
    assert not gate.claim_for_commit(action.action_id, "owner")[0]
    assert not gate.cancel(action.action_id, "owner")[0]
    second.mark_committed(action.action_id)
    assert gate.get(action.action_id).decision_note == "已核对"
    assert gate.get(action.action_id).status == "COMMITTED"
    assert not gate.claim_for_commit(action.action_id, "owner")[0]
    assert [e for e, _ in events(gate)] == ["PREPARED", "COMMITTING", "DENIED", "DENIED", "COMMITTED", "DENIED"]


def test_owner_isolation_cancel_and_audit(gate):
    a, b = prepare(gate), prepare(gate, "other")
    assert gate.list_pending("owner") == [a]
    assert gate.get_latest_pending(expected_user_id="other") == b
    assert gate.get_latest_pending(action_type="unknown") is None
    assert not gate.claim_for_commit(a.action_id, "other")[0]
    assert not gate.cancel(a.action_id, "other")[0]
    assert gate.get(a.action_id).status == "PENDING"
    assert gate.cancel(a.action_id, "owner", "取消")[0]
    assert gate.get(a.action_id).status == "CANCELLED"
    assert not gate.claim_for_commit(a.action_id, "owner")[0]
    assert not gate.claim_for_commit("unknown", "owner")[0]
    assert sum(e == "DENIED" for e, _ in events(gate)) == 4


@pytest.mark.parametrize("method", ["claim_for_commit", "cancel", "list_pending"])
def test_expired(gate, method):
    action = prepare(gate, ttl_minutes=0)
    if method == "list_pending":
        assert gate.list_pending() == []
    else:
        assert not getattr(gate, method)(action.action_id, "owner")[0]
    assert gate.get(action.action_id).status == "EXPIRED"
    assert gate.get_latest_pending() is None
    assert sum(e == "EXPIRED" for e, _ in events(gate)) == 1


def test_failed_is_terminal(gate):
    key = prepare(gate).action_id
    with pytest.raises(ValueError):
        gate.mark_committed(key)
    assert gate.claim_for_commit(key, "owner")[0]
    gate.mark_failed(key, "回执丢失")
    with pytest.raises(ValueError):
        gate.mark_committed(key)
    assert gate.get(key).status == "FAILED"
    assert not gate.claim_for_commit(key, "owner")[0]


def test_competing_process_connections(gate):
    key = prepare(gate).action_id
    start = Barrier(12)

    def compete(_):
        store = GateStore(gate.db_path)
        start.wait(timeout=10)
        return store.claim_for_commit(key, "owner")[0]

    with ThreadPoolExecutor(max_workers=12) as pool:
        assert sum(pool.map(compete, range(12))) == 1
    assert sum(e == "COMMITTING" for e, _ in events(gate)) == 1


def test_audit_and_claim_are_atomic(gate):
    key = prepare(gate).action_id
    with sqlite3.connect(gate.db_path) as db:
        db.execute("""CREATE TRIGGER no_audit BEFORE INSERT ON audit_logs
                   BEGIN SELECT RAISE(ABORT, '不可写'); END""")
    with pytest.raises(sqlite3.IntegrityError):
        gate.claim_for_commit(key, "owner")
    assert gate.get(key).status == "PENDING"
