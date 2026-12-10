<?php

declare(strict_types=1);

namespace Sejongtf\Converse\Synology\Tests;

use Laravel\Ai\AiServiceProvider;
use Laravel\Converse\ConverseServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Sejongtf\Converse\Synology\ConverseSynologyServiceProvider;

abstract class TestCase extends Orchestra
{
    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            AiServiceProvider::class,
            ConverseServiceProvider::class,
            ConverseSynologyServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('converse.connections.synology-chat', [
            'driver' => 'synology-chat',
            'url' => CHAT_URL,
            'bot_token' => CHAT_BOT_TOKEN,
            'slash_tokens' => [CHAT_SLASH_TOKEN, 'other-slash-token'],
        ]);
    }
}
