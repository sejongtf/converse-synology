<?php

declare(strict_types=1);

namespace Sejongtf\Converse\Synology;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Drivers\Driver;
use Sejongtf\Converse\Synology\Chat\SynologyChatDriver;

/**
 * Converse 에 Synology 드라이버를 등록한다.
 *
 * 매니저를 부팅 때 해석하지 않는다. 쓰이지 않는 Converse 를 요청마다 만들 이유가 없으므로
 * 매니저가 처음 해석될 때 드라이버를 붙인다.
 */
class ConverseSynologyServiceProvider extends ServiceProvider
{
    /**
     * 드라이버 이름 => 드라이버 클래스. 생성자는 Converse 연결 설정 배열 하나를 받는다.
     *
     * @var array<string, class-string<Driver>>
     */
    public const array DRIVERS = [
        SynologyChatDriver::DRIVER => SynologyChatDriver::class,
    ];

    public function register(): void
    {
        $this->callAfterResolving(ConverseManager::class, function (ConverseManager $manager): void {
            foreach (static::DRIVERS as $name => $driver) {
                $manager->extend($name, fn (Application $app, array $config): Driver => new $driver($config));
            }
        });
    }
}
