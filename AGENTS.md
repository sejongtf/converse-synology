# Repository guidance

Read [README.md](README.md) for usage and [CONTRIBUTING.md](CONTRIBUTING.md) for setup, checks
and releases. This file covers the package boundary and the constraints to keep when changing
code.

## Scope

`sejongtf/converse-synology` is a Laravel Converse driver for Synology Chat bots. It calls
`SYNO.Chat.External`, which needs only a bot token (authLevel 0), through Laravel's HTTP client.
It does not depend on `sejongtf/synology` or `sejongtf/laravel-synology`; keep it that way.

The reverse-engineered API reference (Chat 2.3.1) is the "Synology Chat API 레퍼런스" artifact.
Fields marked as found only in the binary (`thread_id` and `file_name` in bot webhooks, `thread_id`
in payloads) are not in Synology's public docs.

## Code map

PSR-4: `Sejongtf\Converse\Synology\` → `src/`.

| Location | Responsibility |
|---|---|
| `src/ConverseSynologyServiceProvider.php` | Registers every driver in `DRIVERS` with `ConverseManager::extend()` |
| `src/WebApi/Client.php` | Token-authenticated DSM WebAPI calls: form POST, envelope, errors, token masking, streaming download |
| `src/Support/` | Product-neutral helpers: value normalization, token lists, text chunking, attachment URLs |
| `src/Chat/SynologyChatDriver.php` | Converse contracts for Synology Chat; delegates to the classes below |
| `src/Chat/ExternalApi.php` | `SYNO.Chat.External` v2 methods the driver uses |
| `src/Chat/EventFactory.php` | Bot, button and slash command webhooks → `Message`, `Action`, `Command` |
| `src/Chat/ButtonPosts.php` | Cache of posts with buttons; rewrites a clicked post and remembers its thread |
| `src/Chat/StatusNotices.php` | Cache flag so a run posts the status message only once per thread |
| `src/Chat/MarkdownRenderer.php`, `CardRenderer.php` | Markdown and cards → Chat text and button attachments |
| `src/Chat/Concerns/ConfiguresSynologyChatBot.php` | `converse:setup` |

## Product boundary

Synology ChatPlus is in beta and may be supported later. Its API is not public, so do not add
abstractions for it in advance. Keep Chat-specific code (wire fields, formatting, button
semantics) in `src/Chat/` and product-neutral code in `src/WebApi/` and `src/Support/`. A
ChatPlus driver would live in `src/ChatPlus/` and add one line to `DRIVERS`.

## Constraints

- `ConverseManager` caches drivers across requests and jobs (Octane, queue workers). A driver
  holds only its config array; build `Client`, `ExternalApi`, `EventFactory` and `ButtonPosts`
  per call, and do not memoise the user list.
- Every WebAPI call goes through `WebApi\Client`: a POST form to `{url}/webapi/entry.cgi` with
  the token in the body, never in the URL. Arrays are JSON-encoded, strings sent as is. Failures
  become `DriverException` with the DSM code as the exception code and the token masked.
  `create post too fast` and HTTP 429 become Converse's `RateLimitedException`.
- `Client` resolves the `Http` facade on each call so `Http::fake()` applies.
- The driver returns or throws; no logs, no events.
- A button click is answered inline: `createInlineResponse()` returns the cached post without
  buttons, which Chat applies to the post. Returning a response stops the Converse controller
  from queueing the event, so the driver dispatches the same `HandleInboundEvent` itself. Return
  `null` when the post is not cached: Chat rejects a rewrite without `text`. Caching after a send
  must not throw, or the send is retried and the message duplicated.
- Chat has no typing indicator or bot reaction, so `updateStatus()` posts the connection's
  `status_message`, which cannot be deleted. It posts once per run (`StatusNotices`, cleared on
  `Idle`) and ignores string statuses, which Converse sends on every tool call. The default text
  lives in the README's config block, not in code; a missing or empty value turns it off.
- The driver name `synology-chat` is also the card renderer's platform key for `withRaw()` and
  `CallbackRegistry`, and part of the button-post cache key shared with laravel-synology 0.3.
  Renaming it breaks host config, raw cards and cached posts.
- Threads: the channel is always the user ID. A bot message's `thread_id` becomes the thread ID
  unless it is empty, zero or the post itself. Sends add `thread_id` when the thread has one.
  Button clicks carry no thread, so `ButtonPosts` restores it.
- `post_file_get` answers errors with a JSON envelope instead of the file. Treat a JSON or text
  response as an error only if it decodes to `success: false`.
- `converse:setup` must not prompt forever: it gives up after `SETUP_ATTEMPTS`. With
  `Prompt::fake()`, a prompt that never submits spins on the last key; the test memory limit in
  `phpunit.xml.dist` stops it.
