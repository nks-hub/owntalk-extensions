# OwnTalk Extensions API (v1)

Base path: `/ocs/v2.php/apps/owntalk_extensions/api/v1`. Every request sends
`OCS-APIRequest: true` and `Accept: application/json`, and authenticates like any
other Nextcloud OCS call (app password via Basic auth). Responses use the
standard OCS envelope `{"ocs": {"meta": {...}, "data": ...}}`.

This document describes 0.12.1.

## Capability

`GET /ocs/v2.php/cloud/capabilities` contains, when the app is enabled and Talk
is available for the user:

```json
"owntalk_extensions": {
  "version": "0.12.1",
  "api": 1,
  "features": ["appearance.colors", "appearance.bubbles", "appearance.presets",
               "appearance.image", "composer.quickEmoji", "chat.stickerPlacements", "chat.stickerLayers"],
  "acl": "roles",
  "roomTypes": ["one2one", "group", "public"],
  "presets": ["aurora", "sunset", "forest", "ocean", "dots", "grid", "lavender", "peach", "mint", "nebula", "bokeh", "waves", "dunes", "topo", "stars", "confetti"],
  "limits": { "maxImageBytes": 10485760, "maxImageEdge": 2560 }
}
```

- No `owntalk_extensions` key: the app is not installed or not enabled. Clients
  hide every extension feature.
- `features` lists only what the server supports right now. `composer.quickEmoji`
  is missing when the server has no emoji support (PHP `intl`); `appearance.image`
  is missing when the server cannot decode images (PHP `gd`).
- `presets` are the background preset IDs the server accepts. The client draws
  them itself; a client that does not know an ID falls back to the theme.
- `limits.maxImageBytes` is the largest upload the server accepts;
  `limits.maxImageEdge` the longest edge after the server scales the image down.
  A reverse proxy in front of Nextcloud may set a lower body limit.
- `acl`: `roles` when the server can read Talk roles through the Talk OCS API,
  `membership` when it cannot. With `membership`, group and public conversations
  are read-only for everybody; one-to-one conversations stay editable. Without
  role data the server cannot tell a former one-to-one conversation (the other
  account was deleted) from a normal one, so the remaining participant can still
  edit it.
- `acl` describes the server configuration, not the outcome of each request. With
  `roles`, a request whose role lookup fails (no forwardable `Authorization`
  header, Talk API unreachable) gets `canEdit: false` and `aclSource: none`; it
  never falls back to the `membership` rules. Clients decide from
  `permissions.canEdit` in each document.

## Settings document

```json
{
  "schemaVersion": 1,
  "roomToken": "abc123xy",
  "revision": 3,
  "settings": {
    "chat.backgroundColor": "#1E3A5F",
    "chat.accentColor": null,
    "bubble.ownColor": "#2F6FEB",
    "bubble.ownTextColor": "#FFFFFF",
    "bubble.otherColor": null,
    "bubble.otherTextColor": null,
    "chat.backgroundPreset": null,
    "chat.backgroundImage": "9f2c…64 hex…",
    "composer.quickEmoji": "👍"
  },
  "fieldRevisions": { "chat.backgroundColor": 3, "bubble.ownColor": 2 },
  "permissions": { "canEdit": true, "aclSource": "talk-ocs" },
  "updatedBy": "alice",
  "updatedAt": 1794500000
}
```

- Colours are exactly `#RRGGBB`, upper case. `null` means "not set, use the
  client theme".
- `chat.backgroundPreset` is one of `presets` or `null`.
- `chat.backgroundImage` is the SHA-256 (64 lower-case hex) of the current
  background image or `null`. It is set only through the upload endpoint; `PATCH`
  can only clear it (`null`).
- Shared background precedence on the client: image, then preset, then colour.
- A conversation without stored settings returns `revision: 0`, all values
  `null` and empty `fieldRevisions`.
- `permissions.canEdit` is computed by the server for the caller.
- `updatedBy` is the user ID of the last writer or `null`.

## Endpoints

### `GET /room/{token}/settings`

- `200` with the document and header `ETag: "r{revision}-e1"` when the caller may
  edit, `"r{revision}-e0"` otherwise. The ETag covers the caller's permission, so a
  role change produces a new ETag even when the settings did not change. Clients
  treat it as opaque and send it back unchanged.
- `If-None-Match` with the current ETag → `304` without body. A weak `W/"…"`
  form (added by compressing proxies) is accepted.
- Role data used for `canEdit` on reads may be up to 15 s old; writes always ask
  Talk again.
- `404` when the conversation does not exist **or** the caller is not a regular
  participant. Both look the same.
- `400 invalid_token` when `{token}` does not match `^[a-z0-9]{4,64}$`.
- `403 source_mismatch` when the two membership sources disagree.
- `503 talk_unavailable` / `talk_incompatible` when Talk is missing or broken.

### `PATCH /room/{token}/settings`

Body (JSON merge patch over `settings` only):

```json
{ "settings": { "bubble.ownColor": "#2F6FEB", "composer.quickEmoji": null } }
```

Header `If-Match: "r{base}"` is required (`"r0"` for a conversation without
settings). `base` is the revision the user saw when they started editing, not
the latest one the client happens to have. `W/"r{base}"` is accepted.

| Status | `data.error` | Meaning |
| --- | --- | --- |
| 200 | – | Saved, new document and `ETag` |
| 400 | `invalid_json`, `unknown_field`, `invalid_value`, `invalid_token` | Rejected input |
| 403 | `field_forbidden` | Caller may not change these settings |
| 403 | `source_mismatch` | Membership sources disagree |
| 404 | `not_found` | Not a participant or no such conversation |
| 412 | `revision_conflict` | A changed field was modified after `base`; `data.current` holds the current document, `data.fields` the conflicting fields |
| 428 | `precondition_required` | `If-Match` missing or malformed |
| 503 | `talk_unavailable`, `talk_incompatible` | Talk missing or broken |

A write is all-or-nothing. Two writers changing different fields both succeed;
two writers changing the same field get a conflict.

### `PUT /room/{token}/settings/image`

Body: the raw image, `Content-Type: image/jpeg`, `image/png` or `image/webp`.
Header `If-Match: "r{base}"` as for `PATCH`; the upload changes the field
`chat.backgroundImage` and follows the same per-field conflict rule and the same
edit permission.

The server checks the type by content, rejects images over 8192 px on a side or
25 megapixels before decoding, applies the EXIF rotation, scales the longest edge
to `maxImageEdge`, and re-encodes as JPEG. Metadata such as EXIF and location is
not kept. The stored file is named by the SHA-256 of the re-encoded bytes, so the
same picture is stored once. Images no conversation uses any more are deleted by
the daily cleanup. WebP is accepted only when PHP's GD can decode it.

| Status | `data.error` | Meaning |
| --- | --- | --- |
| 200 | – | Saved; new document and `ETag` |
| 400 | `invalid_image` | Not decodable, too many pixels, or type and content differ |
| 403 | `field_forbidden` | Caller may not change these settings |
| 404 | `not_found` | Not a participant or no such conversation |
| 412 / 428 | as for `PATCH` | |
| 413 | `payload_too_large` | Body over `limits.maxImageBytes` |
| 415 | `unsupported_media_type` | Not JPEG, PNG or WebP |
| 507 | `quota_exceeded` | Background storage on this server is full (`image_quota_bytes`, default 1 GiB) |

### `GET /room/{token}/settings/image/{sha256}`

The current background image of the conversation as `image/jpeg`, for regular
participants only. `404` when `{sha256}` is not the conversation's current image
(even if the same image is used by another conversation the caller can see).
Headers: `ETag: "{sha256}"`, `Cache-Control: private, max-age=31536000,
immutable`, `X-Content-Type-Options: nosniff`. There is no public link.

## Who may edit (`acl: roles`)

| Conversation | Who may change settings |
| --- | --- |
| One-to-one | both participants |
| Former one-to-one, changelog | nobody |
| Note to self | the owner |
| Group / public | owner and moderators |
| Read-only group / public | owner and moderators |
| Federated | nobody |

With `occ config:app:set owntalk_extensions edit_policy --value=chat` any participant
with the Talk "chat" permission may also edit group and public conversations,
except while the lobby is on.

## Change signal

When `notify_push` is set up and Talk roles are available, `features` includes
`signal.notifyPush`. The flag does not promise delivery. The server sends custom
events to the conversation's local user accounts, except those who only followed
a public link. No event is sent when Talk's participant list is over 2 MiB. A settings `PATCH` or wallpaper upload sends the new
revision after the write succeeds.

```
owntalk_room_settings {"token":"<room token>","revision":<new revision>}
```

Since 0.12.0, after saving a new photo pin or reply, the server sends only the
room token. While the lobby is on, people waiting in it get no photo event.

```
owntalk_photo_notes {"token":"<room token>"}
```

The server attempts delivery even if Talk rejects the chat message. Failed
writes and repeated requests send no signal. On a photo event, use `GET` to
refresh the open discussion and visible photo summaries in that room. On a
settings event, read the settings again. In large conversations wait a random
moment first, up to a few seconds, so that all clients do not ask at once. Keep polling because delivery can
fail and older servers with `signal.notifyPush` only signal settings changes.

## Message tools (0.6.0)

Discover `chat.checklists` and `chat.unansweredReminders` in the capability's
`features` list. Both require a local conversation, an authenticated member
and a message visible to that member in Talk.

### Shared checklist

`GET /room/{token}/checklist/{id}` returns, for example,
`{"revision":"<sha256>","canEdit":true,"checked":[0,2]}`. Source text starts
with `☑ ` and a title of up to 120 Unicode code points. Each of the next 1 to
50 lines starts with `- [ ] ` and contains up to 200 code points of item text.
Titles and items must contain a non-whitespace character.

`PUT /room/{token}/checklist/{id}` accepts
`{"revision":"<sha256>","item":1,"checked":true}` and returns the same shape
as GET. The revision is the lowercase SHA-256 of the original message's UTF-8
bytes, including its line endings. After an edit, a stale revision returns
`409`. Each zero-based item is written independently. Checked items are
identified by their text and occurrence among identical labels, so renaming
the title or reordering distinct items preserves their state. A different
label starts unchecked unless it was previously checked in the same message.
Edits require permission to write in the conversation. In a read-only
conversation nobody can edit, moderators included.
An invalid index returns `400`, a denied edit `403`, and a hidden or invalid
checklist `404`. The limits are 120 GETs and 60 PUTs per user per minute.

### Reminder if unanswered

`PUT /room/{token}/followup/{id}` accepts `{"dueAt":1800000000,"threadId":0}`
for your own message in a direct conversation. In a Talk thread, pass its root
ID. The deadline is a Unix timestamp in seconds, in the future and within 366
days. A wrong scope or deadline returns `400`, and another author's message
returns `403`.

GET and PUT return `{"dueAt":<timestamp>}` while a reminder is pending or
`{"dueAt":null}` once another person has replied. DELETE cancels the caller's
reminder and returns `{"dueAt":null}`. Replies count through the deadline,
including the exact second. Read receipts, emoji reactions, your own messages
and replies in another thread do not count. Each participant sees only their
own reminders. The limits are 60 GETs and 30 PUTs or DELETEs per user per minute.

Nextcloud's background jobs deliver a Talk reminder pointing to the original
message. They check membership again before delivery. A failed check retries
after five minutes and is dropped if it still fails a day after the deadline.

## Settings rate limits

`GET` 120 and `PATCH` 30 requests per user per minute, image uploads 10 per user
per hour, image downloads 60 per user per minute. Unknown or inaccessible
tokens count towards Nextcloud's brute-force protection, so clients stop polling
a conversation after `404`.

## Personal GIFs, draft handoff and photo notes (0.7.0)

Check each feature in `features` before using its endpoints. All IDs generated
by clients for operations, draft versions, pins and replies are lowercase UUIDs.

### Favorite GIFs

The `personal.gifFavorites` capability exposes these routes for the authenticated
account. GET `/personal/gifs` returns the complete collection, most recently
saved first. Example response data:

```json
{"items":[{"provider":"giphy","id":"abc123","title":"Hello","subline":""}]}
```

PUT `/personal/gifs/giphy/{id}` with `{operationId,title,subline}` saves the GIF.
DELETE the same path with `?operationId=...` to remove it. Both return
`{"saved":true}` or `{"saved":false}` for the current state. Reuse the same
operation ID when retrying a request. A replay after a removal leaves the GIF
removed. Reusing an operation ID for a different change returns `409`.
IDs are alphanumeric, up to 100 characters. The two optional labels default
to empty strings and allow 200 characters each. The limit is 500 GIFs per
account. The client obtains previews through its existing Talk proxy.

### Draft handoff

Clients explicitly enable handoff before writing a draft. With
`personal.draftHandoff`, GET `/room/{token}/drafts/{threadId}` returns
`{"variants":[]}` or an array of `{id,baseId,text,replyTo}` inside `variants`.
Use thread ID 0 for the main chat. Other IDs must identify a visible Talk thread.

PUT `/room/{token}/drafts/{threadId}/{id}` with `{baseId,text,replyTo}` to
publish one immutable version. Use a new ID for each edit. For a new draft
pass `baseId:null`; for an edit pass the version that the author saw. A stale
but known base produces a sibling version. Unknown bases and rewrites of a
used ID return `409`. Text can contain 1 to 32,000 Unicode code points.
At most 32 variants may be active in one account, conversation and thread.

`replyTo` is the optional ID of a visible Talk message. A quote that becomes
inaccessible is returned as `null`; the draft text remains. DELETE the exact
version that was sent using the same path. PUT and DELETE return the current
variants for that scope. A repeated or delayed upload cannot resurrect a
deleted version. Removing the account erases its personal draft and GIF data.

### Discussions on photos

With `chat.photoNotes`, GET `/room/{token}/photo/{messageId}/{fileId}/notes`.
The message must contain that file among its Talk rich-object parameters.
The file must also be a readable image in the caller's Files. The response
contains `{version,canEdit,notes}`. A note has `{id,x,y,body,author,replies}`;
each reply has `{id,body,author}`. Posts written since 0.11.0 also have
`createdAt`, a Unix time in seconds. Authors are Nextcloud user IDs. The
version is the current file ETag without surrounding quotes. If your viewer
has cached a photo, send the optional `version` query parameter with the GET.
A mismatched version returns `409` and lost access returns `404`.

POST `{version,requestId,x,y,body}` to the notes path to pin a comment.
Coordinates are fractions from 0 to 1 of the displayed, orientation-corrected
image, measured from its top left before zoom and pan. POST
`{version,requestId,body}` to `.../notes/{noteId}/replies` to reply. Both
operations require chat write permission, which nobody has in a read-only
conversation, and return the same shape as GET.
The request ID becomes the pin or reply ID. Repeating it with the same data
returns the current discussion without duplicating it. Reusing the ID for
different data returns `409`. A file replacement starts a new discussion.
Each post allows 2,000 characters. Limits per photo version are 100 pins,
100 replies per pin and 256 posts overall. A new post beyond a limit returns
`422`. The discussion can still be read.

Since 0.11.0 a new pin or reply is also told to the conversation. The server
sends a Talk message as its author, with the caller's authorization, quoting
the photo message. `📍 2: text` is pin 2 and `💬 2: text` a reply to it, with
the text cut to 280 characters. The message has the reference ID
`owntalk-pin-{noteId}`, where `noteId` is the pin. Further posts by the same
author on the same photo within two minutes are added as lines to that
message, unless the author has edited or deleted it. A repeated request sends nothing. The post is kept when Talk does
not take the message.

With `chat.photoNotesSummary`, GET
`/room/{token}/photo-notes?photos=12:34,56:78` with up to 25 pairs of message
and file IDs. The response is `{items:[...]}` with one
`{messageId,fileId,version,pins,replies,last}` for every listed photo that
has a discussion on its current version. `last` is the newest post:
`{pinId,id,author,body,createdAt}`, where `pinId` equals `id` for a pin.
Photos the caller can no longer see are left out.

### Sticker placements

`chat.stickerPlacements` requires Talk role lookup and PHP GD. PUT
`/room/{token}/sticker/{messageId}` after Talk sends an image reply. Send
`{targetId,x,y,scale,rotation}` as JSON. `messageId` is the reply ID and
`targetId` is its quoted message ID.

`x` and `y` are the sticker centre measured from the target's top left
as fractions from 0 to 1. `scale` is the sticker width divided by the
target width, from 0.05 to 1. `rotation` is in degrees from -180 to 180.
Use a finite JSON number for each value.

The reply author can create or move a sticker. The reply must contain one
readable PNG. The server checks its contents and dimensions. The limit is
2 MiB and 1024 pixels per side. Each target holds up to 12 placements.
A deleted sticker reply frees its slot once Talk confirms the deletion. Files above the limits and a full target return
`422`. PUT returns `{messageId,targetId,fileId,filePath,x,y,scale,rotation,canEdit}`.

GET `/room/{token}/stickers?targetIds=12,34` returns `{items:[...]}`.
A request accepts up to 25 target IDs. `canEdit` tells the current caller
whether they may move or remove the sticker. A deleted or inaccessible
message, a withdrawn share, or a changed file version hides the placement.
`filePath` is the file's relative path in the caller's own Files, for example
`Talk/sticker.png`. Encode each path segment when building a request for
`/remote.php/dav/files/{callerUserId}/{filePath}` to load the original image.

The author can remove a placement with DELETE
`/room/{token}/sticker/{messageId}?targetId=12`. It returns `{}`.

### Stickers attached directly to a message

With `chat.stickerLayers`, a client can attach an image to a visible Talk message in a local room.
Use `/room/{token}/sticker-layers` as the base path, relative to the extension API.
The server stores the image and placement together. Creating a layer leaves Talk history and Files unchanged.

| Method | Path below the base | Request | Result |
| --- | --- | --- | --- |
| GET | `?targetIds=12,34` | Up to 25 visible message IDs | `{items:[...]}` in insertion order within each target |
| PUT | `/{targetId}/{id}` | `{digest,png,x,y,scale,rotation}` | Placement metadata |
| GET | `/{targetId}/{id}` | | `{digest,png}` |
| PUT | `/{targetId}/{id}/position` | `{x,y,scale,rotation}` | Updated placement metadata |
| DELETE | `/{targetId}/{id}` | | `{}` |

The client generates a lowercase UUID v4 for each placement. `digest` is the lowercase SHA-256 of the original PNG or APNG, and `png` is its standard base64 encoding. The same image limits apply as in the personal sticker collection. Each message holds up to 12 direct layers. Position and rotation use the units described above.

Metadata includes `id`, `targetId`, `digest`, `authorId`, `createdAt` (Unix seconds), the four position values, and `canEdit` for the current caller. Moving a layer preserves its position in the stacking order. A repeated create with the original payload returns its current position. A conflicting create returns 409. Replaying a create after deletion returns 404.

Reading a layer or its bytes requires current access to the target. The author can move or remove a layer while they have permission to send messages in the room, so not while it is read-only.

### Personal sticker collection

Clients with `user.stickerLibrary` can sync private PNG and animated PNG
stickers across devices signed in to the same account. This feature requires
PHP GD. It works independently of message sticker placement permissions.

GET `/personal/stickers` returns `{items:[{id,size}]}`. Each ID is the
lowercase SHA-256 digest of the original file. Sizes are in bytes. GET
`/personal/stickers/{id}` returns `{id,size,png}` with standard base64 data.
An unknown ID returns 404. A caller cannot read another user's collection.

PUT `/personal/stickers/{id}` with JSON `{png}` saves the original file and
returns `{id,size}`. Repeating the upload uses one slot. DELETE the same path
to remove the sticker from the caller's collection. A repeated DELETE also
returns an empty JSON object. Removing an account erases its collection.

A file may contain at most 2 MiB. Static PNGs allow 1024 pixels per side.
Animations allow 512 pixels per side and 32 frames. Invalid images and digest
mismatches return 422. Each account can store 96 files and 32 MiB in total.
Exceeding a byte or collection limit returns 413.

To retry across lost responses, pass an `operationId` UUID in the PUT body
or DELETE query. PUT then returns `{id,size,saved}`, including the size of the
submitted file. DELETE returns `{saved}`. Replaying an operation returns
the current membership without changing it again. Each new user action uses
a fresh UUID. Reusing a UUID for a different action or file returns 409.
