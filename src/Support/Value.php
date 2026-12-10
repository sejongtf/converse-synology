<?php

declare(strict_types=1);

namespace Sejongtf\Converse\Synology\Support;

/**
 * 웹훅·API 응답에서 꺼낸 값을 정규화한다. 폼 필드는 모두 문자열로 오고 JSON 은 숫자로 오므로
 * 어느 쪽이든 같은 결과를 내야 한다.
 */
final class Value
{
    /**
     * 앞뒤 공백을 지운 비어 있지 않은 스칼라 문자열.
     */
    public static function string(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    /**
     * 양의 정수 ID(사용자, 스레드, 게시물). `0` 은 "없음" 으로 본다.
     */
    public static function id(mixed $value): ?string
    {
        if (is_int($value)) {
            return $value > 0 ? (string) $value : null;
        }

        return is_string($value) && ctype_digit($value) && ltrim($value, '0') !== '' ? ltrim($value, '0') : null;
    }

    /**
     * 토큰은 비어 있지 않은 문자열만 받는다. 배열·숫자는 거부하고 공백도 지우지 않는다.
     */
    public static function token(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
