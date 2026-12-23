<?php

declare(strict_types=1);

namespace Leporello\Tests;

/** The Site's clock is the test's, so a test shows a form at one second and sends it at another. Needs Webspace. */
trait FormClock
{
    /** A moment the tests start from, so every clock in them is fixed. */
    private const int SHOWN_AT = 1798268400;

    /** Serves the Site from a fresh server whose clock stands at $time. */
    private function clockAt(int $time): void
    {
        $this->restartServer(['LEPORELLO_TEST_NOW' => gmdate('Y-m-d\TH:i:s\Z', $time)]);
    }
}
