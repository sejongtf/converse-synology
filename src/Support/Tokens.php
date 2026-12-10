<?php

declare(strict_types=1);

namespace Sejongtf\Converse\Synology\Support;

/**
 * 웹훅 요청을 확인할 때 받아들이는 토큰 목록. 비교는 `hash_equals` 로 한다.
 */
final class Tokens
{
    /**
     * @param  list<string>  $tokens
     */
    private function __construct(private readonly array $tokens) {}

    /**
     * 배열, 또는 쉼표로 구분한 문자열(환경변수)을 받는다. 빈 항목은 버린다.
     */
    public static function from(mixed $tokens): self
    {
        if (is_string($tokens)) {
            $tokens = explode(',', $tokens);
        }

        return new self(array_values(array_filter(
            array_map(fn (mixed $token): string => is_string($token) ? trim($token) : '', is_array($tokens) ? $tokens : []),
            fn (string $token): bool => $token !== '',
        )));
    }

    public function matches(?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }

        foreach ($this->tokens as $expected) {
            if (hash_equals($expected, $token)) {
                return true;
            }
        }

        return false;
    }

    public function isEmpty(): bool
    {
        return $this->tokens === [];
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return $this->tokens;
    }
}
