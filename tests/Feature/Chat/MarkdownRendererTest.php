<?php

declare(strict_types=1);

use Sejongtf\Converse\Synology\Chat\MarkdownRenderer;

it('converts markdown to synology chat formatting', function (string $markdown, string $expected) {
    expect(MarkdownRenderer::render($markdown))->toBe($expected);
})->with([
    'bold' => ['**굵게** 와 __밑줄 굵게__', '*굵게* 와 *밑줄 굵게*'],
    'bold at line edges' => ["**처음**\n끝 **마지막**", "*처음*\n끝 *마지막*"],
    'bold glued to a particle' => ['**3건**이 남았습니다', "*3건*\u{FEFF}이 남았습니다"],
    'bold after a letter' => ['총**3건**', "총\u{FEFF}*3건*"],
    'bold before punctuation' => ['**승인**, **반려**.', "*승인*\u{FEFF}, *반려*\u{FEFF}."],
    'adjacent bolds' => ['**가****나** 끝', "*가*\u{FEFF}*나* 끝"],
    'strikethrough' => ['~~취소~~ 끝', '~취소~ 끝'],
    'bold inside strikethrough' => ['~~**굵은 취소**~~이', "~*굵은 취소*~\u{FEFF}이"],
    'strikethrough inside bold' => ['**바깥 ~~안쪽~~** 끝', '*바깥 ~안쪽~* 끝'],
    'list' => ["- 첫째\n+ 둘째\n* 셋째", "* 첫째\n* 둘째\n* 셋째"],
    'list item with bold' => ['- **승인** 대기', '* *승인* 대기'],
    'nested and numbered lists' => ["  - 하위\n1. 번호\n> - 인용", "  - 하위\n1. 번호\n> - 인용"],
    'dashes that are not list items' => ["---\n-5도\n-\t", "---\n-5도\n-\t"],
    'code glued after text' => ['글자`코드`이 (`괄호`) `처음`', "글자\u{FEFF}`코드`이 (\u{FEFF}`괄호`) `처음`"],
    'code after bold' => ['**굵게**`코드`', "*굵게*\u{FEFF}`코드`"],
    'code block language' => ["```php\necho 1;\n```\n```\n그대로\n```", "```\necho 1;\n```\n```\n그대로\n```"],
    'quote' => ["> 첫 줄\n>\n> **굵게** 인용", "> 첫 줄\n> \n> *굵게* 인용"],
    'heading' => ["## 제목 ##\n본문", "*제목*\n본문"],
    'bold inside heading' => ['# **결재** 현황', '*결재 현황*'],
    'heading with a link' => ['# [결재함](https://approvals.test)', '<https://approvals.test|결재함>'],
    'link' => ['[결재함](https://approvals.test/docs)', '<https://approvals.test/docs|결재함>'],
    'image' => ['![차트](https://approvals.test/chart.png)', '<https://approvals.test/chart.png|차트>'],
    'link without label' => ['[](https://approvals.test)', '<https://approvals.test>'],
    'link label same as url' => ['[https://approvals.test](https://approvals.test)', '<https://approvals.test>'],
    'bold link label' => ['[**중요**](https://approvals.test)', '<https://approvals.test|중요>'],
    'bold around a link' => ['**[결재함](https://approvals.test)** 확인', '<https://approvals.test|결재함> 확인'],
    'bold around code' => ['**`code`** 실행', '`code` 실행'],
    'bold around a hashtag' => ['**이슈 #12** 끝', '이슈 #12 끝'],
    'separator in link label' => ['[a|b>c](https://approvals.test)', '<https://approvals.test|a b c>'],
    'non-http link' => ['[메일](mailto:a@b.test)', '[메일](mailto:a@b.test)'],
    'padded markers' => ['** 띄움 ** ~~ 띄움 ~~', '** 띄움 ** ~~ 띄움 ~~'],
    'marker characters in input' => ["\x1E**굵게**\x1F\x1C\x1D 끝", '*굵게* 끝'],
    'underscores inside words' => ['snake__case__name', 'snake__case__name'],
    'plain text' => ['그대로 둔다 * - > 1.', '그대로 둔다 * - > 1.'],
]);

it('leaves code untouched', function () {
    $markdown = "`**x**` 와 [링크](https://a.test)\n```\n# 주석\n- 항목 **굵게** [l](https://b.test)\n```";

    expect(MarkdownRenderer::render($markdown))
        ->toBe("`**x**` 와 <https://a.test|링크>\n```\n# 주석\n- 항목 **굵게** [l](https://b.test)\n```");
});

it('bolds only text chat can render as bold', function () {
    expect(MarkdownRenderer::bold('금액:'))->toBe('*금액:*')
        ->and(MarkdownRenderer::bold(' 금액'))->toBe(' 금액')
        ->and(MarkdownRenderer::bold('a*b'))->toBe('a*b')
        ->and(MarkdownRenderer::bold("두\n줄"))->toBe("두\n줄")
        ->and(MarkdownRenderer::bold('담당 @u:5'))->toBe('담당 @u:5')
        ->and(MarkdownRenderer::bold(':smile: 완료'))->toBe(':smile: 완료')
        ->and(MarkdownRenderer::bold('https://a.test'))->toBe('https://a.test')
        ->and(MarkdownRenderer::bold('이메일 a@b.test'))->toBe('*이메일 a@b.test*');
});

it('builds links', function () {
    expect(MarkdownRenderer::link('https://a.test'))->toBe('<https://a.test>')
        ->and(MarkdownRenderer::link('https://a.test', ' 라벨 '))->toBe('<https://a.test|라벨>');
});
