#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 NKS Hub
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Exercise direct sticker layers with real Talk messages on a disposable server."""
import base64
from concurrent.futures import ThreadPoolExecutor
import hashlib
from uuid import uuid4

from acl_test import ADMIN, EXT, TALK, add, call, new_user, room
from sticker_library import animated
from sticker_placements import CHAT, status


def history_ids(token, account):
    history = status(call("GET", f"{CHAT}/{token}?limit=100&lookIntoFuture=0&setReadMarker=0", account),
                     200, "Talk history")
    return [message["id"] for message in history]


def exercise(author, peer, outsider, token, target):
    path = f"{EXT}/room/{token}/sticker-layers"
    identifier = str(uuid4())
    layer = f"{path}/{target}/{identifier}"
    listing = f"{path}?targetIds={target}"
    before = history_ids(token, peer)
    image = animated()
    digest = hashlib.sha256(image).hexdigest()
    body = {"png": base64.b64encode(image).decode(), "digest": digest,
            "x": 0.3, "y": 0.6, "scale": 0.4, "rotation": -15}

    caps = status(call("GET", "/ocs/v2.php/cloud/capabilities", author), 200, "Capabilities")
    assert "chat.stickerLayers" in caps["capabilities"]["owntalk_extensions"]["features"]
    assert status(call("GET", listing, peer), 200, "Empty layers") == {"items": []}
    status(call("PUT", layer, author, {**body, "digest": "0" * 64}), 422, "Wrong image digest")
    status(call("PUT", layer, author, {**body, "scale": 1.1}), 400, "Invalid geometry")
    status(call("PUT", layer.replace(identifier, "bad"), author, body), 400, "Invalid placement ID")
    status(call("PUT", layer, outsider, body), 404, "Nonmember cannot attach")
    with ThreadPoolExecutor(max_workers=2) as pool:
        placed, retry = pool.map(lambda _: status(call("PUT", layer, author, body), 200, "Concurrent placement"), range(2))
    assert placed == retry
    assert isinstance(placed["createdAt"], int) and placed["createdAt"] > 0
    assert placed == {"id": identifier, "targetId": target, "authorId": author[0], "canEdit": True,
                      "createdAt": placed["createdAt"], **{key: value for key, value in body.items() if key != "png"}}
    assert status(call("GET", listing, peer), 200, "Room member lists placement") == {
        "items": [{**placed, "canEdit": False}]}
    assert status(call("GET", layer, peer), 200, "Recipient receives original APNG") == {
        "png": body["png"], "digest": digest}
    for account in (author, peer):
        assert status(call("GET", f"{EXT}/personal/stickers", account), 200, "Personal collection") == {"items": []}
    for request in (("GET", listing, None), ("GET", layer, None), ("PUT", layer + "/position", body), ("DELETE", layer, None)):
        method, route, payload = request
        status(call(method, route, outsider, payload), 404, "Nonmember cannot access placement")
    status(call("PUT", layer + "/position", peer, body), 403, "Only author can move")
    status(call("DELETE", layer, peer), 403, "Only author can remove")
    second = str(uuid4())
    other = f"{path}/{target}/{second}"
    status(call("PUT", other, peer, body), 200, "Identical image, second placement")
    status(call("PUT", layer + "/position", author, {**body, "x": 0.75}), 200, "Author moves")
    assert status(call("PUT", layer, author, body), 200, "Delayed create keeps move")["x"] == 0.75
    status(call("PUT", layer, author, {**body, "x": 0.9}), 409, "Reused UUID with changed body")
    items = status(call("GET", listing, peer), 200, "Stable stacking order")["items"]
    assert [item["id"] for item in items] == [identifier, second]
    assert [item["canEdit"] for item in items] == [False, True]
    for _ in range(10):
        status(call("PUT", f"{path}/{target}/{uuid4()}", author, body), 200, "Fill placement limit")
    status(call("PUT", f"{path}/{target}/{uuid4()}", author, body), 422, "Twelve layers per message")
    status(call("DELETE", layer, author), 200, "Remove one placement")
    status(call("DELETE", layer, author), 200, "Repeat delete")
    status(call("PUT", layer, author, body), 404, "Old create cannot resurrect removed layer")
    status(call("GET", layer, peer), 404, "Deleted placement bytes are inaccessible")
    assert status(call("GET", other, peer), 200, "Second placement retains shared bytes")["png"] == body["png"]
    assert history_ids(token, peer) == before, "A sticker operation changed Talk history"
    status(call("DELETE", f"{CHAT}/{token}/{target}", author), (200, 204), "Delete target message")
    assert status(call("GET", listing, peer), 200, "Deleted target hides list") == {"items": []}
    status(call("GET", other, peer), 404, "Deleted target hides image")
    print(f"PASS APNG, concurrent retries, ACL, 12 layers, order, deletion. Talk history before/after: {len(before)}/{len(before)}")


if __name__ == "__main__":
    accounts = []
    token = None
    try:
        for label in ("author", "peer", "outsider"):
            accounts.append(new_user(label))
        author, peer, outsider = accounts
        token = room(author, 2, "Sticker layers")
        add(author, token, peer)
        target = status(call("POST", f"{CHAT}/{token}", author, {"message": "Image goes on this message"}),
                        (200, 201), "Target message")["id"]
        exercise(author, peer, outsider, token, target)
    finally:
        if token is not None:
            status(call("DELETE", f"{TALK}/room/{token}", accounts[0]), 200, "Remove test room")
        for account in reversed(accounts):
            status(call("DELETE", f"/ocs/v2.php/cloud/users/{account[0]}", ADMIN), 200, "Remove test account")
