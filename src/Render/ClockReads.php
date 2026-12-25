<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * Finds Site code that reads the clock without the date helpers. A template that does would
 * depend on a time boundary Leporello cannot see, so its Page would not re-render when it passes.
 */
final class ClockReads
{
    private const array FUNCTIONS = [
        'time', 'microtime', 'hrtime', 'gettimeofday',
        'date', 'gmdate', 'idate', 'getdate', 'localtime', 'strftime', 'gmstrftime',
        'mktime', 'gmmktime', 'strtotime', 'date_create', 'date_create_immutable',
    ];

    private const array CLASSES = ['datetime', 'datetimeimmutable'];

    private const array NOT_A_CALL = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST];

    /**
     * @param string $site the folder that holds `site/`
     * @return list<array{path: string, line: int, message: string}> paths relative to $site
     */
    public static function in(string $site): array
    {
        $problems = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$site/site", \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = substr($file->getPathname(), strlen($site) + 1);
            foreach (self::reads((string) file_get_contents($file->getPathname())) as [$line, $read]) {
                $problems[] = ['path' => $path, 'line' => $line, 'message' => "$read reads the clock. Use the date helpers, such as \$dates->hasPassed() and \$dates->year()."];
            }
        }
        usort($problems, static fn (array $a, array $b): int => [$a['path'], $a['line']] <=> [$b['path'], $b['line']]);

        return $problems;
    }

    /** @return list<array{int, string}> the line and a name for each clock read */
    private static function reads(string $code): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($code), static fn (\PhpToken $token): bool => !$token->isIgnorable()));
        $reads = [];
        foreach ($tokens as $i => $token) {
            $previous = $tokens[$i - 1] ?? null;
            $next = $tokens[$i + 1] ?? null;
            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && in_array(trim($token->text, '\'"'), ['REQUEST_TIME', 'REQUEST_TIME_FLOAT'], true)) {
                $reads[] = [$token->line, 'REQUEST_TIME'];
                continue;
            }
            if (!$token->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
                continue;
            }
            $name = strtolower(ltrim($token->text, '\\'));
            if (in_array($name, self::FUNCTIONS, true) && $next?->text === '(' && !$previous?->is(self::NOT_A_CALL)) {
                $reads[] = [$token->line, "$name()"];
            } elseif (in_array($name, self::CLASSES, true) && $previous?->is(T_NEW) && !self::namesItsMoment(array_slice($tokens, $i + 1))) {
                $reads[] = [$token->line, 'new ' . ltrim($token->text, '\\')];
            } elseif (in_array($name, self::CLASSES, true) && $next?->is(T_DOUBLE_COLON) && ($tokens[$i + 3] ?? null)?->text === '(') {
                $reads[] = [$token->line, ltrim($token->text, '\\') . '::'];
            }
        }

        return $reads;
    }

    /**
     * Whether `new DateTimeImmutable(…)` is given its moment: by a variable, such as a stored date, or by a
     * literal that begins with a day. Anything else, such as `'tomorrow'` or `'10:00'`, counts from now.
     *
     * @param list<\PhpToken> $after the tokens after the class name
     */
    private static function namesItsMoment(array $after): bool
    {
        if (($after[0] ?? null)?->text !== '(') {
            return false;
        }
        $depth = 0;
        foreach ($after as $token) {
            $depth += match ($token->text) {
                '(', '[' => 1,
                ')', ']' => -1,
                default => 0,
            };
            if ($depth === 0 || ($depth === 1 && $token->text === ',')) {
                return false;
            }
            if ($token->is(T_VARIABLE) || ($token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('/\A.(?:@|\d{4}-\d\d-\d\d)/', $token->text) === 1)) {
                return true;
            }
        }

        return false;
    }
}
