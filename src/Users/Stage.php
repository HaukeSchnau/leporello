<?php

declare(strict_types=1);

namespace Leporello\Users;

/**
 * How far a session's login got. Only a `full` session acts on anything; the other two reach the
 * routes that finish the login and nothing else.
 */
enum Stage: string
{
    /** The login is done. */
    case Full = 'full';

    /** The password was right, and the account's second factor is still to come. */
    case SecondFactor = 'secondFactor';

    /** An admin's password was right, and the admin has no second factor yet: enrolling one is all they can do. */
    case Enrol = 'enrol';

    /** A login that stopped halfway is worth little to whoever finds its cookie, and it does not last. */
    public function lifetimeSeconds(): int
    {
        return $this === self::Full ? Sessions::LIFETIME_SECONDS : 30 * 60;
    }
}
