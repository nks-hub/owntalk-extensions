#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 NKS Hub
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Check sticker placement ACL and attachment visibility against disposable Nextcloud + Talk."""
from __future__ import annotations

import json
from urllib.parse import quote

from acl_test import ADMIN, BASE, EXT, TALK, add, call, new_user, png, room

CHAT = "/ocs/v2.php/apps/spreed/api/v1/chat"
MAX_PLACEMENTS = 12


def status(result, expected, step):
    code, data, _ = result
    accepted = (expected,) if isinstance(expected, int) else expected
    assert code in accepted, f"{step}: expected HTTP {accepted}, got {code}"
    return data


def dav_path(account, file_path):
    segments = [account[0], *file_path.split("/")]
    return "/remote.php/dav/files/" + "/".join(quote(segment, safe="") for segment in segments)


def upload_sticker(owner):
    folder = "Sticker originals"
    filename = folder + "/sticker č. 1.png"
    status(call("MKCOL", dav_path(owner, folder), owner, raw_response=True), 201, "DAV original folder")
    image = png(4, 3)
    status(call("PUT", dav_path(owner, filename), owner, image, {"Content-Type": "image/png"}, raw_response=True),
           201, "DAV image upload")
    return filename, image


def share_reply(owner, token, target, filename):
    metadata = json.dumps({"messageType": "comment", "caption": "Sticker image", "replyTo": target})
    share = status(call("POST", "/ocs/v2.php/apps/files_sharing/api/v1/shares", owner,
                        {"shareType": 10, "shareWith": token, "path": "/" + filename, "talkMetaData": metadata}),
                   (200, 201), "Talk image sharing")
    file_id = int(share["file_source"])
    history = status(call("GET", f"{CHAT}/{token}?limit=25&lookIntoFuture=0&setReadMarker=0", owner),
                     200, "Talk history")
    reply = next(message for message in history if any(
        parameter.get("type") == "file" and str(parameter.get("id")) == str(file_id)
        for parameter in (message.get("messageParameters") or {}).values()
    ))
    assert reply["actorType"] == "users" and reply["actorId"] == owner[0]
    assert reply["parent"]["id"] == target and reply["token"] == token
    return reply["id"], file_id


def copy_sticker(owner, original_path, number):
    folder = original_path.rsplit("/", 1)[0]
    filename = f"{folder}/copy-{number}.png"
    status(call("COPY", dav_path(owner, original_path), owner,
                headers={"Destination": BASE + dav_path(owner, filename), "Overwrite": "F"}, raw_response=True),
           201, "Copy uploaded PNG")
    return filename


def message_ids(path, reader):
    data = status(call("GET", path, reader), 200, "Second participant lists placements")
    return {item["messageId"] for item in data["items"]}


def main():
    accounts = []
    token = None
    try:
        for label in ("stickerauthor", "stickerreader", "stickerother"):
            accounts.append(new_user(label))
        author, reader, outsider = accounts
        cap = status(call("GET", "/ocs/v2.php/cloud/capabilities", author), 200, "Capabilities")
        extension = cap["capabilities"]["owntalk_extensions"]
        assert "chat.stickerPlacements" in extension["features"]
        token = room(author, 2, "Sticker placement ACL")
        add(author, token, reader)
        # A moderator also needs to be the original author to move a sticker.
        members = status(call("GET", f"{TALK}/room/{token}/participants", author), 200, "Room members")
        attendee = next(item["attendeeId"] for item in members if item["actorId"] == reader[0])
        status(call("POST", f"{TALK}/room/{token}/moderators", author, {"attendeeId": attendee}), (200, 201), "Promote reader")
        first = status(call("POST", f"{CHAT}/{token}", author, {"message": "Sticker placement target"}),
                       (200, 201), "Talk target")["id"]
        wrong = status(call("POST", f"{CHAT}/{token}", author, {"message": "Other sticker target"}),
                       (200, 201), "Talk unrelated target")["id"]
        original_path, original_bytes = upload_sticker(author)
        source, file_id = share_reply(author, token, first, original_path)
        path = f"{EXT}/room/{token}/sticker/{source}"
        nearby = f"{EXT}/room/{token}/stickers?targetIds={first},{wrong}"
        delete = f"{path}?targetId={first}"
        geometry = {"targetId": first, "x": 0.35, "y": 0.65, "scale": 0.5, "rotation": -20}

        status(call("PUT", path, author, {**geometry, "targetId": wrong}), 404, "Wrong reply target")
        placed = status(call("PUT", path, author, geometry), 200, "Author placement")
        assert placed == {**geometry, "messageId": source, "fileId": file_id, "filePath": original_path, "canEdit": True}
        read = status(call("GET", nearby, reader), 200, "Second participant reads placement")
        assert len(read["items"]) == 1, "Recipient did not read the expected overlay"
        reader_placement = read["items"][0]
        reader_path = reader_placement["filePath"]
        assert not reader_path.startswith("/") and reader_path != original_path
        assert reader_placement == {**placed, "filePath": reader_path, "canEdit": False}
        received = status(call("GET", dav_path(reader, reader_path), reader, raw_response=True), 200, "Recipient DAV original")
        assert received == original_bytes, "Recipient did not download the original sticker bytes"
        status(call("PUT", path, reader, {**geometry, "x": 0.8}), 403, "Other moderator cannot move sticker")
        status(call("DELETE", delete, reader), 403, "Other moderator cannot remove sticker")
        status(call("GET", nearby, outsider), 404, "Outsider cannot list stickers")
        status(call("DELETE", delete, author), 200, "Author removes sticker")
        assert status(call("GET", nearby, reader), 200, "Second participant sees removed placement") == {"items": []}

        status(call("PUT", path, author, geometry), 200, "Author can place again")
        filled = {source}
        for number in range(1, MAX_PLACEMENTS):
            copy = copy_sticker(author, original_path, number)
            reply, _ = share_reply(author, token, first, copy)
            status(call("PUT", f"{EXT}/room/{token}/sticker/{reply}", author, geometry), 200, "Fill placement slot")
            filled.add(reply)
        assert len(filled) == MAX_PLACEMENTS and message_ids(nearby, reader) == filled

        copy = copy_sticker(author, original_path, MAX_PLACEMENTS)
        replacement, _ = share_reply(author, token, first, copy)
        replacement_path = f"{EXT}/room/{token}/sticker/{replacement}"
        status(call("PUT", replacement_path, author, geometry), 422, "Full target refuses another placement")
        status(call("DELETE", f"{CHAT}/{token}/{source}", author), (200, 204), "Delete original Talk attachment message")
        for account in (author, reader):
            context = status(call("GET", f"{CHAT}/{token}/{source}/context?limit=0", account),
                             200, "Read deleted attachment context")
            deleted, = context
            assert deleted["id"] == source and deleted["deleted"] is True
            assert deleted["messageType"] == "comment_deleted" and deleted["systemMessage"] == ""
        filled.remove(source)
        assert message_ids(nearby, reader) == filled
        status(call("PUT", replacement_path, author, geometry), 200, "Deleted source frees a placement slot")
        assert message_ids(nearby, reader) == filled | {replacement}
        status(call("DELETE", delete, author), 200, "Author clears hidden placement")
        print("PASS PNG reply, recipient DAV bytes, author ACL, placement cap and reuse after Talk deletion")
    finally:
        if token is not None:
            status(call("DELETE", f"{TALK}/room/{token}", accounts[0]), 200, "Delete test room")
        for uid, _ in reversed(accounts):
            status(call("DELETE", f"/ocs/v2.php/cloud/users/{quote(uid, safe='')}", ADMIN), 200, "Delete test user")


if __name__ == "__main__":
    main()
