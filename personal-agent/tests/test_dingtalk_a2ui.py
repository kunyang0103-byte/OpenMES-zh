import json
from email import policy
from email.parser import BytesParser

import pytest

from personal_agent.clients import ClientError
from personal_agent.dingtalk_a2ui import (
    CATALOG, DingTalkA2UIClient, build_alert_card, build_approval_card,
    build_confirm_form_card, build_status_update_delta, build_summary_card,
)
from . import local_api, synthetic


def cards():
    return [
        build_approval_card("s", "审批欠料", "待确认", "orange", "申请", [("数量", 2)], ["靠近工位"], "demo"),
        build_confirm_form_card("s", "核对合同", "确认", {"行数": 1},
                                [{"key": "note", "label": "备注", "value": "待核对"}], "demo"),
        build_alert_card("s", "交付异常", "warning", "核实", ["未到货"], "请跟进"),
        build_summary_card("s", "项目汇总", "采购", "更新", [{"title": "到货", "lines": ["已到货"]}]),
    ]


@pytest.mark.parametrize("index", range(4))
def test_messages(index):
    card = cards()[index]
    assert all(m["version"] == "v1.0" for m in card)
    assert card[0]["createSurface"] == {"surfaceId": "s", "catalogId": CATALOG}
    data, components = card[1]["updateDataModel"], card[2]["updateComponents"]
    assert data["surfaceId"] == components["surfaceId"] == "s"
    assert data["path"] == "/"
    nodes = {n["id"]: n for n in components["components"]}
    assert len(nodes) == len(components["components"])
    assert nodes["root"]["children"][0] == "title"
    assert nodes["root"]["component"] == "Column"
    assert sum(n["component"] == "Tag" for n in nodes.values()) == 1
    assert not any(n["component"] in ("Table", "Card") for n in nodes.values())
    referenced = set(nodes["root"]["children"])
    buttons = [n for n in nodes.values() if n["component"] == "Button"]
    assert len(buttons) == (2 if index < 2 else 0)
    for b in buttons:
        referenced.add(b["child"])
        assert b["action"]["event"]["context"]["action_id"] == "demo"
    assert referenced == nodes.keys() - {"root"}
    if index == 1:
        assert data["value"]["form"] == {"note": "待核对"}
        assert nodes["field0"]["value"]["path"] == "/form/note"
        assert nodes["confirm"]["action"]["event"]["context"]["fields"] == {"path": "/form"}


@pytest.mark.parametrize("kind", ["rtf", "pdf", "xlsx", "csv"])
def test_protocol_and_cache(kind, monkeypatch):
    token, media = synthetic(), synthetic()

    def respond(call):
        if call.path.endswith("accessToken"):
            return {"accessToken": token, "expireIn": 7200}
        if call.path.endswith("upload"):
            return {"errcode": 0, "media_id": media}
        if call.path.endswith("batchSend"):
            return {"processQueryKey": synthetic()}
        return {"success": True, "result": {"outTrackId": call.body["outTrackId"]}}

    with local_api(respond) as (base, calls):
        monkeypatch.setenv("HTTP_PROXY", "http://invalid.invalid")
        monkeypatch.setenv("NO_PROXY", "")
        app, secret = synthetic(), synthetic()
        ding = DingTalkA2UIClient(app, secret, api_base=base, oapi_base=base)
        assert ding.get_access_token() == token == ding.get_access_token()
        card = cards()[0]
        track = ding.send_a2ui_card("owner", card, "确认")["out_track_id"]
        delta = build_status_update_delta("s", "已完成", "green", "已处理")
        ding.update_a2ui_card(track, delta)
        name, raw = "合成文件." + kind, b"\x00\xff\r\nDEMO"
        ding.send_file_bytes("owner", name, raw, kind)
    assert [(r.method, r.path) for r in calls] == [
        ("POST", "/v1.0/oauth2/accessToken"), ("POST", "/v1.0/card/ai/instances/createAndDeliver"),
        ("PUT", "/v1.0/card/ai/instances/update"), ("POST", "/media/upload"),
        ("POST", "/v1.0/robot/oToMessages/batchSend")]
    auth, create, update, upload, send = calls
    assert auth.body == {"appKey": app, "appSecret": secret}
    assert all(r.headers["x-acs-dingtalk-access-token"] == token for r in [create, update, send])
    assert create.body["openSpaceId"] == "dtv1.card//im_robot.owner"
    assert create.body["protocolVersion"] == "1.0" and create.body["flowStatus"] == "PROCESSING"
    assert list(map(json.loads, create.body["a2uiMessages"])) == card
    assert update.body["outTrackId"] == track and update.body["outUpdateId"]
    assert update.body["flowStatus"] == "FINISH"
    assert list(map(json.loads, update.body["a2uiMessages"])) == delta
    edited = delta[0]["updateComponents"]["components"]
    assert [b["disabled"] for b in edited if b["component"] == "Button"] == [True, True]
    assert upload.query == {"type": ["file"], "access_token": [token]}
    msg = BytesParser(policy=policy.default).parsebytes(
        ("Content-Type: " + upload.headers["Content-Type"] + "\r\n\r\n").encode() + upload.raw)
    part, = msg.iter_parts()
    assert part.get_param("name", header="content-disposition") == "media"
    assert part.get_filename() == name and part.get_payload(decode=True) == raw
    assert send.body["userIds"] == ["owner"] and send.body["msgKey"] == "sampleFile"
    assert json.loads(send.body["msgParam"]) == {"mediaId": media, "fileName": name, "fileType": kind}


def test_delivery_rejection_and_filename():
    def respond(call):
        if call.path.endswith("accessToken"):
            return {"accessToken": synthetic()}
        return {"success": True, "result": {"deliverResults": [{"success": False}]}}

    with local_api(respond) as (base, calls):
        ding = DingTalkA2UIClient(synthetic(), synthetic(), api_base=base, oapi_base=base)
        with pytest.raises(ValueError):
            ding.send_file_bytes("owner", "bad\r\nname.pdf", b"demo", "pdf")
        assert not calls
        with pytest.raises(ClientError, match="投递未确认"):
            ding.send_a2ui_card("owner", cards()[0], "确认")
