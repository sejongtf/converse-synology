<?php

declare(strict_types=1);

use Sejongtf\Converse\Synology\Support\TextChunker;
use Sejongtf\Converse\Synology\Support\Tokens;
use Sejongtf\Converse\Synology\Support\Value;

describe('Tokens', function () {
    it('reads an array or a comma-separated string', function (mixed $config, array $expected) {
        expect(Tokens::from($config)->all())->toBe($expected);
    })->with([
        'array' => [['a', ' b ', '', 3], ['a', 'b']],
        'comma string' => ['a, b,,c ', ['a', 'b', 'c']],
        'empty string' => ['', []],
        'null' => [null, []],
    ]);

    it('matches tokens exactly', function () {
        $tokens = Tokens::from(['secret', 'other']);

        expect($tokens->matches('other'))->toBeTrue()
            ->and($tokens->matches('SECRET'))->toBeFalse()
            ->and($tokens->matches(''))->toBeFalse()
            ->and($tokens->matches(null))->toBeFalse()
            ->and(Tokens::from([])->isEmpty())->toBeTrue()
            ->and(Tokens::from([''])->matches(''))->toBeFalse();
    });
});

describe('Value', function () {
    it('accepts positive integer ids only', function (mixed $value, ?string $expected) {
        expect(Value::id($value))->toBe($expected);
    })->with([
        'int' => [5, '5'],
        'string' => ['146028888230', '146028888230'],
        'leading zeros' => ['007', '7'],
        'zero' => ['0', null],
        'zero int' => [0, null],
        'negative' => [-1, null],
        'float' => [1.5, null],
        'letters' => ['abc', null],
        'path' => ['../1', null],
        'empty' => ['', null],
        'null' => [null, null],
    ]);

    it('trims strings and rejects blanks and non-scalars', function () {
        expect(Value::string(' a '))->toBe('a')
            ->and(Value::string(12))->toBe('12')
            ->and(Value::string(' '))->toBeNull()
            ->and(Value::string(['a']))->toBeNull();
    });

    it('accepts non-empty string tokens untouched', function () {
        expect(Value::token(' t '))->toBe(' t ')
            ->and(Value::token(''))->toBeNull()
            ->and(Value::token(123))->toBeNull()
            ->and(Value::token(['t']))->toBeNull();
    });
});

describe('TextChunker', function () {
    it('splits on line breaks first and by length otherwise', function (string $text, int $max, array $expected) {
        expect(TextChunker::split($text, $max))->toBe($expected);
    })->with([
        'short' => ['가나다', 5, ['가나다']],
        'empty' => ['', 5, ['']],
        'line break' => ["가나\n다라마바", 3, ['가나', '다라마', '바']],
        'no line break' => ['가나다라마', 2, ['가나', '다라', '마']],
        // 맨 앞 줄바꿈에서 자르면 빈 메시지가 생기므로 길이로 자른다.
        'leading line break' => ["\n가나다", 2, ["\n가", '나다']],
    ]);
});
