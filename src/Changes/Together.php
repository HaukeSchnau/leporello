<?php

declare(strict_types=1);

namespace Leporello\Changes;

/** A Change set to publish on the spot (Publish::write()), and what comes true in `pending/` with it and only with it. */
final readonly class Together
{
    /**
     * @param ?ChangeSet $was the set as it is pending now, when it is, which it is again unless it goes live or waits
     * @param list<ChangeSet> $put
     * @param list<string> $drop IDs
     * @param bool $mayWait whether a set that conflicts stays pending for a person to resolve; a draft stays the draft it was
     */
    public function __construct(public ChangeSet $set, public ?ChangeSet $was = null, public array $put = [], public array $drop = [], public bool $mayWait = true) {}
}
