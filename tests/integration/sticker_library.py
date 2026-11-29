#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 NKS Hub
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Check private sticker sync against disposable Nextcloud using acl_test's environment."""
import base64
from concurrent.futures import ThreadPoolExecutor
import hashlib
import struct
from urllib.parse import quote
import zlib
from uuid import uuid4

from acl_test import ADMIN, EXT, call, new_user, png
from sticker_placements import status

STICKERS = EXT + "/personal/stickers"
LIMIT = 2 * 1024 * 1024


def chunk(kind, value):
    return struct.pack(">I", len(value)) + kind + value + struct.pack(">I", zlib.crc32(kind + value))


def padded(length):
    image = png(3, 3)
    extra = chunk(b"stIk", bytes(length - len(image) - 12))
    return image[:-12] + extra + image[-12:]


def animated():
    header = chunk(b"IHDR", struct.pack(">IIBBBBB", 1, 1, 8, 6, 0, 0, 0))
    frames = []
    for index, color in enumerate((b"\xff\x00\x00\xff", b"\x00\x00\xff\xff")):
        frame = struct.pack(">IIIIIHHBB", index, 1, 1, 0, 0, 1, 10, 0, 0)
        frames.append(chunk(b"fcTL", frame))
        data = zlib.compress(b"\x00" + color)
        frames.append(chunk(b"IDAT", data) if index == 0 else chunk(b"fdAT", struct.pack(">I", 2) + data))
    return b"\x89PNG\r\n\x1a\n" + header + chunk(b"acTL", struct.pack(">II", 2, 0)) + b"".join(frames) + chunk(b"IEND", b"")


def exercise(owner, peer):
    cap = status(call("GET", "/ocs/v2.php/cloud/capabilities", owner), 200, "Capabilities")
    assert "user.stickerLibrary" in cap["capabilities"]["owntalk_extensions"]["features"]
    status(call("GET", STICKERS), 401, "Unauthenticated reads")
    assert status(call("GET", STICKERS, owner), 200, "Empty library") == {"items": []}
    saved = {}
    for image in [animated(), padded(LIMIT)]:
        digest = hashlib.sha256(image).hexdigest()
        path = STICKERS + "/" + digest
        payload = {"png": base64.b64encode(image).decode()}
        meta = {"id": digest, "size": len(image)}
        with ThreadPoolExecutor(max_workers=2) as pool:
            uploads = [pool.submit(call, "PUT", path, owner, payload) for _ in range(2)]
            for upload in uploads:
                assert status(upload.result(), 200, "Concurrent duplicate upload") == meta
        saved[digest] = len(image)
        received = status(call("GET", path, owner), 200, "Read original")
        assert received == dict(meta, **payload)
        status(call("GET", path, peer), 404, "Another account cannot read it")
        assert status(call("DELETE", path, peer), 200, "Another account deletes only its own copy") == {}
    actual = status(call("GET", STICKERS, owner), 200, "Both files remain")
    assert {m["id"]: m["size"] for m in actual["items"]} == saved
    assert status(call("GET", STICKERS, peer), 200, "Other collection is empty") == {"items": []}
    # The response to a write was lost. Another device changed the same item
    # before the first device retried. Replaying an acknowledged UUID reads
    # the current state without applying the old operation again.
    image = png(2, 3)
    digest = hashlib.sha256(image).hexdigest()
    path = STICKERS + "/" + digest
    old, remove, newer = [str(uuid4()) for _ in range(3)]
    put = {"png": base64.b64encode(image).decode(), "operationId": old}
    deleted = path + "?operationId=" + remove
    assert status(call("PUT", path, owner, put), 200, "First device saves")["saved"] is True
    assert status(call("DELETE", deleted, owner), 200, "Second device removes") == {"saved": False}
    assert status(call("PUT", path, owner, put), 200, "Retry after removal") == {
        "id": digest, "size": len(image), "saved": False}
    status(call("GET", path, owner), 404, "Old save leaves file removed")
    put["operationId"] = newer
    assert status(call("PUT", path, owner, put), 200, "New save")["saved"] is True
    assert status(call("DELETE", deleted, owner), 200, "Old removal retry after save") == {"saved": True}
    status(call("DELETE", path + "?operationId=" + newer, owner), 409, "Conflicting reuse of a write UUID")
    status(call("DELETE", path, owner), 200, "Clean up replay test")
    for image, code in [(padded(LIMIT + 1), 413), (b"not an image", 422)]:
        digest = hashlib.sha256(image).hexdigest()
        status(call("PUT", STICKERS + "/" + digest, owner, {"png": base64.b64encode(image).decode()}),
               code, "Reject invalid or oversized data")
    for digest in saved:
        for _ in range(2):
            assert status(call("DELETE", STICKERS + "/" + digest, owner), 200, "Idempotent deletion") == {}
        status(call("GET", STICKERS + "/" + digest, owner), 404, "Removed image")
    assert status(call("GET", STICKERS, owner), 200, "Library empty after deletion") == {"items": []}
    print("PASS private scope, concurrent and idempotent saves, APNG bytes, exact 2 MiB limit, delete response")


if __name__ == "__main__":
    accounts = []
    try:
        for label in ("sync", "peer"):
            accounts.append(new_user(label))
        exercise(*accounts)
    finally:
        for uid, _ in accounts:
            status(call("DELETE", "/ocs/v2.php/cloud/users/" + quote(uid, safe=""), ADMIN), 200, "Remove test user")
