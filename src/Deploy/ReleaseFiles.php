<?php

declare(strict_types=1);

namespace Leporello\Deploy;

/** What a release holds of the Site's repository. */
final class ReleaseFiles
{
    /** @return list<string> the folders of the repository at $code that a release takes */
    public static function parts(string $code): array
    {
        return array_values(array_filter(['site', 'build', 'assets', 'vendor'], static fn (string $part): bool => is_dir("$code/$part")));
    }

    /** The bytes of a release's `.files`, the list of what it holds, which prune deletes it by. */
    public static function list(string $code): string
    {
        return implode("\n", [...self::below($code, self::parts($code)), 'bootstrap.php']) . "\n";
    }

    /**
     * Every folder (with a trailing slash) and regular file below $parts of $root, relative to it.
     * sftp skips symbolic links on upload, so they are left out here too.
     *
     * @param list<string> $parts
     * @return list<string>
     */
    public static function below(string $root, array $parts): array
    {
        $paths = [];
        foreach ($parts as $part) {
            $paths[] = "$part/";
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$part", \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($iterator as $entry) {
                if (!$entry instanceof \SplFileInfo || $entry->isLink() || str_contains($entry->getFilename(), "\n")) {
                    continue;
                }
                $relative = substr($entry->getPathname(), strlen($root) + 1);
                if ($entry->isDir()) {
                    $paths[] = "$relative/";
                } elseif ($entry->isFile()) {
                    $paths[] = $relative;
                }
            }
        }

        return $paths;
    }
}
