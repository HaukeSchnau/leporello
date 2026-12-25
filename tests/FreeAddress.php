<?php

declare(strict_types=1);

namespace Leporello\Tests;

/** Where a test's server can listen. */
final class FreeAddress
{
    /**
     * `127.0.0.1:<port>`, the port below those the system gives to outgoing connections. A test run has thousands of
     * them, and one could take the port before the server does.
     */
    public static function next(): string
    {
        do {
            $address = '127.0.0.1:' . random_int(10_000, 29_999);
            $probe = @stream_socket_server("tcp://$address");
        } while ($probe === false);
        fclose($probe);

        return $address;
    }
}
