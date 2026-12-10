<?php

declare(strict_types=1);

namespace Sejongtf\Converse\Synology\Chat;

use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as Cache;
use Sejongtf\Converse\Synology\Support\Value;
use Throwable;

/**
 * 버튼이 있는 게시물의 본문을 캐시해 두었다가 버튼을 누르면 버튼을 지운 본문을 만든다.
 *
 * 버튼을 누르면 Chat 은 봇의 HTTP 응답 본문(JSON)으로 원래 게시물을 다시 쓴다. 봇 토큰으로 게시물을
 * 고치는 API 는 없으므로 보낸 본문을 기억해 두는 수밖에 없다. 버튼 클릭에는 스레드 ID 가 오지
 * 않으므로 게시물이 있던 스레드도 함께 기억한다.
 *
 * 캐시 실패는 삼킨다. 메시지는 이미 보냈으므로 예외를 던지면 재시도가 같은 메시지를 또 보낸다.
 * 캐시가 없으면 버튼을 지우지 못하고 클릭이 최상위 대화로 갈 뿐이다.
 */
final class ButtonPosts
{
    /** 버튼 게시물 본문을 캐시해 두는 기간(일) */
    public const int TTL_DAYS = 30;

    public function __construct(
        private readonly string $connection,
        private readonly ?string $store = null,
    ) {}

    /**
     * 보낸 payload 에 버튼이 있으면 본문, 첨부, 스레드 ID 를 기억한다.
     *
     * @param  array<string, mixed>  $payload
     */
    public function remember(string $postId, array $payload): void
    {
        $attachments = is_array($payload['attachments'] ?? null) ? array_values($payload['attachments']) : [];
        $hasButtons = array_any($attachments, fn (mixed $attachment): bool => is_array($attachment) && ! empty($attachment['actions']));

        if (! $hasButtons || ! is_string($payload['text'] ?? null)) {
            return;
        }

        try {
            $this->cache()->put($this->key($postId), array_filter([
                'text' => $payload['text'],
                'attachments' => $attachments,
                'thread_id' => Value::id($payload['thread_id'] ?? null),
            ], fn (mixed $value): bool => $value !== null), now()->addDays(self::TTL_DAYS));
        } catch (Throwable) {
            // 위 설명대로 무시한다.
        }
    }

    /**
     * 게시물이 있던 스레드 ID. 최상위 게시물이거나 캐시에 없으면 `null`.
     */
    public function threadOf(?string $postId): ?string
    {
        return Value::id($this->get($postId)['thread_id'] ?? null);
    }

    /**
     * 버튼을 지우고, 누른 버튼이 있던 첨부에 선택 결과를 적은 게시물. Chat 은 `text` 가 빈 응답을
     * 거절하므로 캐시한 본문이 있을 때만 만든다.
     *
     * @param  array<string, mixed>  $interactive  버튼 클릭 payload
     * @return array{text: string, attachments: list<array<string, mixed>>}|null
     */
    public function answer(array $interactive): ?array
    {
        $post = $this->get(Value::string($interactive['post_id'] ?? null));

        if (! is_string($post['text'] ?? null) || $post['text'] === '') {
            return null;
        }

        $clicked = (array) data_get($interactive, 'actions.0', []);
        $callbackId = $interactive['callback_id'] ?? null;
        $label = null;
        $target = null;
        $attachments = [];

        foreach ((array) ($post['attachments'] ?? []) as $attachment) {
            if (! is_array($attachment)) {
                continue;
            }

            foreach ((array) ($attachment['actions'] ?? []) as $button) {
                if ($label === null && is_array($button) && $this->sameButton($button, $clicked)) {
                    $label = Value::string($button['text'] ?? null);
                    $target = count($attachments);
                }
            }

            if ($target === null && $callbackId !== null && ($attachment['callback_id'] ?? null) === $callbackId && ! empty($attachment['actions'])) {
                $target = count($attachments);
            }

            unset($attachment['actions']);
            $attachments[] = $attachment;
        }

        $selection = $this->selectionText(
            $label ?? Value::string($clicked['value'] ?? null) ?? (string) Value::string($clicked['name'] ?? null),
            Value::string(data_get($interactive, 'user.username')),
        );

        if ($target === null) {
            $attachments[] = ['text' => $selection];
        } else {
            $text = Value::string($attachments[$target]['text'] ?? null);
            $attachments[$target]['text'] = $text === null ? $selection : "{$text}\n{$selection}";
        }

        return [
            'text' => $post['text'],
            'attachments' => array_values(array_filter(
                $attachments,
                fn (array $attachment): bool => Value::string($attachment['text'] ?? null) !== null,
            )),
        ];
    }

    /**
     * 버튼 자리에 남기는 선택 결과. 언어에 기대지 않도록 기호로 쓴다.
     */
    private function selectionText(string $label, ?string $username): string
    {
        return $username === null ? "✔ {$label}" : "✔ {$label} · {$username}";
    }

    /**
     * @param  array<array-key, mixed>  $button
     * @param  array<array-key, mixed>  $clicked
     */
    private function sameButton(array $button, array $clicked): bool
    {
        return (string) ($button['name'] ?? '') === (string) ($clicked['name'] ?? '')
            && (string) ($button['value'] ?? '') === (string) ($clicked['value'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    private function get(?string $postId): array
    {
        if ($postId === null) {
            return [];
        }

        try {
            $post = $this->cache()->get($this->key($postId));
        } catch (Throwable) {
            return [];
        }

        return is_array($post) ? $post : [];
    }

    /**
     * laravel-synology 0.3 드라이버와 같은 키다. 옮겨 와도 이미 보낸 버튼 게시물을 다시 쓸 수 있다.
     */
    private function key(string $postId): string
    {
        return 'converse:'.SynologyChatDriver::DRIVER.":{$this->connection}:post:{$postId}";
    }

    /**
     * 연결 설정 `cache_store`, 없으면 앱 기본 스토어. 웹 요청과 큐 워커가 같은 스토어를 봐야 한다.
     */
    private function cache(): Cache
    {
        return Container::getInstance()->make('cache')->store($this->store);
    }
}
