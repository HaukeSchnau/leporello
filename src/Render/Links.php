<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Pages;
use Leporello\Schema\Link;
use Leporello\SiteFiles;

/** Turns a stored link target into the URL a visitor follows, as it is at render time. */
final class Links
{
    private ?Pages $pages = null;

    public function __construct(private readonly SiteFiles $site) {}

    /**
     * The URL of $target, or null when it is no allowed target or names no public Page. An external
     * URL stays as it is. A Page reference becomes the Page's path in the URL tree, so a moved Page
     * keeps its links.
     */
    public function href(mixed $target): ?string
    {
        if (!is_string($target) || !Link::allows($target)) {
            return null;
        }
        $reference = Link::reference($target);
        if ($reference === null) {
            return $target;
        }
        [$id, $fragment] = $reference;
        $url = Ids::isPage($id) ? $this->page($id) : self::media($id);

        return $url === null || $fragment === null ? $url : "$url#$fragment";
    }

    /** The media file's folder. Which file in it a visitor gets is for the media library to decide. */
    public static function media(string $id): string
    {
        return "/media/$id/";
    }

    private function page(string $id): ?string
    {
        $this->pages ??= new Pages($this->site->content, new AtomicFiles("{$this->site->content}/.changes/tmp"));
        $path = $this->pages->pathOf($id);
        if ($path === null || $this->pages->get($id)->status === 'draft') {
            return null;
        }

        return $path === 'home' ? '/' : "/$path/";
    }
}
