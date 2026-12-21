<?php

declare(strict_types=1);

namespace Leporello\Search;

/**
 * The browser's search client as `leporello build` writes it into a Site: the bundle the package ships
 * in `js/search.min.js`, under a name made from its bytes, and the `<script>` that loads it, which
 * the layout prints as `$search`. The client mounts every `<form data-search>` on the page.
 */
final readonly class SearchClient
{
    /** @return array<string, string> each file to write, by its path under `build/` */
    public static function files(): array
    {
        $bytes = (string) file_get_contents(dirname(__DIR__, 2) . '/js/search.min.js');
        $name = 'assets/search.' . substr(hash('sha256', $bytes), 0, 16) . '.js';

        return [$name => $bytes, 'search.html' => "<script type=\"module\" src=\"/$name\"></script>\n"];
    }
}
