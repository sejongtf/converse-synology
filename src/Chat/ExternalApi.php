<?php

declare(strict_types=1);

namespace Sejongtf\Converse\Synology\Chat;

use Sejongtf\Converse\Synology\WebApi\Client;

/**
 * 봇 토큰으로 부르는 `SYNO.Chat.External` v2. 드라이버가 쓰는 메서드만 둔다.
 *
 * @see https://kb.synology.com/en-global/DSM/help/Chat/chat_integration?version=7
 */
final class ExternalApi
{
    public const string API = 'SYNO.Chat.External';

    public const int VERSION = 2;

    public function __construct(private readonly Client $client) {}

    /**
     * 챗봇이 사용자에게 1:1 메시지를 보낸다. `payload` 에는 `user_ids` 와 함께 `text`, `file_url`,
     * `attachments`(버튼), `thread_id` 를 실을 수 있다.
     *
     * 응답은 `{succ: {user_id_post_map: {"5": 1234}}, fail: {…}}` 다. 수신자별 실패는 호출이 성공한 채
     * `fail` 에만 담기므로 호출하는 쪽이 확인해야 한다.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function chatbot(array $payload): array
    {
        return $this->client->call(self::API, self::VERSION, 'chatbot', ['payload' => $payload]);
    }

    /**
     * 봇에게 보이는 사용자 목록. 삭제된 사용자도 들어 있다.
     *
     * @return list<array<string, mixed>>
     */
    public function userList(): array
    {
        $users = $this->client->call(self::API, self::VERSION, 'user_list')['users'] ?? [];

        return array_values(array_filter(is_array($users) ? $users : [], is_array(...)));
    }

    /**
     * 게시물에 첨부된 파일을 받는다.
     */
    public function downloadPostFile(int $postId, int $maxBytes, int $timeout): string
    {
        return $this->client->download(self::API, self::VERSION, 'post_file_get', ['post_id' => $postId], $maxBytes, $timeout);
    }
}
