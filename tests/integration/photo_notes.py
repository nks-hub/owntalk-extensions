#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 NKS Hub
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Check photo notes, their summary and their Talk messages on a disposable server."""
from concurrent.futures import ThreadPoolExecutor
from uuid import uuid4

from acl_test import ADMIN, EXT, TALK, add, call, new_user, room
from sticker_placements import CHAT, share_reply, status, upload_sticker


def history(token, account):
    return status(call("GET", f"{CHAT}/{token}?limit=100&lookIntoFuture=0&setReadMarker=0", account), 200, "Talk history")


def announcements(token, account):
    return [message for message in history(token, account) if message["referenceId"].startswith("owntalk-pin-")]


def exercise(author, peer, outsider, token, message, file):
    notes = f"{EXT}/room/{token}/photo/{message}/{file}/notes"
    summary = f"{EXT}/room/{token}/photo-notes?photos={message}:{file}"
    caps = status(call("GET", "/ocs/v2.php/cloud/capabilities", author), 200, "Capabilities")
    assert "chat.photoNotesSummary" in caps["capabilities"]["owntalk_extensions"]["features"]
    assert status(call("GET", summary, peer), 200, "Empty summary") == {"items": []}
    status(call("GET", f"{EXT}/room/{token}/photo-notes?photos=x", peer), 400, "Malformed pairs")
    status(call("GET", summary, outsider), 404, "Nonmember cannot read the summary")

    version = status(call("GET", notes, author), 200, "Empty discussion")["version"]
    first, second, reply = (str(uuid4()) for _ in range(3))
    pin = {"version": version, "requestId": first, "x": 0.25, "y": 0.5, "body": "Too narrow"}
    status(call("POST", notes, author, pin), 200, "First pin")
    status(call("POST", notes, author, pin), 200, "Repeated request")
    [told] = announcements(token, peer)
    assert told["message"] == "📍 1: Too narrow" and told["referenceId"] == f"owntalk-pin-{first}"
    assert (told["actorId"], told["parent"]["id"]) == (author[0], message)

    status(call("POST", notes, author, {**pin, "requestId": second, "body": "And here"}), 200, "Second pin")
    [joined] = announcements(token, peer)
    assert joined["id"] == told["id"] and joined["message"] == "📍 1: Too narrow\n📍 2: And here"

    status(call("POST", f"{notes}/{second}/replies", peer, {"version": version, "requestId": reply, "body": "Fixed"}),
           200, "Reply by the other member")
    newest = announcements(token, author)[0]
    assert (newest["actorId"], newest["message"]) == (peer[0], "💬 2: Fixed")
    assert newest["referenceId"] == f"owntalk-pin-{second}"

    for account in (author, peer):
        [item] = status(call("GET", summary, account), 200, "Summary")["items"]
        assert (item["messageId"], item["fileId"], item["version"]) == (message, file, version)
        assert (item["pins"], item["replies"]) == (2, 1)
        assert (item["last"]["pinId"], item["last"]["id"], item["last"]["author"]) == (second, reply, peer[0])
        assert item["last"]["createdAt"] > 0

    status(call("PUT", f"{CHAT}/{token}/{newest['id']}", peer, {"message": "Edited by hand"}), (200, 202), "Edit the message")
    status(call("POST", f"{notes}/{second}/replies", peer,
                {"version": version, "requestId": str(uuid4()), "body": f"Ask @{author[0]}"}), 200, "Reply after an edit")
    status(call("POST", f"{notes}/{second}/replies", peer,
                {"version": version, "requestId": str(uuid4()), "body": "Done"}), 200, "Reply after a mention")
    latest, edited = announcements(token, author)[:2]
    assert edited["message"] == "Edited by hand", "A message changed by its author stays as it is"
    assert latest["message"].startswith("💬 2: Ask {mention-") and latest["message"].endswith("}\n💬 2: Done")

    def together(text):
        return status(call("POST", notes, author, {**pin, "requestId": str(uuid4()), "body": text}), 200, "Pins at once")
    with ThreadPoolExecutor(max_workers=4) as pool:
        list(pool.map(together, ["Left", "Right", "Top", "Bottom"]))
    told_texts = "\n".join(message["message"] for message in announcements(token, peer))
    assert all(told_texts.count(f": {text}") == 1 for text in ("Left", "Right", "Top", "Bottom")), told_texts

    status(call("PUT", f"{TALK}/room/{token}/read-only", author, {"state": 1}), 200, "Read-only conversation")
    assert status(call("GET", notes, author), 200, "Moderator reads")["canEdit"] is False
    status(call("POST", notes, author, {**pin, "requestId": str(uuid4())}), 403, "Moderator cannot pin there")
    status(call("PUT", f"{TALK}/room/{token}/read-only", author, {"state": 0}), 200, "Writable again")

    status(call("DELETE", f"{CHAT}/{token}/{newest['id']}", peer), (200, 202), "Delete the told message")
    assert status(call("GET", summary, author), 200, "Notes outlive it")["items"][0]["replies"] == 3
    status(call("DELETE", f"{CHAT}/{token}/{message}", author), (200, 202), "Delete the photo message")
    assert status(call("GET", summary, peer), 200, "Deleted photo is left out") == {"items": []}
    print("PASS pins, replies, summary, joined message, manual edit, pins at once, read-only, repeated request, ACL, deletion")


def main():
    users = [new_user(name) for name in ("pnauthor", "pnpeer", "pnoutsider")]
    author, peer, outsider = users
    token = room(author, 2, "Photo notes")
    try:
        add(author, token, peer)
        target = status(call("POST", f"{CHAT}/{token}", author, {"message": "Look"}), 201, "Message")["id"]
        filename, _ = upload_sticker(author)
        message, file = share_reply(author, token, target, filename)
        exercise(author, peer, outsider, token, message, file)
    finally:
        call("DELETE", f"{TALK}/room/{token}", author)
        for user in users:
            call("DELETE", f"/ocs/v2.php/cloud/users/{user[0]}", ADMIN)


if __name__ == "__main__":
    main()
