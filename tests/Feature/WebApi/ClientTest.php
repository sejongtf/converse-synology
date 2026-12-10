<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Exceptions\AttachmentTooLargeException;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\RateLimitedException;
use Sejongtf\Converse\Synology\WebApi\Client;

function webApiClient(): Client
{
    return new Client(CHAT_URL, CHAT_BOT_TOKEN);
}

/**
 * 예외를 잡아 돌려준다. 던지지 않으면 테스트를 실패시킨다.
 */
function webApiFailure(Closure $call): Throwable
{
    try {
        $call();
    } catch (Throwable $exception) {
        return $exception;
    }

    throw new RuntimeException('예외가 나야 한다.');
}

describe('baseUrl', function () {
    it('normalizes the configured address', function (?string $url, ?string $expected) {
        expect(Client::baseUrl($url))->toBe($expected);
    })->with([
        'plain' => ['https://nas.test:5001', 'https://nas.test:5001'],
        'trailing slash' => ['https://nas.test:5001/', 'https://nas.test:5001'],
        'entry point' => ['https://nas.test:5001/webapi/entry.cgi', 'https://nas.test:5001'],
        'incoming webhook url' => ['https://nas.test:5001/webapi/entry.cgi?api=SYNO.Chat.External&method=incoming&version=2&token=%22abc%22', 'https://nas.test:5001'],
        'webapi directory' => ['https://nas.test:5001/webapi/', 'https://nas.test:5001'],
        'other cgi' => ['http://nas.test/webapi/query.cgi', 'http://nas.test'],
        'path prefix' => ['https://example.test/nas/webapi/entry.cgi', 'https://example.test/nas'],
        'surrounding spaces' => ['  https://nas.test  ', 'https://nas.test'],
        'no scheme' => ['nas.test:5001', null],
        'other scheme' => ['ftp://nas.test', null],
        'empty' => ['', null],
        'null' => [null, null],
    ]);
});

describe('call', function () {
    it('posts the API, method, version and token as a form and returns data', function () {
        Http::fake(['nas.test:5001/*' => Http::response(chatOk(['users' => []]))]);

        $data = webApiClient()->call('SYNO.Chat.External', 2, 'chatbot', [
            'payload' => ['user_ids' => [5], 'text' => '한글 / 슬래시'],
            'flag' => true,
            'post_id' => 12,
            'skipped' => null,
        ]);

        expect($data)->toBe(['users' => []]);

        Http::assertSent(function (HttpRequest $request): bool {
            expect($request->method())->toBe('POST')
                ->and($request->url())->toBe(CHAT_ENDPOINT)
                ->and($request->isForm())->toBeTrue()
                ->and($request->data())->toBe([
                    'api' => 'SYNO.Chat.External',
                    'version' => '2',
                    'method' => 'chatbot',
                    'token' => CHAT_BOT_TOKEN,
                    'payload' => '{"user_ids":[5],"text":"한글 / 슬래시"}',
                    'flag' => 'true',
                    'post_id' => '12',
                ]);

            return true;
        });
    });

    it('lets the token parameter not be overridden', function () {
        Http::fake(['nas.test:5001/*' => Http::response(chatOk())]);

        webApiClient()->call('SYNO.Chat.External', 2, 'user_list', ['token' => 'other', 'api' => 'SYNO.Other']);

        Http::assertSent(fn (HttpRequest $request): bool => $request['token'] === CHAT_BOT_TOKEN && $request['api'] === 'SYNO.Chat.External');
    });

    it('returns an empty array when the response has no data', function () {
        Http::fake(['nas.test:5001/*' => Http::response(['success' => true])]);

        expect(webApiClient()->call('SYNO.Chat.External', 2, 'chatbot'))->toBe([]);
    });

    it('turns an error envelope into a driver exception carrying the DSM code', function () {
        Http::fake(['nas.test:5001/*' => Http::response(['success' => false, 'error' => ['code' => 105, 'errors' => 'no permission']])]);

        $exception = webApiFailure(fn () => webApiClient()->call('SYNO.Chat.External', 2, 'chatbot'));

        expect($exception)->toBeInstanceOf(DriverException::class)
            ->and($exception->getCode())->toBe(105)
            ->and($exception->getMessage())->toContain('SYNO.Chat.External.chatbot')
            ->and($exception->getMessage())->toContain('105')
            ->and($exception->getMessage())->toContain('no permission');
    });

    it('rejects a response that is not a WebAPI envelope', function (mixed $body, int $status, string $message) {
        Http::fake(['nas.test:5001/*' => Http::response($body, $status)]);

        $exception = webApiFailure(fn () => webApiClient()->call('SYNO.Chat.External', 2, 'chatbot'));

        expect($exception)->toBeInstanceOf(DriverException::class)
            ->and($exception->getMessage())->toContain($message);
    })->with([
        'html page' => ['<html>login</html>', 200, '형식이 아닙니다'],
        'json without success' => [['data' => []], 200, '형식이 아닙니다'],
        'server error' => ['oops', 502, 'HTTP 502'],
    ]);

    it('masks the token in every failure message', function () {
        Http::fake(['nas.test:5001/*' => Http::response(['success' => false, 'error' => ['code' => 120, 'errors' => 'bad token '.CHAT_BOT_TOKEN]])]);

        expect(webApiFailure(fn () => webApiClient()->call('SYNO.Chat.External', 2, 'chatbot'))->getMessage())
            ->not->toContain(CHAT_BOT_TOKEN)
            ->toContain('[토큰]');
    });

    it('turns a connection failure into a driver exception without the token', function () {
        Http::fake(fn () => throw new ConnectionException('cURL error 7: refused '.CHAT_BOT_TOKEN));

        $exception = webApiFailure(fn () => webApiClient()->call('SYNO.Chat.External', 2, 'chatbot'));

        expect($exception)->toBeInstanceOf(DriverException::class)
            ->and($exception->getMessage())->toContain('연결하지 못했습니다')
            ->and($exception->getMessage())->not->toContain(CHAT_BOT_TOKEN);
    });

    it('reports rate limiting so Converse can retry later', function (mixed $response, int $retryAfter) {
        Http::fake(['nas.test:5001/*' => $response]);

        $exception = webApiFailure(fn () => webApiClient()->call('SYNO.Chat.External', 2, 'chatbot'));

        expect($exception)->toBeInstanceOf(RateLimitedException::class)
            ->and($exception->retryAfter())->toBe($retryAfter);
    })->with([
        'create post too fast' => [fn () => Http::response(['success' => false, 'error' => ['code' => 411, 'errors' => 'create post too fast']]), Client::RATE_LIMIT_RETRY_AFTER],
        'HTTP 429 with Retry-After' => [fn () => Http::response('', 429, ['Retry-After' => '7']), 7],
    ]);
});

describe('download', function () {
    it('returns the file bytes', function () {
        Http::fake(['nas.test:5001/*' => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf'])]);

        expect(webApiClient()->download('SYNO.Chat.External', 2, 'post_file_get', ['post_id' => 1], 1024, 30))->toBe('%PDF-1.4');

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === CHAT_ENDPOINT
            && $request['method'] === 'post_file_get'
            && $request['token'] === CHAT_BOT_TOKEN);
    });

    it('stops at the size limit', function (array $headers) {
        Http::fake(['nas.test:5001/*' => Http::response('12345', 200, $headers)]);

        expect(fn () => webApiClient()->download('SYNO.Chat.External', 2, 'post_file_get', ['post_id' => 1], 4, 30))
            ->toThrow(AttachmentTooLargeException::class);
    })->with([
        'body only' => [['Content-Type' => 'application/octet-stream']],
        'declared length' => [['Content-Type' => 'application/octet-stream', 'Content-Length' => '5']],
    ]);

    it('treats an error envelope as a failure', function (string $contentType) {
        Http::fake(['nas.test:5001/*' => Http::response('{"success":false,"error":{"code":117}}', 200, ['Content-Type' => $contentType])]);

        $exception = webApiFailure(fn () => webApiClient()->download('SYNO.Chat.External', 2, 'post_file_get', ['post_id' => 1], 1024, 30));

        expect($exception)->toBeInstanceOf(DriverException::class)
            ->and($exception->getCode())->toBe(117);
    })->with(['application/json', 'text/plain; charset=utf-8']);

    it('returns JSON and text files that are not error envelopes', function (string $body, string $contentType) {
        Http::fake(['nas.test:5001/*' => Http::response($body, 200, ['Content-Type' => $contentType])]);

        expect(webApiClient()->download('SYNO.Chat.External', 2, 'post_file_get', ['post_id' => 1], 1024, 30))->toBe($body);
    })->with([
        'json file' => ['{"success":true}', 'application/json'],
        'json list' => ['[1,2]', 'application/json'],
        'text file' => ['hello', 'text/plain'],
    ]);

    it('rejects a failed HTTP status', function () {
        Http::fake(['nas.test:5001/*' => Http::response('gone', 404)]);

        expect(fn () => webApiClient()->download('SYNO.Chat.External', 2, 'post_file_get', ['post_id' => 1], 1024, 30))
            ->toThrow(DriverException::class, 'HTTP 404');
    });
});
