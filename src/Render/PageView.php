<?php

declare(strict_types=1);

namespace Leporello\Render;

/** `$page` in a Template and in `site/layout.php`, and each Page of a list from `$pages`. */
abstract readonly class PageView extends View
{
    /**
     * @param array<string, array<mixed>> $fields
     * @param string $lang the language being rendered
     * @param ?string $url the Page's URL in that language, or null for one no URL serves, such as a new Page in the panel's preview
     */
    final public function __construct(Values $values, \stdClass $stored, array $fields, private string $lang, private ?string $url, private Hreflang $hreflang)
    {
        parent::__construct($values, '', $stored, $fields);
    }

    /** The language being rendered, for `<html lang>`. */
    public function lang(): string
    {
        return $this->lang;
    }

    /** Where the Page is, for a link to it from a list. */
    public function url(): Url
    {
        return new Url($this->values->page(), '$path', $this->url);
    }

    public function hreflang(): Hreflang
    {
        return $this->hreflang;
    }

    /** The Page's `title` Field, which also labels it in `$menu`, for the layout's `<title>`. Empty when its Template has none. */
    public function title(): Text
    {
        $title = $this->declares('title') ? $this->read('title') : null;

        return $title instanceof Text ? $title : new Text($this->values->page(), 'title', null);
    }
}
