#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 NKS Hub
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Check who gets the photo note signal on a disposable server with notify_push set up.

OT_QUEUE_CMD must print what arrives on the Redis channel, for example
  redis-cli --raw psubscribe '*notify_custom'
"""
import json
import os
import secrets
import subprocess
import threading
import time
from uuid import uuid4

from acl_test import ADMIN, EXT, TALK, add, call, new_user, room
from sticker_placements import CHAT, share_reply, status, upload_sticker

received = []


def listen(process):
    for line in process.stdout:
        if line.startswith("{"):
            received.append(json.loads(line))


def signalled(token):
    """User IDs in arrival order; 2 s is enough for a local Redis server."""
    time.sleep(2)
    return [event["user"] for event in received
            if event["message"] == "owntalk_photo_notes" and event["body"] == {"token": token}]


def photo(owner, token, filename):
    target = status(call("POST", f"{CHAT}/{token}", owner, {"message": "Look"}), 201, "Message")["id"]
    message, file = share_reply(owner, token, target, filename)
    return f"{EXT}/room/{token}/photo/{message}/{file}/notes"


def pin(account, notes):
    version = status(call("GET", notes, account), 200, "Discussion")["version"]
    status(call("POST", notes, account, {"version": version, "requestId": str(uuid4()), "x": 0.5, "y": 0.5, "body": "Here"}),
           200, "Pin")


def main():
    owner, member = new_user("sgowner"), new_user("sgmember")
    numeric = (str(10**9 + secrets.randbelow(10**9)), secrets.token_urlsafe(18))
    status(call("POST", "/ocs/v2.php/cloud/users", ADMIN, {"userid": numeric[0], "password": numeric[1]}), 200, "Numeric user")
    queue = subprocess.Popen(["bash", "-c", os.environ["OT_QUEUE_CMD"]], stdout=subprocess.PIPE, text=True, encoding="utf-8")
    threading.Thread(target=listen, args=(queue,), daemon=True).start()
    time.sleep(3)
    tokens = []
    try:
        filename, _ = upload_sticker(owner)
        group = room(owner, 2, "Signals")
        tokens.append(group)
        for user in (member, numeric):
            add(owner, group, user)
        notes = photo(owner, group, filename)
        pin(member, notes)
        assert sorted(signalled(group)) == sorted([owner[0], member[0], numeric[0]]), received

        received.clear()
        status(call("PUT", f"{TALK}/room/{group}/webinar/lobby", owner, {"state": 1}), 200, "Lobby on")
        pin(owner, notes)
        assert signalled(group) == [owner[0]], received
        print("PASS all members, numeric user ID as a string, lobby")

        st, made, _ = call("POST", f"{TALK}/room", owner, {"roomType": 2, "roomName": "Channel", "preset": "channel"})
        assert st == 201, f"Channel: {st}"
        channel = made["token"]
        tokens.append(channel)
        for user in (member, numeric):
            add(owner, channel, user)
        if call("GET", f"{TALK}/room/{channel}/participants", member)[0] != 403:
            print("SKIP channel: this Talk shows its participants to every member")
            return
        notes = photo(owner, channel, filename)
        [attendee] = [row["attendeeId"] for row in status(call("GET", f"{TALK}/room/{channel}/participants", owner), 200, "List")
                      if row["actorId"] == member[0]]
        status(call("PUT", f"{TALK}/room/{channel}/attendees/permissions", owner,
                    {"attendeeId": attendee, "method": "set", "permissions": 1 | 128}), 200, "Member may write")
        pin(member, notes)
        assert sorted(signalled(channel)) == sorted([owner[0], member[0], numeric[0]]), received
        print("PASS channel whose participants only moderators can list")
    finally:
        queue.terminate()
        for token in tokens:
            call("DELETE", f"{TALK}/room/{token}", owner)
        for user in (owner, member, numeric):
            call("DELETE", f"/ocs/v2.php/cloud/users/{user[0]}", ADMIN)


if __name__ == "__main__":
    main()
