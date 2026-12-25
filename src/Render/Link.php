<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * A link Field's value in a template. Printing it gives its URL, and it knows what it leads to, so a
 * template never needs the title typed a second time: `<a href="<?= $ziel ?>"><?= $ziel->target()?->title() ?></a>`.
 */
final readonly class Link extends Url
{
    /** @param \Closure(): (PageView|File|null) $target */
    public function __construct(string $page, string $field, ?string $url, string $origin, private \Closure $target)
    {
        parent::__construct($page, $field, $url, $origin);
    }

    /**
     * The Page or the file it leads to, or null for an external address, an empty link, and a target
     * that is not public or gone. A Page is its Template's typed class, so
     * `$ziel->target() instanceof \Site\TerminPage` opens its Fields.
     */
    public function target(): PageView|File|null
    {
        return ($this->target)();
    }

    /** The file it leads to, or null when it leads anywhere else. */
    public function file(): ?File
    {
        $target = $this->target();

        return $target instanceof File ? $target : null;
    }
}
