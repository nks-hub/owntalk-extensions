#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 NKS Hub
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Check that `cleanup --all` leaves nothing behind. Run it alone: it deletes the data of every test."""
import base64
import hashlib
import os
import subprocess
from uuid import uuid4

from acl_test import ADMIN, EXT, TALK, add, call, new_user, room
from sticker_library import animated
from sticker_placements import CHAT, share_reply, status, upload_sticker


def main():
    owner, peer = new_user("caowner"), new_user("capeer")
    token = room(owner, 2, "Cleanup")
    try:
        add(owner, token, peer)
        checklist = "☑ List\n- [ ] One\n- [ ] Two"
        target = status(call("POST", f"{CHAT}/{token}", owner, {"message": checklist}), 201, "Checklist")["id"]
        filename, _ = upload_sticker(owner)
        message, file = share_reply(owner, token, target, filename)
        notes = f"{EXT}/room/{token}/photo/{message}/{file}/notes"
        version = status(call("GET", notes, owner), 200, "Discussion")["version"]
        status(call("POST", notes, owner, {"version": version, "requestId": str(uuid4()), "x": 0.5, "y": 0.5, "body": "Here"}),
               200, "Pin")
        status(call("PUT", f"{EXT}/personal/gifs/giphy/abc", owner, {"operationId": str(uuid4())}), 200, "GIF")
        image = animated()
        digest = hashlib.sha256(image).hexdigest()
        status(call("PUT", f"{EXT}/personal/stickers/{digest}", owner, {"png": base64.b64encode(image).decode()}), 200, "Sticker")
        boxes = f"{EXT}/room/{token}/checklist/{target}"
        revision = hashlib.sha256(checklist.encode()).hexdigest()
        status(call("PUT", boxes, peer, {"revision": revision, "item": 1, "checked": True}), 200, "Check an item")
        assert status(call("GET", boxes, owner), 200, "Checklist")["checked"] == [1]
        settings = f"{EXT}/room/{token}/settings"
        status(call("PATCH", settings, owner, {"settings": {"chat.accentColor": "#123456"}}, {"If-Match": '"r0"'}), 200, "Colour")

        subprocess.run(["bash", "-c", os.environ["OT_OCC_CMD"] + " owntalk-extensions:cleanup --all"], check=True)

        assert status(call("GET", notes, owner), 200, "The app stays enabled")["notes"] == []
        assert status(call("GET", f"{EXT}/personal/gifs", owner), 200, "GIFs") == {"items": []}
        assert status(call("GET", f"{EXT}/personal/stickers", owner), 200, "Stickers") == {"items": []}
        assert status(call("GET", boxes, owner), 200, "Checklist")["checked"] == []
        assert status(call("GET", settings, owner), 200, "Settings")["revision"] == 0
        print("PASS cleanup --all removes settings, notes, GIFs, stickers and checklists and keeps the app enabled")
    finally:
        call("DELETE", f"{TALK}/room/{token}", owner)
        for user in (owner, peer):
            call("DELETE", f"/ocs/v2.php/cloud/users/{user[0]}", ADMIN)


if __name__ == "__main__":
    main()
