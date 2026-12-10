<?php

declare(strict_types=1);

namespace Sejongtf\Converse\Synology\Chat;

use Laravel\Converse\Drivers\PlaceholderTokens;

/**
 * Markdown 을 Synology Chat 메시지 서식으로 바꾼다. 데스크탑·웹 클라이언트 기준이다.
 *
 * 링크·이미지는 Chat 링크(`<url|텍스트>`)로, 굵게·제목은 `*텍스트*` 로, 취소선은 `~텍스트~` 로,
 * 줄 맨 앞의 `- 항목`·`+ 항목` 은 Chat 목록 `* 항목` 으로 바꾸고 코드와 나머지는 그대로 둔다.
 * Chat 목록은 들여쓰기·번호를 지원하지 않으므로 들여쓴 항목과 번호 목록은 그대로 둔다.
 * 코드 블록의 언어 이름은 Chat 이 블록 첫 줄로 보여 주므로 지우고, 인용 안의 빈 줄 `>` 는 Chat 이
 * 인용으로 보지 않으므로 `> ` 로 바꾼다. 모바일 앱과 푸시 알림은 굵게·취소선을 표시하지 않고 기호를
 * 그대로 보여 준다(Chat 2.x 기준).
 *
 * Chat 웹 UI 파서는 `*…*`·`~…~` 앞뒤가 공백이나 줄 경계일 때만 서식을 적용한다. `**3건**이` 처럼
 * 글자에 붙으면 그 사이에 폭 없는 공백 U+FEFF 를 넣는다. 인라인 코드는 앞쪽만 경계가 필요하다. 파서의 `\s` 가 이 문자를 공백으로 보기 때문이다.
 * 경계는 전체 텍스트가 정해진 뒤에야 알 수 있으므로, 서식은 먼저 표지 문자로 감싸 두고 마지막에 확정한다.
 * 링크·코드처럼 Chat 이 따로 떼어 해석하는 토큰을 감싼 서식은 적용될 수 없어 표시를 벗긴다.
 *
 * 바꾼 결과는 `PlaceholderTokens` 로 자리표시자에 넣어 두므로, 코드 안의 `**` 나 링크 텍스트의
 * `#` 처럼 이미 처리한 부분을 뒤 규칙이 다시 건드리지 않는다. 규칙은 배열 순서대로 적용된다.
 */
class MarkdownRenderer
{
    protected const string CODE_BLOCK = '/```.*?```/s';

    protected const string CODE = '/`[^`\n]+`/';

    protected const string LINK = '/!?\[([^\]\n]*)\]\((https?:\/\/[^\s)]+)\)/u';

    protected const string CODE_LANGUAGE = '/^```[\w+#.-]+(?=\n)/';

    protected const string EMPTY_QUOTE_LINE = '/^>[ \t]*$/m';

    protected const string LIST_ITEM = '/^[-+][ \t]+(?=\S)/m';

    protected const string HEADING = '/^[ \t]{0,3}#{1,6}[ \t]+(.+?)[ \t#]*$/mu';

    protected const string UNDERSCORE_BOLD = '/(?<![\p{L}\p{N}_])__(?=\S)(.+?)(?<=\S)__(?![\p{L}\p{N}_])/u';

    /** 서식 후보를 감싸는 표지. 입력에서 미리 지운다. */
    protected const string BOLD_OPEN = "\x1E";

    protected const string STRIKE_OPEN = "\x1C";

    protected const string CLOSE = "\x1F";

    /** 인라인 코드 앞 표지. 앞 글자가 경계가 아니면 U+FEFF 로 바뀐다. */
    protected const string CODE_OPEN = "\x1D";

    /** Chat 파서가 서식 경계로 보는 공백. JavaScript `\s` 처럼 U+FEFF 를 포함한다. */
    protected const string SPACE = '[\s\x{FEFF}]';

    protected const string BOUNDARY = "\u{FEFF}";

    /**
     * Chat 이 서식 안에서 따로 떼어 해석하는 토큰: 코드, 링크, URL, 스티커, 해시태그, 멘션.
     * 이것이 들어 있으면 서식이 토큰 경계에서 끊겨 기호가 그대로 보인다.
     */
    protected const string BREAKS_EMPHASIS = '/[`<]|https?:\/\/|:[-+\w]+:|(?:^|[\s\x{FEFF}])(?:#\S|@(?:u:|channel|here))/u';

    public static function render(string $markdown): string
    {
        $markdown = str_replace([static::BOLD_OPEN, static::STRIKE_OPEN, static::CLOSE, static::CODE_OPEN], '', PlaceholderTokens::strip($markdown));

        return static::resolve(static::inline($markdown));
    }

    /**
     * Synology Chat 링크. 라벨에 구분자(`|`, `>`)가 있으면 링크가 깨지므로 공백으로 바꾼다.
     */
    public static function link(string $url, ?string $label = null): string
    {
        $label = $label === null ? '' : trim(str_replace(['|', '>'], ' ', $label));

        return $label === '' || $label === $url ? "<{$url}>" : "<{$url}|{$label}>";
    }

    /**
     * 굵게 표시한 텍스트. Chat 이 굵게로 해석할 수 없는 내용이면 그대로 돌려준다.
     * 앞뒤 경계는 호출하는 쪽이 공백이나 줄 경계로 맞춰야 한다.
     */
    public static function bold(string $text): string
    {
        return static::canEmphasize($text, '*') ? "*{$text}*" : $text;
    }

    protected static function inline(string $markdown): string
    {
        return PlaceholderTokens::protect($markdown, [
            static::CODE_BLOCK => fn (array $match): string => (string) preg_replace(static::CODE_LANGUAGE, '```', $match[0]),
            static::CODE => fn (array $match): string => static::CODE_OPEN.$match[0],
            static::EMPTY_QUOTE_LINE => fn (array $match): string => '> ',
            static::LINK => fn (array $match): string => static::link($match[2], static::plain($match[1])),
            static::LIST_ITEM => fn (array $match): string => '* ',
            // 제목 안의 굵게는 벗겨 낸다. 그대로 두면 굵게가 겹친다.
            static::HEADING => fn (array $match): string => static::wrap(static::BOLD_OPEN, static::inline(static::plain($match[1]))),
            PlaceholderTokens::BOLD => fn (array $match): string => static::emphasis(static::BOLD_OPEN, $match),
            static::UNDERSCORE_BOLD => fn (array $match): string => static::emphasis(static::BOLD_OPEN, $match),
            PlaceholderTokens::STRIKE => fn (array $match): string => static::emphasis(static::STRIKE_OPEN, $match),
        ], fn (string $text): string => $text);
    }

    /**
     * `** 띄움 **` 처럼 안쪽 끝이 공백이면 Markdown 에서도 서식이 아니므로 그대로 둔다.
     *
     * @param  array<int|string, string>  $match
     */
    protected static function emphasis(string $open, array $match): string
    {
        return preg_match('/^\s|\s$/u', $match[1]) === 1 ? $match[0] : static::wrap($open, static::inline($match[1]));
    }

    protected static function wrap(string $open, string $text): string
    {
        return $open.$text.static::CLOSE;
    }

    /**
     * 표지로 감싼 서식 후보를 안쪽부터 확정한다. 내용이 서식으로 해석될 수 있으면 기호로 감싸고,
     * 앞뒤가 경계가 아니면 U+FEFF 를 넣는다. 아니면 표지만 지운다.
     * 바로 바깥 서식의 시작·끝은 경계이고, 바로 옆 서식은 경계가 아니다.
     */
    protected static function resolve(string $text): string
    {
        $innermost = '/(['.static::BOLD_OPEN.static::STRIKE_OPEN.'])([^'.static::BOLD_OPEN.static::STRIKE_OPEN.static::CLOSE.']*)'.static::CLOSE.'/';

        while (preg_match($innermost, $text) === 1) {
            $current = $text;
            $text = (string) preg_replace_callback($innermost, function (array $match) use ($current): string {
                [$whole, $at] = $match[0];
                $marker = $match[1][0] === static::BOLD_OPEN ? '*' : '~';
                $inner = $match[2][0];

                if (! static::canEmphasize($inner, $marker)) {
                    return $inner;
                }

                $before = substr($current, 0, $at);
                $after = substr($current, $at + strlen($whole));
                $lead = preg_match('/(?:^|'.static::SPACE.'|['.static::BOLD_OPEN.static::STRIKE_OPEN.'])$/u', $before) === 1 ? '' : static::BOUNDARY;
                $trail = preg_match('/^(?:'.static::SPACE.'|'.static::CLOSE.'|$)/u', $after) === 1 ? '' : static::BOUNDARY;

                return $lead.$marker.$inner.$marker.$trail;
            }, $text, flags: PREG_OFFSET_CAPTURE);
        }

        $text = (string) preg_replace(
            ['/(?<=[^\s\x{FEFF}])'.static::CODE_OPEN.'/u', '/'.static::CODE_OPEN.'/'],
            [static::BOUNDARY, ''],
            $text,
        );

        // 서식 둘이 맞붙으면 양쪽에서 넣은 경계가 겹친다.
        return (string) preg_replace('/\x{FEFF}{2,}/u', static::BOUNDARY, $text);
    }

    /**
     * Chat 의 서식 규칙: 내용은 공백으로 시작하거나 끝나지 않고, 같은 기호와 줄바꿈이 없으며,
     * 따로 해석되는 토큰을 품지 않는다.
     */
    protected static function canEmphasize(string $text, string $marker): bool
    {
        $m = preg_quote($marker, '/');

        return preg_match('/^[^\s\x{FEFF}'.$m.'](?:[^'.$m.'\n]*[^\s\x{FEFF}'.$m.'])?$/u', $text) === 1
            && preg_match(static::BREAKS_EMPHASIS, $text) !== 1;
    }

    /**
     * 굵게 표시를 벗긴다. 링크 라벨과 제목은 그 자체로 강조되므로 안쪽 표시가 필요 없다.
     */
    protected static function plain(string $text): string
    {
        return (string) preg_replace(['/\*\*(.+?)\*\*/s', static::UNDERSCORE_BOLD], '$1', $text);
    }
}
