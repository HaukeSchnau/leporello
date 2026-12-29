<?php

declare(strict_types=1);

namespace Leporello\Changes;

/**
 * A press named the ID of the set it makes (Publish::newId()), and nothing can say any more whether it arrived before:
 * the ID's own time is more than a day from now, or older than the log reaches back. So nothing is made, and the person
 * presses again.
 */
final class PressAgain extends \RuntimeException {}
