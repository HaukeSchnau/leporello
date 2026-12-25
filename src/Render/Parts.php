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
     * What keeps the parts from loading, or null.
     *
     * @return array{file: string, message: string}|null
     */
    public static function problem(string $code): ?array
    {
        if (!is_dir("$code/site/parts")) {
            return null;
        }
        $output = trim(str_replace("$code/", '', self::loadAlone($code) ?? self::loadHere($code)));
        if ($output === '') {
            return null;
        }
        if (preg_match('~\A(?:PHP )?[\w ]+: +(.+) in (site/parts/\S+)(?: on line |:)(\d+)~', $output, $error) === 1) {
            return ['file' => $error[2], 'message' => "$error[2]:$error[3]: $error[1]"];
        }

        return ['file' => 'site/parts', 'message' => "prints while it loads, outside its functions: $output"];
    }

    /**
     * What PHP says when a process of its own loads the parts, since PHP ends the process when two files
     * declare one function. Null where a host lets PHP start none.
     */
    private static function loadAlone(string $code): ?string
    {
        if (!function_exists('proc_open')) {
            return null;
        }
        $process = @proc_open(
            [
                PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0', '-d', 'html_errors=0',
                '-r', 'require $argv[1]; ' . TemplateClasses::class . '::load($argv[2]);', '--',
                dirname((string) (new \ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php', $code,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if ($process === false) {
            return null;
        }
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $exitCode = proc_close($process);

        return $output === '' && $exitCode !== 0 ? "PHP ended with exit code $exitCode" : $output;
    }

    /** The same in this process, which a function declared twice ends as it would end a visitor's request. */
    private static function loadHere(string $code): string
    {
        ob_start();
        try {
            TemplateClasses::load($code);
        } catch (\Throwable $e) {
            return 'Error: ' . ($e instanceof \ParseError ? '' : 'Uncaught ' . $e::class . ': ') . "{$e->getMessage()} in {$e->getFile()} on line {$e->getLine()}";
        } finally {
            $printed = (string) ob_get_clean();
        }

        return $printed;
    }
}
