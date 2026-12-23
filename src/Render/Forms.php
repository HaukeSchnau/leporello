<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Forms\Inbox;
use Leporello\Forms\Outcome;

/**
 * The forms of one render of one Page: whether they take posts, what became of the post this
 * request made, and whether the Page printed one, which keeps it out of the HTML cache.
 */
final class Forms
{
    private bool $printed = false;

    /**
     * @param ?Inbox $inbox where posts go, or null where forms are off: in a preview, the panel and an Export
     * @param ?Outcome $outcome what became of this request's post
     */
    public function __construct(
        public readonly ?Inbox $inbox = null,
        public readonly ?Outcome $outcome = null,
    ) {}

    public function markPrinted(): void
    {
        $this->printed = true;
    }

    /** Whether the Page holds a form that takes posts. */
    public function takesPosts(): bool
    {
        return $this->printed && $this->inbox !== null;
    }
}
