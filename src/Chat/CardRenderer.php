<?php

declare(strict_types=1);

namespace Sejongtf\Converse\Synology\Chat;

use Illuminate\Container\Container;
use Laravel\Converse\Cards\ActionElement;
use Laravel\Converse\Cards\ActionRenderer;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardElement;
use Laravel\Converse\Cards\CardRenderer as CardRendererContract;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Image;
use Laravel\Converse\Cards\Link;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Option;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Enums\ButtonStyle;
use Laravel\Converse\Routing\CallbackRegistry;

/**
 * Converse 카드를 Synology Chat 챗봇 payload(`text`, `attachments`)로 바꾼다.
 *
 * Synology Chat의 대화형 개체는 버튼뿐이므로 Select·RadioSelect는 옵션마다 버튼을 만들고,
 * LinkButton은 본문 끝에 링크 줄로 붙인다. `$card->raw()` 에 이 플랫폼 키로 넣은 payload 는
 * 변환 없이 그대로 보낸다.
 *
 * @implements CardRendererContract<string>
 * @implements ActionRenderer<list<array<string, string>>>
 */
final class CardRenderer implements ActionRenderer, CardRendererContract
{
    public const string PLATFORM = SynologyChatDriver::DRIVER;

    /** 버튼 클릭 시 되돌아오는 attachment 식별자. 드라이버는 이 값을 구분에 쓰지 않는다. */
    public const string CALLBACK_ID = 'converse';

    /** @var list<array<string, string>> */
    protected array $buttons = [];

    /** @var list<string> */
    protected array $links = [];

    /**
     * @return array{text?: string, attachments?: list<array<string, mixed>>}
     */
    public static function render(Card $card): array
    {
        $card = Container::getInstance()->make(CallbackRegistry::class)->prepare($card, self::PLATFORM);

        return $card->raw()[self::PLATFORM] ?? (new self)->payload($card);
    }

    /**
     * 렌더러 하나는 카드 하나에만 쓴다. 버튼과 링크는 자식 요소를 렌더링하면서 모인다.
     *
     * @return array{text: string, attachments?: list<array<string, mixed>>}
     */
    protected function payload(Card $card): array
    {
        $body = $card->children()->map(fn (CardElement $child): string => $child->renderWith($this))->all();

        $text = $this->join([
            $card->title() === null ? '' : MarkdownRenderer::bold($card->title()),
            $card->subtitle() ?? '',
            ...$body,
            $this->join($this->links, "\n"),
        ], "\n\n");

        $payload = ['text' => $text === '' ? $card->fallbackText() : $text];

        if (count($this->buttons) > 0) {
            $payload['attachments'] = [[
                'callback_id' => self::CALLBACK_ID,
                'text' => '',
                'actions' => $this->buttons,
            ]];
        }

        return $payload;
    }

    public function renderText(Text $text): string
    {
        return $text->isRaw() ? $text->text() : MarkdownRenderer::render($text->text());
    }

    public function renderImage(Image $image): string
    {
        return MarkdownRenderer::link($image->url(), $image->alt());
    }

    public function renderDivider(Divider $divider): string
    {
        return '———';
    }

    public function renderLink(Link $link): string
    {
        return MarkdownRenderer::link($link->url(), $link->label());
    }

    public function renderFields(Fields $fields): string
    {
        return $fields->children()
            // `*이름*: 값` 은 닫는 별표 뒤에 `:` 가 붙어 굵게가 풀리므로 콜론까지 굵게 감싼다.
            ->map(fn (Field $field): string => MarkdownRenderer::bold("{$field->label()}:").' '.$field->value())
            ->implode("\n");
    }

    public function renderTable(Table $table): string
    {
        $lines = collect([implode(' | ', $table->headers())])
            ->concat($table->rows()->map(fn (array $row): string => implode(' | ', array_map(strval(...), $row))));

        return $this->join([$table->caption() ?? '', ...$lines->all()], "\n");
    }

    public function renderSection(Section $section): string
    {
        return $this->join(
            $section->children()->map(fn (CardElement $child): string => $child->renderWith($this))->all(),
            "\n",
        );
    }

    public function renderActions(Actions $actions): string
    {
        $actions->children()->each(function (ActionElement $action): void {
            array_push($this->buttons, ...$action->renderWith($this));
        });

        return '';
    }

    /** @return list<array<string, string>> */
    public function renderButton(Button $button): array
    {
        return [self::button($button->id(), $button->value(), $button->label(), match ($button->style()) {
            ButtonStyle::Primary => 'green',
            ButtonStyle::Danger => 'red',
            ButtonStyle::Default => 'grey',
        })];
    }

    /** @return list<array<string, string>> */
    public function renderLinkButton(LinkButton $button): array
    {
        $this->links[] = MarkdownRenderer::link($button->url(), $button->label());

        return [];
    }

    /** @return list<array<string, string>> */
    public function renderSelect(Select $select): array
    {
        return $select->options()
            ->map(fn (Option $option): array => self::button($select->id(), $option->value(), $option->label(), 'grey'))
            ->values()
            ->all();
    }

    /** @return list<array<string, string>> */
    public function renderRadioSelect(RadioSelect $select): array
    {
        return $this->renderSelect($select);
    }

    /** @return array<string, string> */
    protected static function button(string $id, ?string $value, string $label, string $style): array
    {
        return ['type' => 'button', 'name' => $id, 'value' => $value ?? '', 'text' => $label, 'style' => $style];
    }

    /** @param  array<int, string>  $parts */
    protected function join(array $parts, string $separator): string
    {
        return implode($separator, array_filter($parts, fn (string $part): bool => trim($part) !== ''));
    }
}
