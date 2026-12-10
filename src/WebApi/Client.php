<?php

declare(strict_types=1);

namespace Sejongtf\Converse\Synology\WebApi;

use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Container\Container;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Exceptions\AttachmentTooLargeException;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\RateLimitedException;
use Laravel\Converse\Support\AttachmentDownloader;
use Throwable;

/**
 * 토큰으로 인증하는 DSM WebAPI(authLevel 0) 호출. DSM 로그인 세션을 쓰지 않는다.
 *
 * 요청은 `{url}/webapi/entry.cgi` 로 가는 **POST 폼**이고 `api`·`version`·`method`·`token` 까지 모두
 * 본문에 싣는다. GET 쿼리에 실으면 토큰이 NAS 접속 로그와 리버스 프록시 로그에 평문으로 남는다.
 * 파라미터 값은 배열만 JSON 으로 인코딩하고 문자열은 그대로 보낸다.
 *
 * 응답은 DSM 공통 형식 `{"success":true,"data":{…}}` 또는 `{"success":false,"error":{"code":…}}` 다.
 * 실패는 모두 `DriverException` 으로 바꾸고, 예외 메시지에 토큰이 섞이지 않게 가린다. Chat 이
 * 속도 제한(`create post too fast`)을 알리면 Converse 가 잠시 뒤 다시 시도하도록
 * `RateLimitedException` 을 던진다.
 *
 * 설정값만 들고 있고 `Http` 파사드는 호출할 때마다 해석한다. 오래 사는 드라이버가 들고 있어도
 * 낡은 상태가 남지 않고, `Http::fake()` 도 그대로 먹는다.
 */
final class Client
{
    public const string ENTRY = 'webapi/entry.cgi';

    /** 속도 제한 응답에 대기 시간이 없을 때 다시 시도하기까지 기다리는 시간(초) */
    public const int RATE_LIMIT_RETRY_AFTER = 2;

    protected const string MASK = '[토큰]';

    public function __construct(
        private readonly string $url,
        #[\SensitiveParameter]
        private readonly string $token,
        private readonly bool|string $verify = true,
        private readonly int $timeout = 30,
    ) {}

    /**
     * 설정에 넣은 주소를 WebAPI 기준 주소로 정규화한다. 끝의 `/`, 쿼리, `/webapi/entry.cgi` 같은
     * `*.cgi` 경로와 `/webapi` 를 지우므로 Incoming Webhook URL 을 그대로 넣어도 된다.
     * 리버스 프록시 아래 경로(`https://example.com/nas`)는 남긴다. http(s) 주소가 아니면 `null`.
     */
    public static function baseUrl(?string $url): ?string
    {
        $url = trim((string) $url);
        $url = (string) preg_replace('/[?#].*$/s', '', $url);
        $url = (string) preg_replace('#/[^/]*\.cgi/*$#i', '', rtrim($url, '/'));
        $url = (string) preg_replace('#/webapi$#i', '', rtrim($url, '/'));
        $url = rtrim($url, '/');

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) && is_string(parse_url($url, PHP_URL_HOST)) ? $url : null;
    }

    public function endpoint(): string
    {
        return $this->url.'/'.self::ENTRY;
    }

    /**
     * WebAPI 를 부르고 `data` 를 돌려준다.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function call(string $api, int $version, string $method, array $params = []): array
    {
        $response = $this->send($this->request($this->timeout), $api, $version, $method, $params);
        $body = $response->json();

        if (! is_array($body) || ! is_bool($body['success'] ?? null)) {
            throw $this->failed($api, $method, $response, null);
        }

        if ($body['success'] !== true) {
            throw $this->failed($api, $method, $response, $body['error'] ?? null);
        }

        return is_array($body['data'] ?? null) ? $body['data'] : [];
    }

    /**
     * 파일을 내려주는 WebAPI 를 부르고 본문을 돌려준다. `$timeout` 초 안에 받아야 하며,
     * 내려받는 도중 `$maxBytes` 를 넘으면 바로 끊고 `AttachmentTooLargeException` 을 던진다.
     *
     * 실패하면 DSM 은 파일 대신 오류 봉투를 내려준다. 응답이 JSON·텍스트이고 `success: false`
     * 봉투로 읽히면 실패로 본다. 진짜 .json·.txt 파일은 봉투가 아니므로 그대로 돌려준다.
     *
     * @param  array<string, mixed>  $params
     */
    public function download(string $api, int $version, string $method, array $params, int $maxBytes, int $timeout): string
    {
        $exceeded = false;

        $request = $this->request(max(1, $timeout))
            ->setHandler(new CurlHandler)
            ->withOptions([
                'stream' => true,
                'progress' => function (int $downloadTotal, int $downloaded) use ($maxBytes, &$exceeded): bool {
                    // @codeCoverageIgnoreStart
                    return $exceeded = $downloadTotal > $maxBytes || $downloaded > $maxBytes;
                    // @codeCoverageIgnoreEnd
                },
            ]);

        try {
            $response = $this->send($request, $api, $version, $method, $params);
        } catch (DriverException $exception) {
            throw $exceeded ? new AttachmentTooLargeException : $exception;
        }

        if (! $response->successful()) {
            throw $this->failed($api, $method, $response, null);
        }

        if ((int) $response->header('Content-Length') > $maxBytes) {
            throw new AttachmentTooLargeException;
        }

        $contents = Container::getInstance()->make(AttachmentDownloader::class)->read($response, $maxBytes);

        if (preg_match('#json|^text/#i', $response->header('Content-Type')) === 1) {
            $body = json_decode($contents, true);

            if (is_array($body) && ($body['success'] ?? null) === false) {
                throw $this->failed($api, $method, $response, $body['error'] ?? null);
            }
        }

        return $contents;
    }

    protected function request(int $timeout): PendingRequest
    {
        return Http::timeout(max(1, $timeout))
            ->connectTimeout(min(10, max(1, $timeout)))
            ->withOptions(['verify' => $this->verify])
            ->acceptJson()
            ->asForm();
    }

    /**
     * @param  array<string, mixed>  $params
     */
    protected function send(PendingRequest $request, string $api, int $version, string $method, array $params): Response
    {
        $form = [
            'api' => $api,
            'version' => (string) $version,
            'method' => $method,
            'token' => $this->token,
        ] + $this->encode($params);

        try {
            return $request->post($this->endpoint(), $form);
        } catch (Throwable $exception) {
            throw new DriverException(
                $this->mask("Synology WebAPI [{$api}.{$method}]에 연결하지 못했습니다: {$exception->getMessage()} NAS 주소(url)와 TLS 설정(verify)을 확인하세요."),
                0,
                $exception,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, string>
     */
    protected function encode(array $params): array
    {
        $encoded = [];

        foreach ($params as $key => $value) {
            if ($value === null) {
                continue;
            }

            $encoded[$key] = match (true) {
                is_array($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                is_bool($value) => $value ? 'true' : 'false',
                default => (string) $value,
            };
        }

        return $encoded;
    }

    /**
     * 실패 응답을 예외로 바꾼다. 예외 코드는 DSM 오류 코드다.
     */
    protected function failed(string $api, string $method, Response $response, mixed $error): DriverException
    {
        $code = is_array($error) && is_numeric($error['code'] ?? null) ? (int) $error['code'] : null;
        $detail = is_array($error) ? $this->detail($error['errors'] ?? null) : null;

        if ($response->tooManyRequests() || ($detail !== null && stripos($detail, 'too fast') !== false)) {
            $retryAfter = $response->header('Retry-After');

            return new RateLimitedException(
                $this->mask("Synology WebAPI [{$api}.{$method}]가 요청이 너무 잦다고 거절했습니다: {$detail}"),
                $response,
                is_numeric($retryAfter) ? max(1, (int) $retryAfter) : self::RATE_LIMIT_RETRY_AFTER,
            );
        }

        $reason = match (true) {
            $code !== null => "DSM 오류 코드 {$code}".($detail === null ? '' : " ({$detail})").'. '.$this->hint($code),
            $error === null && ! $response->successful() => "HTTP {$response->status()} 응답을 받았습니다. NAS 주소(url)가 Chat 이 설치된 DSM 인지 확인하세요.",
            default => 'WebAPI 응답 형식이 아닙니다. NAS 주소(url)가 Chat 이 설치된 DSM 인지 확인하세요.',
        };

        return new DriverException($this->mask("Synology WebAPI [{$api}.{$method}] 요청이 실패했습니다: {$reason}"), $code ?? 0);
    }

    /**
     * DSM 공통 오류 코드에 대한 안내. 패키지별 코드는 알려진 의미가 없어 토큰과 주소를 확인하라고만 한다.
     */
    protected function hint(int $code): string
    {
        return match ($code) {
            101, 114, 120 => '요청 파라미터가 잘못되었습니다.',
            102, 103, 104 => 'API 를 찾을 수 없습니다. Chat 패키지가 실행 중이고 NAS 주소(url)가 맞는지 확인하세요.',
            105 => '권한이 없습니다. 토큰과 봇이 활성화되어 있는지 확인하세요.',
            109, 110, 111, 117, 118 => 'NAS 가 바쁘거나 네트워크가 불안정합니다. 잠시 뒤 다시 시도하세요.',
            default => '토큰과 NAS 주소(url)를 확인하세요.',
        };
    }

    protected function detail(mixed $errors): ?string
    {
        $detail = match (true) {
            is_string($errors) => $errors,
            is_array($errors) && $errors !== [] => (string) json_encode($errors, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => '',
        };

        return trim($detail) === '' ? null : mb_strimwidth(trim($detail), 0, 300, '…');
    }

    protected function mask(string $message): string
    {
        return $this->token === '' ? $message : str_replace([$this->token, rawurlencode($this->token)], self::MASK, $message);
    }
}
