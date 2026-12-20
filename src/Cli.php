<?php

declare(strict_types=1);

namespace Leporello;

final class Cli
{
    public const string VERSION = '0.0.0';

    private const string USAGE = "Usage: leporello --version\n";

    /**
     * @param list<string> $arguments the command line without the program name
     * @param resource $stdout
     * @param resource $stderr
     */
    public static function run(array $arguments, $stdout, $stderr): int
    {
        if ($arguments === ['--version']) {
            fwrite($stdout, 'leporello ' . self::VERSION . "\n");

            return 0;
        }

        fwrite($stderr, self::USAGE);

        return 2;
    }
}
