# Changelog

All notable changes to this project are documented in this file. The format is
based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## 0.12.1 - 2026-12-25

- A Talk message about a photo note that its author has edited by hand is no longer overwritten. The next pin or reply gets its own message.
- Pins and replies sent at the same moment all appear in the conversation. A post is not announced twice when Talk saves the message but answers too late.
- Change signals reach accounts whose user ID consists of digits, members of Talk 25 channels, and conversations with more than 1,000 users.
- While the lobby is on, the photo note signal goes only to people who can enter.
- The Talk message about a photo note is sent before the signal, so an unreachable Redis server no longer delays it. The participant list has 3 seconds to load, up from 1.
- `signal.notifyPush` is listed only after `occ notify_push:setup`.
- In a read-only conversation, moderators can no longer add photo notes, stickers or checked items. They can still change the conversation settings.
- `occ owntalk-extensions:cleanup --all` also deletes drafts, favorite GIFs, photo notes, stickers, checklists and reminders. It leaves the app enabled.
- Failed signals and announcements are logged as warnings.

## 0.12.0 - 2026-12-15

- When you add a pin or reply to a photo, `notify_push` can now tell other devices to refresh the discussion. The `owntalk_photo_notes` event contains only the room token.
- Each new post triggers one event, even when Talk combines several posts into one message or rejects the message. Retrying a saved post sends no extra event. Clients keep polling, because a signal can get lost.

## 0.11.0 - 2026-12-14

- A new pin or reply on a photo is told to the conversation with a Talk message from its author. It quotes the photo, so people on the web and in other Talk clients see it too. Posts within two minutes are joined into one message.
- `GET /room/{token}/photo-notes` returns the number of pins and replies and the newest post for up to 25 photos, so a client can show them in the conversation.
- Pins and replies carry the time they were written.

## 0.10.0 - 2026-11-29

- Place a PNG or an animated PNG directly on a Talk message. Members can see the original image, and its author can move or remove it.

## 0.9.0 - 2026-11-29

- Sync private PNG and animated PNG sticker collections across devices signed in to one account.

## 0.8.0 - 2026-11-29

- Place an image reply on the Talk message it quotes. Its author can move or remove it.

## 0.7.0 - 2026-11-27

- Synchronize favorite GIFs across devices signed into one account.
- Transfer a draft with its quote and keep concurrent edits as separate versions.
- Attach pins and discussion replies to a specific version of a shared photo.
- Share checklist state on Talk messages. Independent item edits are merged.
- Set a private reminder for an unanswered message in a direct conversation
  or thread. Talk delivers it when no other person replies by the deadline.

## 0.5.0 - 2026-11-13

### Added

- Ten more wallpaper presets: `lavender`, `peach`, `mint`, `nebula`, `bokeh`,
  `waves`, `dunes`, `topo`, `stars` and `confetti`. Clients that do not know an
  ID show the theme instead.

## 0.4.0 - 2026-11-13

### Added

- After every change the app signals all users of the conversation through the
  `notify_push` app, when it is installed: the frame
  `owntalk_room_settings {"token":"...","revision":n}` lets OwnTalk read the new
  settings at once instead of on its next poll. The capability lists
  `signal.notifyPush` when the signal is available.

## 0.3.0 - 2026-11-13

### Added

- Preset wallpapers: `chat.backgroundPreset` with the IDs listed in the
  capability.
- Background photos: `PUT /room/{token}/settings/image` and
  `GET /room/{token}/settings/image/{sha256}`. Uploads are checked by content,
  limited to 10 MiB and 25 megapixels, rotated by EXIF, scaled to 2560 px and
  re-encoded as JPEG without metadata. Storage is capped by `image_quota_bytes`.
- The daily cleanup and `occ owntalk-extensions:cleanup` delete photos no
  conversation uses; `--all` deletes every photo.
- The daily cleanup also forgets writers whose accounts were deleted while the
  app was disabled.

### Fixed

- With Talk roles configured, a failed role lookup no longer falls back to the
  membership rules, which let the remaining member of a former one-to-one
  conversation edit it.
- Removing a deleted user from "last changed by" moves the revision on, so a
  cached `ETag` no longer hides the change.
- A write that loses every retry to unrelated edits reports only the fields that
  really conflict.
- Colours with a trailing newline are rejected.
- Quick emoji are checked against the Unicode Emoji properties: symbols such as
  U+221E are rejected, emoji such as U+3030 are accepted.
- The App Store description states that the caller's `Authorization` header is
  forwarded to the server's own Talk API.

## 0.2.0 - unreleased

### Changed

- The settings ETag includes the caller's permission, so a role change is not
  hidden behind `304`. Weak ETags are accepted.
- Role lookups bypass the outgoing proxy and are accepted only for the calling
  user; reads may reuse a role result for 15 s, writes never do.
- Editing with `edit_policy=chat` is not possible while the lobby is on.
- Quick emoji values with letters, bidi or zero-width characters are rejected.
- `GET` is rate limited.

### Added

- Deleted users are removed from "last changed by".
- Daily cleanup of settings of deleted conversations and
  `occ owntalk-extensions:cleanup [--all]`.

## 0.1.0 - unreleased

### Added

- Shared conversation settings: chat background and accent colour, bubble
  colours, quick emoji (`GET`/`PATCH /api/v1/room/{token}/settings`).
- Membership check through the Talk collaboration resource provider, role check
  through the Talk OCS API, both on every request.
- `owntalk_extensions` capability.
