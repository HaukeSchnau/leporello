<?php

declare(strict_types=1);

namespace Leporello\Render;

/** `$page` in a Template and in `site/layout.php`. */
abstract readonly class PageView extends View
{
    /**
     * @param array<string, array<mixed>> $fields
     * @param string $lang the language being rendered
     */
    final public function __construct(Values $values, \stdClass $stored, array $fields, private string $lang, private Hreflang $hreflang)
    {
        parent::__construct($values, '', $stored, $fields);
    }

    /** The language being rendered, for `<html lang>`. */
    public function lang(): string
    {
        return $this->lang;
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
