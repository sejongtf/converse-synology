<?php

declare(strict_types=1);

namespace Sejongtf\Converse\Synology\Chat;

use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as Cache;
use Laravel\Converse\Thread;
use Throwable;

/**
 * Thread 마다 "처리 중" 문구를 이미 보냈는지 기억한다.
 *
 * Converse 는 처리를 시작할 때 상태를 `null` 로 바꾸고, 끝나면 `Idle` 로 되돌린다. 그 사이에 에이전트의
 * `UpdateStatus` 도구가 다시 `null` 을 넘길 수 있는데, Chat 은 보낸 게시물을 지울 수 없으므로 한 번 실행에
 * 문구를 하나만 보내도록 캐시에 표시해 둔다. `Idle` 이 오지 않아도(워커가 죽는 등) `TTL_SECONDS` 가 지나면
 * 다시 보낼 수 있다.
 *
 * 캐시 실패는 삼키고 보내는 쪽을 택한다. 중복 문구가 문구가 없는 것보다 낫다.
 */
final class StatusNotices
{
    /** 보냈다는 표시를 남겨 두는 시간(초) */
    public const int TTL_SECONDS = 600;

    public function __construct(
        private readonly string $connection,
        private readonly ?string $store = null,
    ) {}

    /**
     * 이 Thread 에 아직 보내지 않았으면 보냈다고 표시하고 `true` 를 돌려준다.
     */
    public function claim(Thread $thread): bool
    {
        try {
            return $this->cache()->add($this->key($thread), true, self::TTL_SECONDS);
        } catch (Throwable) {
            return true;
        }
    }

    public function release(Thread $thread): void
    {
        try {
            $this->cache()->forget($this->key($thread));
        } catch (Throwable) {
            // 위 설명대로 무시한다. 표시는 TTL 이 지나면 사라진다.
        }
    }

    private function key(Thread $thread): string
    {
        return 'converse:'.SynologyChatDriver::DRIVER.":{$this->connection}:status:{$thread->channel()->id()}:".($thread->id() ?? 'top');
    }

    /**
     * 연결 설정 `cache_store`, 없으면 앱 기본 스토어. 같은 Thread 를 처리하는 큐 워커들이 같은 스토어를 봐야 한다.
     */
    private function cache(): Cache
    {
        return Container::getInstance()->make('cache')->store($this->store);
    }
}
