<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Forms\Inbox;
use Leporello\Forms\Outcome;
use Leporello\Forms\Status;
use Leporello\Schema\Form as FormSchema;

/**
 * `$section->form` or `$embed->form` in a template: printing it renders the Site's form for that
 * Section or Embed. It posts to the Page it is on. After a post, the form that was sent shows how
 * it went: a thank-you in its place, or the visitor's values with what to fix. Where forms are off,
 * as in a preview, it shows disabled.
 */
final readonly class Form implements \Stringable
{
    /**
     * @param string $name the form's name in the Schema
     * @param array<mixed> $entry its entry in the dump
     * @param string $instance the ID of the Section or Embed that places it
     * @param ?string $page the URL of the Page it is on, which it posts to; null for a Page that has none, as in the Kit preview
     * @param string $lang the language of the Page it is on
     * @param bool $isTranslation whether that is another than the source language
     */
    public function __construct(
        private string $name,
        private array $entry,
        private string $instance,
        private Forms $forms,
        private ?string $page,
        private string $lang,
        private bool $isTranslation,
    ) {}

    public function __toString(): string
    {
        $inbox = $this->forms->inbox;
        $outcome = $this->forms->outcome?->instance === $this->instance ? $this->forms->outcome : null;
        $id = self::escape("formular-$this->instance");
        $this->forms->markPrinted();
        if ($outcome?->status === Status::Sent) {
            return "<div class=\"formular\" id=\"$id\" data-form=\"" . self::escape($this->name) . '"><p class="formular-gesendet" role="status">' . self::escape($this->words('thanks') ?? Status::Sent->message($this->lang)) . '</p></div>';
        }

        $action = $this->page === null ? '' : ' action="' . self::escape($this->page) . "#$id\"";
        $say = fn (string $german, string $english): string => $this->lang === 'de' ? $german : $english;
        $html = "<form class=\"formular\" id=\"$id\" data-form=\"" . self::escape($this->name) . "\" method=\"post\"$action>";
        if ($inbox === null) {
            $html .= '<p class="formular-hinweis">' . $say('Hier lässt sich das Formular nicht abschicken.', 'The form cannot be sent from here.') . '</p><fieldset disabled>';
        } else {
            $html .= self::hidden(Inbox::FORM, $this->name) . self::hidden(Inbox::INSTANCE, $this->instance)
                . self::hidden(Inbox::TOKEN, $inbox->token($this->name, $this->instance));
        }
        if ($outcome !== null) {
            $html .= '<p class="formular-hinweis" role="alert">' . $outcome->status->message($this->lang) . '</p>';
        }
        foreach (is_array($this->entry['fields'] ?? null) ? $this->entry['fields'] : [] as $field) {
            if (is_array($field)) {
                $html .= $this->field($field, $outcome);
            }
        }
        if ($inbox !== null) {
            // People never see the trap, and their browsers never fill it in; robots that fill every input do.
            $html .= '<div aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden">'
                . '<label>Website <input name="' . FormSchema::HONEYPOT . '" tabindex="-1" autocomplete="off"></label></div>';
        }
        $html .= '<button type="submit">' . self::escape($this->words('button') ?? $say('Senden', 'Send')) . '</button>';

        return $html . ($inbox === null ? '</fieldset>' : '') . '</form>';
    }

    /** @param array<mixed> $field the Field's entry in the dump */
    private function field(array $field, ?Outcome $outcome): string
    {
        $name = is_string($field['name'] ?? null) ? $field['name'] : '';
        $type = $field['type'] ?? null;
        $id = self::escape("formular-$this->instance-$name");
        $value = $outcome?->values[$name] ?? null;
        $error = $outcome?->errors[$name] ?? null;
        $required = ($field['required'] ?? false) === true;
        $attributes = ' id="' . $id . '" name="' . self::escape($name) . '"' . ($required ? ' required' : '')
            . ($error === null ? '' : " aria-invalid=\"true\" aria-describedby=\"$id-fehler\"");
        $label = self::escape($this->translated('labels', $name) ?? (is_string($field['label'] ?? null) ? $field['label'] : $name)) . ($required ? '<span aria-hidden="true"> *</span>' : '');
        $text = is_string($value) ? self::escape($value) : '';
        $maxLength = is_int($field['maxLength'] ?? null) ? " maxlength=\"{$field['maxLength']}\"" : '';

        $input = match ($type) {
            'toggle' => '<input type="checkbox" value="1"' . $attributes . ($value === true ? ' checked' : '') . '>',
            'select' => '<select' . $attributes . '><option value="">' . ($this->lang === 'de' ? 'Bitte wählen' : 'Please choose') . '</option>' . $this->options($name, $field, $value) . '</select>',
            'email' => '<input type="email" autocomplete="email"' . $attributes . " value=\"$text\">",
            'tel' => '<input type="tel" autocomplete="tel"' . $attributes . " value=\"$text\">",
            default => ($field['multiline'] ?? false) === true
                ? "<textarea rows=\"5\"$attributes$maxLength>$text</textarea>"
                : "<input type=\"text\"$attributes$maxLength value=\"$text\">",
        };
        $help = $this->translated('help', $name) ?? $field['help'] ?? null;
        $help = is_string($help) ? '<p class="formular-hilfe">' . self::escape($help) . '</p>' : '';
        $problem = $error === null ? '' : "<p class=\"formular-fehler\" id=\"$id-fehler\">" . self::escape($error) . '</p>';
        $control = $type === 'toggle' ? "<label for=\"$id\">$input $label</label>" : "<label for=\"$id\">$label</label>$input";

        return '<div class="formular-feld" data-type="' . self::escape(is_string($type) ? $type : '') . "\">$control$help$problem</div>";
    }

    /** What the Schema's thanks() or button() says in the Page's language, or null when it says nothing there. */
    private function words(string $call): ?string
    {
        $words = $this->isTranslation ? $this->translated($call) : $this->entry[$call] ?? null;

        return is_string($words) ? $words : null;
    }

    /** What the Schema says for a Field in the Page's language, or null when it says it in the source language alone. */
    private function translated(string ...$path): ?string
    {
        $text = $this->entry;
        foreach (['translations', $this->lang, ...$path] as $key) {
            $text = is_array($text) ? $text[$key] ?? null : null;
        }

        return is_string($text) ? $text : null;
    }

    /** @param array<mixed> $field */
    private function options(string $name, array $field, mixed $chosen): string
    {
        $html = '';
        foreach (is_array($field['options'] ?? null) ? $field['options'] : [] as $option) {
            if (is_array($option) && is_string($option['value'] ?? null) && is_string($option['label'] ?? null)) {
                $html .= '<option value="' . self::escape($option['value']) . '"' . ($option['value'] === $chosen ? ' selected' : '') . '>' . self::escape($this->translated('options', $name, $option['value']) ?? $option['label']) . '</option>';
            }
        }

        return $html;
    }

    private static function hidden(string $name, string $value): string
    {
        return '<input type="hidden" name="' . $name . '" value="' . self::escape($value) . '">';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
