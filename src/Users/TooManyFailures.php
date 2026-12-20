<?php

declare(strict_types=1);

namespace Leporello\Users;

/** A login refused before the password was checked, because the account or the address failed too often. */
final class TooManyFailures extends \RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct("Too many failed logins; retry in $retryAfterSeconds s.");
    }
}
