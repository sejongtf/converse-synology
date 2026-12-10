<?php

declare(strict_types=1);

namespace Sejongtf\Converse\Synology\Chat;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use Sejongtf\Converse\Synology\Support\Tokens;
use Sejongtf\Converse\Synology\Support\Value;
use Symfony\Component\Mime\MimeTypes;

/**
 * 봇 발신 URL 로 오는 요청을 Converse 이벤트로 바꾼다. 모두 폼 인코딩된 POST 다.
 *
 * - 챗봇 메시지(봇 토큰): token, user_id, username, post_id, thread_id, timestamp, text, 파일이면 file_name
 * - 버튼 클릭(봇 토큰): `payload` 폼 필드의 JSON — actions, callback_id, post_id, token, user{user_id, username}
 * - 슬래시 명령(명령별 토큰): token, channel_id, channel_name, user_id, username, post_id, timestamp, text, trigger_word
 *
 * 챗봇 메시지의 `thread_id`·`file_name` 은 공식 문서에 없고 Chat 2.3.1 서버에서 확인했다.
 *
 * 챗봇은 `user_ids` 로만 답할 수 있으므로 Thread 의 채널은 언제나 보낸 사용자의 ID 다. 스레드 안의
 * 메시지는 Thread ID 로 스레드를 갖는다. 슬래시 명령은 채널에서 와도 그 사용자와의 봇 대화로 답한다.
 */
final class EventFactory
{
    public function __construct(
        private readonly string $connection,
        private readonly Tokens $botTokens,
        private readonly Tokens $slashTokens,
        private readonly ButtonPosts $buttonPosts,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return list<Message|Command|Action>
     */
    public function events(array $payload): array
    {
        $interactive = self::interactive($payload);

        if ($interactive !== null) {
            $action = $this->action($interactive);

            return $action === null ? [] : [$action];
        }

        $token = Value::token($payload['token'] ?? null);

        $event = match (true) {
            $this->slashTokens->matches($token) => $this->command($payload),
            $this->botTokens->matches($token) => $this->message($payload),
            default => null,
        };

        return $event === null ? [] : [$event];
    }

    /**
     * 요청이 이 연결의 봇이나 슬래시 명령 토큰을 실었는지. 버튼 클릭은 `payload` JSON 안에 토큰이 있다.
     *
     * @param  array<string, mixed>  $payload
     */
    public function accepts(array $payload): bool
    {
        $interactive = self::interactive($payload);
        $token = Value::token($interactive === null ? ($payload['token'] ?? null) : ($interactive['token'] ?? null));

        return $this->botTokens->matches($token) || $this->slashTokens->matches($token);
    }

    /**
     * 버튼 클릭은 `payload` 폼 필드에 JSON 문자열로 온다.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    public static function interactive(array $payload): ?array
    {
        $interactive = $payload['payload'] ?? null;

        if (is_string($interactive)) {
            $interactive = json_decode($interactive, true);
        }

        return is_array($interactive) ? $interactive : null;
    }

    /**
     * 버튼 클릭은 봇 토큰으로만 온다. 슬래시 명령 토큰이 실린 버튼 payload 는 버린다.
     * 게시물이 스레드에 있었으면 그 스레드로 돌려보낸다.
     *
     * @param  array<string, mixed>  $interactive
     */
    public function action(array $interactive): ?Action
    {
        $userId = Value::id(data_get($interactive, 'user.user_id'));
        $action = data_get($interactive, 'actions.0');

        if (! $this->botTokens->matches(Value::token($interactive['token'] ?? null)) || $userId === null || ! is_array($action)) {
            return null;
        }

        $actionId = Value::string($action['name'] ?? null);

        if ($actionId === null) {
            return null;
        }

        $postId = Value::string($interactive['post_id'] ?? null);
        $value = $action['value'] ?? null;

        return new Action(
            thread: $this->thread($userId, $this->buttonPosts->threadOf($postId)),
            actionId: $actionId,
            user: $this->user($userId, data_get($interactive, 'user.username')),
            value: is_scalar($value) && (string) $value !== '' ? (string) $value : null,
            messageId: $postId,
            eventId: $postId === null ? null : 'action:'.sha1($postId.'|'.json_encode($action)),
            raw: array_diff_key($interactive, ['token' => true]),
            isDirectMessage: true,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function message(array $payload): ?Message
    {
        $userId = Value::id($payload['user_id'] ?? null);
        $postId = Value::string($payload['post_id'] ?? null);

        if ($userId === null || $postId === null) {
            return null;
        }

        // 스레드 루트 게시물 자신에 스레드 ID 가 붙어 와도 최상위 메시지로 본다.
        $threadId = Value::id($payload['thread_id'] ?? null);
        $threadId = $threadId === Value::id($postId) ? null : $threadId;

        return Message::make(
            $this->thread($userId, $threadId),
            (string) ($payload['text'] ?? ''),
            $this->user($userId, $payload['username'] ?? null),
            $this->sentAt($payload['timestamp'] ?? null),
        )
            ->withDirectMessage()
            ->withMention()
            ->withId($postId)
            ->withEventId("post:{$postId}")
            ->withAttachments($this->attachments($payload, $postId));
    }

    /**
     * 웹훅에는 파일 이름만 오므로 MIME 은 확장자로 짐작한다. Converse 가 내려받은 뒤 내용으로 다시 판별한다.
     * 첨부 ID 는 `post_file_get` 에 넘길 게시물 ID 다.
     *
     * @param  array<string, mixed>  $payload
     * @return Collection<int, Attachment>
     */
    private function attachments(array $payload, string $postId): Collection
    {
        $name = Value::string($payload['file_name'] ?? null);

        if ($name === null) {
            return collect();
        }

        $extension = Str::lower(pathinfo($name, PATHINFO_EXTENSION));
        $mimeType = ($extension === '' ? null : MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? null)
            ?? Attachment::DEFAULT_MIME_TYPE;

        return collect([new Attachment(
            type: AttachmentType::fromMimeType($mimeType),
            mimeType: $mimeType,
            name: $name,
            id: $postId,
        )]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function command(array $payload): ?Command
    {
        $userId = Value::id($payload['user_id'] ?? null);

        if ($userId === null) {
            return null;
        }

        [$name, $arguments] = $this->parseCommand(
            (string) ($payload['text'] ?? ''),
            Value::string($payload['trigger_word'] ?? null),
        );

        if ($name === '') {
            return null;
        }

        $postId = Value::string($payload['post_id'] ?? null);

        return new Command(
            thread: $this->thread($userId),
            name: $name,
            user: $this->user($userId, $payload['username'] ?? null),
            text: $arguments,
            eventId: $postId === null ? null : "command:{$postId}",
            raw: array_diff_key($payload, ['token' => true]),
            isDirectMessage: true,
        );
    }

    /**
     * 슬래시 명령은 `trigger_word` 에 명령이, `text` 에 입력 전체가 온다고 보고 해석한다.
     * `trigger_word` 가 없으면 `text` 의 첫 단어를 명령으로 본다.
     *
     * @return array{0: string, 1: string}
     */
    private function parseCommand(string $text, ?string $triggerWord): array
    {
        $text = trim($text);

        if ($triggerWord !== null) {
            $arguments = Str::startsWith($text, $triggerWord) ? Str::after($text, $triggerWord) : $text;

            return [ltrim($triggerWord, '/'), trim($arguments)];
        }

        $length = strcspn($text, " \t\n\r\0\x0B");

        return [ltrim(substr($text, 0, $length), '/'), trim(substr($text, $length))];
    }

    private function thread(string $userId, ?string $threadId = null): Thread
    {
        return new Thread($this->connection, $userId, $threadId, directMessage: true);
    }

    private function user(string $userId, mixed $username): User
    {
        $username = Value::string($username);

        return new User($userId, name: $username, username: $username);
    }

    private function sentAt(mixed $timestamp): CarbonImmutable
    {
        if (! is_numeric($timestamp)) {
            return CarbonImmutable::now('UTC');
        }

        // Synology Chat timestamp 는 밀리초 단위다. 초 단위 값이 와도 해석할 수 있게 크기로 구분한다.
        $timestamp = (int) $timestamp;

        return $timestamp > 9_999_999_999
            ? CarbonImmutable::createFromTimestampMs($timestamp, 'UTC')
            : CarbonImmutable::createFromTimestamp($timestamp, 'UTC');
    }
}
