# converse-synology

A [Laravel Converse](https://github.com/laravel/converse) driver for Synology Chat bots.

The driver calls `SYNO.Chat.External` with the bot token alone. It needs no DSM account, login
session or Synology SDK: only the NAS address and the bot token of each connection.

| Requirement | Version |
|---|---|
| PHP | ^8.4 |
| Laravel | ^13 |
| laravel/converse | ^1.1 |
| Synology Chat Server | 2.x (behaviour checked against 2.3.1) |

## Installation

```bash
composer require sejongtf/converse-synology
```

The service provider is discovered automatically and registers the `synology-chat` driver.

## Configuration

Add a connection to `config/converse.php` and bind it to a bot:

```php
'synology-chat' => [
    'driver' => 'synology-chat',
    // The DSM address where Chat runs. An incoming webhook URL also works; the path and
    // query are stripped. A path prefix behind a reverse proxy is kept.
    'url' => env('SYNOLOGY_CHAT_URL'),
    'bot_token' => env('SYNOLOGY_CHAT_BOT_TOKEN'),
    // One token per slash command: an array, or a comma-separated string.
    'slash_tokens' => env('SYNOLOGY_CHAT_SLASH_TOKENS'),
    // Optional. TLS verification: false for a self-signed certificate, or a CA bundle path.
    'verify' => env('SYNOLOGY_CHAT_VERIFY', true),
    // Optional. Seconds to wait for a WebAPI call.
    'timeout' => 30,
    // Optional. Synology Chat rejects longer messages; they are split on line breaks.
    'max_length' => 2000,
    // Optional. Sent once when Converse starts working on a message; false or '' turns it off.
    'status_message' => env('SYNOLOGY_CHAT_STATUS_MESSAGE', '확인했습니다. 처리 중입니다…'),
    // Optional. Cache store for posts with buttons and status messages; null uses the app
    // default. Web and queue workers must share it.
    'cache_store' => null,
],
```

In Synology Chat, open **Integration → Bots**, create or pick a bot and set its outgoing URL to
`https://your-app/converse/{bot}/synology-chat`. Point each slash command at the same URL and add
its token to `slash_tokens`.

`php artisan converse:setup` asks for the NAS address and the bot token, checks them by reading
the bot's user list, writes `{CONNECTION}_URL` and `{CONNECTION}_BOT_TOKEN` to `.env` and prints
the outgoing URL.

## What maps to what

| Synology Chat | Converse |
|---|---|
| Bot message | `Message`, a direct message that counts as a mention |
| Bot message inside a thread | `Message` in a thread; replies go to the same thread |
| File sent to the bot | Message attachment, downloaded with the bot token |
| Button click | `Action`, in the thread of the clicked post |
| Slash command | `Command`; the reply goes to the user's bot conversation |
| User list (bot token) | `getUser()`, `findUser()`, `openDirectMessage()` by user ID or username |
| Status post (`status_message`) | `updateStatus()`, posted once per run |

A bot can only post to users, so every thread's channel is the Synology Chat user ID, and a
thread ID, when present, is the Chat thread. Linked accounts are keyed by the user ID.

## Behaviour and limits

- **Cards** become text plus buttons. `Select` and `RadioSelect` become one button per option,
  `LinkButton` becomes a link line, and button styles map to green (primary), red (danger) and
  grey. Put a payload under `$card->withRaw('synology-chat', [...])` to send it unchanged.
- **Button clicks** rewrite the post: the buttons are removed and the choice is shown in their
  place, such as `✔ 승인 · gdhong`. Synology Chat has no bot API to edit a post, so the driver
  caches the text, buttons and thread of each post with buttons for 30 days and answers the
  click request with the rewritten post. Clicks on posts no longer in the cache leave them
  unchanged and arrive at the top level of the conversation. Two quick clicks may both arrive
  before the rewrite, so make action handlers idempotent.
- **Markdown** links and images become Chat links, bold and headings become `*bold*`, and
  strikethrough becomes `~strike~`; `- item` and `+ item` become Chat's `* item`; code is left
  as is. Chat renders formatting only between spaces or line edges, so bold glued to other text,
  such as `**3건**이`, gets an invisible U+FEFF boundary, as does inline code that follows a
  letter. Formatting targets the desktop and web clients: the mobile app and push notifications
  show the markers as literal characters.
- **Attachments** are sent as `file_url`, which the NAS downloads. Remote URLs are passed as is;
  stored or in-memory files need a disk with temporary URLs that the NAS can reach.
- **Files sent to the bot** arrive with only their name, so the media type is guessed from the
  extension until Converse stages the file; files without a known extension are rejected unless
  `converse.attachments.mime_types` allows `application/octet-stream`. The download honours
  `converse.attachments.timeout` and stops as soon as it passes `converse.attachments.max_bytes`.
- **Mentions** are written as `@u:<user_id>`, or `@username` when the user ID is unknown. Put a
  space before a mention.
- **Status**: Synology Chat has no typing indicator, and a bot cannot react to a message, so
  `updateStatus()` posts `status_message` when Converse starts working on a message. Agent bots
  do this on their own; other handlers call `$thread->updateStatus()`. The post stays in the
  conversation, as Chat has no bot API to delete it, so the driver posts it once per run and
  ignores step statuses such as `Running search...`. Converse also gives agents an
  `UpdateStatus` tool once the driver supports statuses; its step text is ignored too. Nothing
  shows until a queue worker picks up the message, and the extra post makes `create post too
  fast` a little likelier; a failed status post does not stop the reply.
- **Rate limits**: when Chat answers `create post too fast` (or HTTP 429), the driver throws
  Converse's `RateLimitedException`, so Converse retries the turn a little later.

The driver writes no logs and dispatches no events. Failures throw
`Laravel\Converse\Exceptions\DriverException` (attachment downloads throw
`AttachmentException`) with the token masked and the DSM error code as the exception code. A
recipient that Chat reports as failed, for example one the bot may not message, also throws.

## Moving from laravel-synology

`sejongtf/laravel-synology` 0.3 shipped the same `synology-chat` driver. To move:

1. Require this package. Both packages register `synology-chat`; whichever provider runs last
   wins, so remove the driver from laravel-synology or upgrade it to a release without it.
2. Add `url` to the connection. The old driver read the NAS address from `SYNO_API_URL`.
3. Optionally set `verify` and `timeout`; the old driver used `SYNO_HTTP_VERIFY` and
   `SYNO_HTTP_TIMEOUT`.

Connection keys, the `withRaw('synology-chat')` platform key and the button-post cache keys are
unchanged, so posts sent before the move can still be rewritten.

## Testing

The driver uses Laravel's HTTP client, so `Http::fake()` and `Http::preventStrayRequests()` work:

```php
use Illuminate\Support\Facades\Http;

Http::fake(['nas.example.com:5001/*' => Http::response([
    'success' => true,
    'data' => ['succ' => ['user_id_post_map' => ['5' => 1234]]],
])]);
```

## License

MIT. See [LICENSE](LICENSE).
