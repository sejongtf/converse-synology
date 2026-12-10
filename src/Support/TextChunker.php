<?php

declare(strict_types=1);

namespace Sejongtf\Converse\Synology\Support;

/**
 * 메시지 길이 제한에 맞춰 텍스트를 나눈다.
 */
final class TextChunker
{
    /**
     * 줄 경계를 우선해 `$max` 자(코드 포인트) 이하로 나눈다. 줄 경계가 없으면 `$max` 자에서 자른다.
     * 빈 텍스트도 한 조각으로 본다.
     *
     * @return non-empty-list<string>
     */
    public static function split(string $text, int $max): array
    {
        $max = max(1, $max);
        $chunks = [];

        while (mb_strlen($text) > $max) {
            $head = mb_substr($text, 0, $max);
            $break = mb_strrpos($head, "\n");
            $length = $break === false || $break === 0 ? $max : $break;

            $chunks[] = mb_substr($text, 0, $length);
            $text = ltrim(mb_substr($text, $length), "\n");
        }

        $chunks[] = $text;

        return $chunks;
    }
}
