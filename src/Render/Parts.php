<?php

declare(strict_types=1);

namespace Leporello\Render;

use Composer\Autoload\ClassLoader;

/**
 * The Site's parts: the functions in the namespace `Site\Parts` that its templates share, from
 * `site/parts/<name>.php`. A part sees only what its caller passes.
 */
final class Parts
{
    /** Declares every part of the Site whose code is in $code, before any of its templates runs. */
    public static function load(string $code): void
    {
        foreach (glob("$code/site/parts/*.php") ?: [] as $file) {
            require_once $file;
        }
    }

    /**
     * What keeps the parts from loading, or null. PHP ends the process when two files declare one
     * function, so another process loads them first.
     *
     * @return array{file: string, message: string}|null
     */
    public static function problem(string $code): ?array
    {
        if (!is_dir("$code/site/parts")) {
            return null;
        }
        $process = proc_open(
            [
                PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0', '-d', 'html_errors=0',
                '-r', 'require $argv[1]; ' . TemplateClasses::class . '::load($argv[2]);', '--',
                dirname((string) (new \ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php', $code,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if ($process === false) {
            throw new \RuntimeException('Could not start PHP to load site/parts/.');
        }
        $output = trim(str_replace("$code/", '', stream_get_contents($pipes[1]) . stream_get_contents($pipes[2])));
        if (proc_close($process) === 0 && $output === '') {
            return null;
        }
        if (preg_match('~\A(?:PHP )?[\w ]+: +(.+) in (site/parts/\S+)(?: on line |:)(\d+)~', $output, $error) === 1) {
            return ['file' => $error[2], 'message' => "$error[2]:$error[3]: $error[1]"];
        }

        return ['file' => 'site/parts', 'message' => "prints while it loads, outside its functions: $output"];
    }
}
