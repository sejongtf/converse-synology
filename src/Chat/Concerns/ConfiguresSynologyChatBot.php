<?php

declare(strict_types=1);

namespace Sejongtf\Converse\Synology\Chat\Concerns;

use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Setup;
use Sejongtf\Converse\Synology\Support\Value;
use Sejongtf\Converse\Synology\WebApi\Client;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * `php artisan converse:setup` 지원.
 *
 * Synology Chat 에는 봇의 발신 URL 을 등록하는 API 가 없다. 그래서 NAS 주소와 봇 토큰을 받아 확인하고
 * `.env` 에 쓴 뒤, Chat 화면에 넣을 URL 을 안내하는 데서 끝난다.
 */
trait ConfiguresSynologyChatBot
{
    /** NAS 주소와 토큰을 다시 묻는 최대 횟수 */
    protected const int SETUP_ATTEMPTS = 3;

    /**
     * @return array<int, string>
     */
    public function setupRequirements(): array
    {
        return [
            'Synology Chat 봇 (Synology Chat → 통합 → 봇)',
            '앱에서 접속할 수 있는 NAS 주소',
            'NAS 가 접속할 수 있는 HTTPS 앱 주소',
        ];
    }

    public function setup(Setup $setup): void
    {
        $url = $setup->webhookUrl();
        $current = $this->hasWorkingConnection();

        if ($current) {
            info('NAS 주소와 봇 토큰이 이미 설정되어 있습니다.');
        }

        $chat = $current && confirm('지금 설정된 봇으로 계속할까요?', hint: '아니요를 고르면 다른 NAS 나 봇을 연결합니다.')
            ? $this
            : $this->askForConnection($url);

        $setup->writeEnvironment([
            'url' => (string) Client::baseUrl(Value::string($chat->config['url'] ?? null)),
            'bot_token' => $chat->token('bot_token'),
        ]);

        $setup->finish('Synology Chat 봇이 준비되었습니다', [
            "봇의 발신 URL 이 [{$url}] 인지 확인하세요.",
            "슬래시 명령도 같은 URL 로 보내고, 명령마다 있는 토큰을 [{$setup->variable('slash_tokens')}] 에 쉼표로 구분해 넣으세요.",
        ]);
    }

    protected function askForConnection(string $url): static
    {
        callout('Synology Chat 봇 만들기', [
            'Synology Chat → 통합 → 봇에서 봇을 만들거나 고르세요.',
            "발신 URL 에 [{$url}] 를 넣고 봇의 토큰을 복사하세요.",
        ]);

        for ($attempt = 1; ; $attempt++) {
            $chat = $this->withConfig([
                // transform 으로 정규화하면 잘못된 주소가 빈 값이 되어 "Required." 만 보이므로 입력을 그대로 검사하고 나서 정규화한다.
                'url' => (string) Client::baseUrl(text(
                    label: 'NAS 주소를 입력하세요.',
                    placeholder: 'https://nas.example.com:5001',
                    default: (string) Value::string($this->config['url'] ?? null),
                    required: true,
                    validate: fn (string $value): ?string => Client::baseUrl($value) === null ? 'http:// 나 https:// 로 시작하는 주소를 넣으세요.' : null,
                    hint: 'Chat 이 설치된 DSM 주소입니다. Incoming Webhook URL 을 그대로 넣어도 됩니다.',
                )),
                'bot_token' => password(
                    label: '봇 토큰을 입력하세요.',
                    required: true,
                    transform: fn (string $token): string => trim($token),
                ),
            ]);

            if ($chat->hasWorkingConnection()) {
                return $chat;
            }

            // 입력을 받을 수 없는 환경(비대화형 실행, 입력이 바닥난 테스트)에서 끝없이 다시 묻지 않도록 횟수를 둔다.
            if ($attempt >= self::SETUP_ATTEMPTS) {
                throw new DriverException('Synology Chat 이 NAS 주소와 봇 토큰을 받아들이지 않았습니다. 주소, 토큰, 그리고 앱에서 NAS 로 접속할 수 있는지 확인하세요.');
            }

            error('Synology Chat 이 받아들이지 않았습니다. NAS 주소와 봇 토큰을 확인하세요.');
        }
    }

    /**
     * 봇 토큰으로 사용자 목록을 읽을 수 있으면 쓸 수 있는 연결이다.
     */
    protected function hasWorkingConnection(): bool
    {
        if ($this->token('bot_token') === '' || Client::baseUrl(Value::string($this->config['url'] ?? null)) === null) {
            return false;
        }

        try {
            $this->users();
        } catch (DriverException) {
            return false;
        }

        return true;
    }
}
