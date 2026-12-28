<?php

declare(strict_types=1);

namespace Leporello\Tests;

/** Where a test's server can listen. */
final class FreeAddress
{
    /** @var array<int, resource> the ports this process has taken, each with the lock it holds to its end */
    private static array $taken = [];

    /**
     * `127.0.0.1:<port>`, the port below those the system gives to outgoing connections. A test run has thousands of
     * them, and one could take the port before the server does. Test classes run side by side (scripts/phpunit.sh), and
     * between the look at a port and the server on it another class could choose the same one, so each port has a lock.
     */
    public static function next(): string
    {
        $folder = '/tmp/leporello-test-ports';
        if (!is_dir($folder) && !@mkdir($folder) && !is_dir($folder)) {
            throw new \RuntimeException("$folder can't be made.");
        }
        while (true) {
            $port = random_int(10_000, 29_999);
            $lock = isset(self::$taken[$port]) ? false : @fopen("$folder/$port", 'ce');
            if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                continue;
            }
            $probe = @stream_socket_server("tcp://127.0.0.1:$port");
            if ($probe !== false) {
                fclose($probe);
                self::$taken[$port] = $lock;

                return "127.0.0.1:$port";
            }
        }
    }
}
