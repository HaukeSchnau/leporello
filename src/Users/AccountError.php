<?php

declare(strict_types=1);

namespace Leporello\Users;

/** A request about accounts that Leporello refuses, such as a wrong setup secret. */
final class AccountError extends \RuntimeException {}
