<?php

declare(strict_types=1);

namespace Leporello\Users;

/** Someone tried to change what Access doesn't let them change. Nothing was written. */
final class NotYours extends \RuntimeException {}
