# Security policy

Report vulnerabilities privately to dev@nks-hub.cz or through
[GitHub private vulnerability reporting](https://github.com/nks-hub/owntalk-extensions/security/advisories/new).
Please do not open a public issue.

## What the app handles

- The app forwards the caller's `Authorization` header to this server's own Talk
  OCS API at the origin configured in `overwrite.cli.url`. It does so to read the
  caller's Talk role, the messages a request refers to and the participants who get
  a change signal, and to post or edit the caller's Talk message about a photo note.
  The header is kept only in memory for that request. It is not stored, logged or
  sent to any other host, the instance-wide outgoing proxy is bypassed for these
  calls, and redirects are not followed. A role is used only when Talk reports the
  same user as the caller.
- Membership is checked on every request. Reads may reuse a Talk role for up to
  15 seconds; writes always ask Talk again. The cache key contains a hash of the
  header, not the header.
- Stored data: per-conversation colours, wallpaper ID, quick emoji, background
  photo, the user ID of the last writer and a timestamp. Photos are decoded with
  size and pixel limits, re-encoded as JPEG without metadata (EXIF, location) and
  kept in the app data folder; they are served only to current participants of a
  conversation that uses them, never through a public link.
- Also stored: the text of private drafts, favorite GIF IDs and labels, sticker
  images, sticker positions, photo notes with their text and author, hashes of
  checked items, and reminder deadlines. To join posts, the app also keeps the text of
  the last Talk message each author sent about a photo; the next one replaces it. Copies of other Talk messages, push tokens
  and credentials are not stored.
- `notify_push` receives the user IDs to notify, the conversation token and, for
  settings, the revision. It receives no text.
- When an account is deleted, its drafts, GIFs, stickers and reminders are deleted
  and its ID is removed from the settings it changed last. Photo notes and stickers
  it left in shared conversations stay there with its user ID. A daily job deletes
  settings of conversations Talk no longer has. Photo notes, stickers and checked
  items of a deleted conversation cannot be read through the API, but stay in the
  database until `occ owntalk-extensions:cleanup --all`.
