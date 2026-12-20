<?php

declare(strict_types=1);

namespace Leporello;

/** A file under `content/` that Leporello cannot read or a request it refuses. */
final class ContentError extends \RuntimeException {}
