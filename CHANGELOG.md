# Changelog

Consumer-visible changes and upgrade instructions, following
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/). This private `0.x` package may
include coordinated breaking changes in a patch release; check entries before upgrading.

## [Unreleased]

## [0.1.1] — 2026-12-18

### Added

- Status messages: when Converse starts working on a message, the driver posts the connection's
  `status_message` once, so users see that the bot is busy. Synology Chat has no typing indicator
  or bot reaction. Step statuses, such as those sent on each tool call, are ignored. To turn it
  on, add to the connection:
  `'status_message' => env('SYNOLOGY_CHAT_STATUS_MESSAGE', '확인했습니다. 처리 중입니다…'),`

## [0.1.0] — 2026-12-10

### Added

- `synology-chat` Converse driver for Synology Chat bots, moved from
  `sejongtf/laravel-synology` 0.3.2 into a standalone package. It calls `SYNO.Chat.External`
  with the bot token through Laravel's HTTP client and needs no DSM login or Synology SDK.
- Per-connection `url`, `verify` and `timeout`, so each connection can use its own NAS.
- Thread replies: a bot message written in a thread becomes a Converse thread, replies are posted
  to it, and button clicks return to the thread of the clicked post.
- Attachment downloads honour `converse.attachments.timeout` and stop as soon as they pass
  `converse.attachments.max_bytes`.
- `create post too fast` and HTTP 429 throw Converse's `RateLimitedException`, so Converse retries
  later.
- `converse:setup` asks for the NAS address as well as the bot token, and gives up after three
  rejected attempts.

### Migrating from laravel-synology

Add `url` to the `synology-chat` connection (the old driver used `SYNO_API_URL`) and remove the
driver from laravel-synology; both packages register the same name. Connection keys, the
`withRaw('synology-chat')` key and the button-post cache keys are unchanged. Download failures now
throw `AttachmentException` instead of `DriverException`.

[Unreleased]: https://github.com/sejongtf/converse-synology/compare/0.1.1...0.x
[0.1.1]: https://github.com/sejongtf/converse-synology/compare/0.1.0...0.1.1
[0.1.0]: https://github.com/sejongtf/converse-synology/releases/tag/0.1.0
