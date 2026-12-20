<?php

declare(strict_types=1);

namespace Leporello;

/** The command line does not name a command Leporello knows. */
final class UsageError extends \RuntimeException {}
