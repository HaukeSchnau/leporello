<?php

declare(strict_types=1);

namespace Leporello\Design;

use Leporello\Http\SiteAssets;

/**
 * The files a template asks for by name: each picture and font in `assets/`, and each script
 * `site/scripts/<name>.js`. The build copies them under hashed names and writes two functions that know
 * those names, `Site\asset()` and `Site\script()`. Their parameters list every name there is, so PHPStan
 * finds a wrong one, also where no Page renders it.
 *
 * @phpstan-import-type DesignProblem from Design
 */
final readonly class Assets
{
    /** What would end the string or the comment that a name stands in in the generated code. */
    private const string UNSAFE = '~[\'"\\\\*\x00-\x1f]~';

    /**
     * @param list<DesignProblem> $problems
     * @param array<string, string> $files the path of each file to copy, by its hashed name
     * @param string $php the code of the two functions
     */
    private function __construct(
        public array $problems,
        public array $files,
        public string $php,
    ) {}

    /** @param string $code the folder that holds `site/` and `assets/` */
    public static function of(string $code): self
    {
        [$problems, $files, $assets, $scripts] = [[], [], [], []];
        foreach (self::in("$code/assets") as $name => $path) {
            if (in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::endings(), true)) {
                $assets[$name] = self::name($path);
                $files[$assets[$name]] = $path;
            }
        }
        foreach (glob("$code/site/scripts/*.js") ?: [] as $path) {
            $name = basename($path, '.js');
            if (preg_match(self::UNSAFE, $name) === 1) {
                continue;
            }
            $scripts[$name] = self::name($path);
            $files[$scripts[$name]] = $path;
            foreach (self::imports((string) file_get_contents($path)) as [$line, $import]) {
                $problems[] = [
                    'file' => "site/scripts/$name.js",
                    'line' => $line,
                    'message' => "imports $import, but a script is built alone and under a hashed name, so it can load no other file",
                    'fix' => 'put the code it needs from there into this file',
                ];
            }
        }

        return new self($problems, $files, self::php($assets, $scripts));
    }

    /**
     * The endings a file of the design may have: the pictures and fonts a browser shows. An SVG may hold a
     * script, since it is the Site's own code and no upload. Styles and scripts have places of their own.
     *
     * @return list<string>
     */
    public static function endings(): array
    {
        return array_values(array_diff(array_keys(SiteAssets::TYPES), ['css', 'js']));
    }

    /** The name $path gets in `build/assets/`: its own, and the hash of its bytes, which may be too many for the memory. */
    public static function name(string $path): string
    {
        return preg_replace('~[^A-Za-z0-9_-]+~', '-', pathinfo($path, PATHINFO_FILENAME)) . '.' . substr((string) hash_file('sha256', $path), 0, 16) . '.' . strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    /** @return array<string, string> the path of each file in $folder, by its path below it, sorted */
    private static function in(string $folder): array
    {
        $paths = [];
        if (is_dir($folder)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $name = $file instanceof \SplFileInfo ? substr($file->getPathname(), strlen($folder) + 1) : '';
                if (preg_match(self::UNSAFE, $name) === 0) {
                    $paths[$name] = "$folder/$name";
                }
            }
        }
        ksort($paths, SORT_STRING);

        return $paths;
    }

    /**
     * The line and the target of each static `import` and `export … from`. Only these fail the build, and
     * only where a statement starts: what this takes for an import by mistake, a developer can't build. So
     * every `import(…)` passes, though one that names another script finds nothing in the browser.
     *
     * @return list<array{int, string}>
     */
    private static function imports(string $script): array
    {
        // Comments and what strings say go, their length and newlines kept, since no import starts in them.
        $code = (string) preg_replace_callback(
            '~"(?:[^"\\\\\n]++|\\\\.)*+"|\'(?:[^\'\\\\\n]++|\\\\.)*+\'|`(?:[^`\\\\]++|\\\\.)*+`|//[^\n]*+|/\*.*?\*/~s',
            static function (array $match): string {
                $blank = (string) preg_replace('~[^\n]~', ' ', $match[0]);

                return in_array($match[0][0], ['"', "'"], true) ? '"' . substr($blank, 1, -1) . '"' : $blank;
            },
            $script,
        );
        preg_match_all('~(?:^|[;}])\s*(?:import|export)\b\s*(?:[\w$*{][^;"\'()=]*?\bfrom\s*)?"( *)"~m', $code, $found, PREG_OFFSET_CAPTURE);

        return array_map(static fn (array $target): array => [substr_count($code, "\n", 0, $target[1]) + 1, substr($script, $target[1], strlen($target[0]))], $found[1]);
    }

    /**
     * @param array<string, string> $assets hashed name by path below `assets/`
     * @param array<string, string> $scripts hashed name by script name
     */
    private static function php(array $assets, array $scripts): string
    {
        [$assetNames, $assetArms] = self::arms($assets);
        [$scriptNames, $scriptArms] = self::arms($scripts);
        $endings = implode(', ', self::endings());

        return <<<PHP
            <?php

            // Generated by `leporello build` from assets/ and site/scripts/. Do not edit.

            declare(strict_types=1);

            namespace Site;

            /**
             * The URL of a file in assets/, by its path there.
             *
             * @param $assetNames \$file
             */
            function asset(string \$file): string
            {
                return '/assets/' . match (\$file) {
            $assetArms        default => throw new \\Leporello\\ContentError("There is no picture or font assets/\$file. Its name ends in one of $endings."),
                };
            }

            /**
             * The tag that loads site/scripts/<name>.js. As a module it runs once on a page, however often its
             * tag is there, and only after the HTML is read.
             *
             * With \$blocking, a browser shows nothing of the page until the script ran, so what it hides or moves
             * at the start never flashes. It works only in the layout's <head>, and an older browser ignores it.
             *
             * @param $scriptNames \$name
             */
            function script(string \$name, bool \$blocking = false): string
            {
                return '<script type="module"' . (\$blocking ? ' blocking="render"' : '') . ' src="/assets/' . match (\$name) {
            $scriptArms        default => throw new \\Leporello\\ContentError("There is no site/scripts/\$name.js."),
                } . '"></script>';
            }

            PHP;
    }

    /**
     * @param array<string, string> $names hashed name by name
     * @return array{string, string} the PHPDoc type that lists the names, and an arm of a `match` for each
     */
    private static function arms(array $names): array
    {
        $arms = '';
        foreach ($names as $name => $hashed) {
            $arms .= "        '$name' => '$hashed',\n";
        }

        return [$names === [] ? 'never' : "'" . implode("'|'", array_keys($names)) . "'", $arms];
    }
}
