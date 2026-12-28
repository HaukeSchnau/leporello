<?php

declare(strict_types=1);

namespace Leporello\Http;

/**
 * Runs $work once the answer is out where PHP-FPM allows it, and at the end of the process elsewhere, so nobody waits
 * for it. A failure reaches the error log, never the answer.
 */
final class AfterTheAnswer
{
    /** The search index after a Publish: it takes most of one, and whoever published waits for the answer. */
    public static function index(\Closure $build): void
    {
        self::run($build, 'the search index did not follow a Publish');
    }

    /** @param string $failed what the error log says before the reason */
    public static function run(\Closure $work, string $failed): void
    {
        register_shutdown_function(static function () use ($work, $failed): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            try {
                $work();
            } catch (\Throwable $e) {
                error_log("Leporello: $failed: {$e->getMessage()}");
            }
        });
    }
}
