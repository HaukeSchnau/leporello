<?php

declare(strict_types=1);

namespace Leporello;

/**
 * Every write goes to a temp file first and is fsynced before it takes its final name. The temp
 * folder holds nothing else that matters: a crash can leave files there, and they are never Content.
 */
final readonly class AtomicFiles
{
    private const int TEMP_LIFETIME = 86400;

    public function __construct(private string $tmp) {}

    /** Replaces $path with $bytes by `rename`. */
    public function replace(string $path, string $bytes): void
    {
        $temp = $this->temp($bytes);
        TestHooks::crashPoint('temp-written');
        if (!rename($temp, $path)) {
            throw new \RuntimeException("Could not rename a temp file to $path.");
        }
    }

    /**
     * Creates $path with $bytes unless it exists. By `link` where the host allows it; where it is
     * disabled, by `fopen` with mode `x`, which can leave a partial file if the process dies.
     */
    public function create(string $path, string $bytes): bool
    {
        if (!function_exists('link')) {
            $handle = @fopen($path, 'x');
            if ($handle === false) {
                return false;
            }
            TestHooks::crashPoint('created');
            self::write($handle, $bytes, $path);

            return true;
        }
        $temp = $this->temp($bytes);
        TestHooks::crashPoint('temp-written');
        $created = @link($temp, $path);
        TestHooks::crashPoint('linked');
        unlink($temp);

        return $created;
    }

    /** Deletes what dead writers left in the temp folder more than a day ago. */
    public function deleteOldTemps(): void
    {
        foreach (scandir($this->tmp) ?: [] as $entry) {
            $path = "$this->tmp/$entry";
            $mtime = @filemtime($path);
            if ($entry !== '.' && $entry !== '..' && $mtime !== false && time() - $mtime > self::TEMP_LIFETIME) {
                self::delete($path);
            }
        }
    }

    private function temp(string $bytes): string
    {
        $path = $this->tmp . '/' . bin2hex(random_bytes(8)) . '.tmp';
        $handle = fopen($path, 'x');
        if ($handle === false) {
            throw new \RuntimeException("Could not create the temp file $path.");
        }
        self::write($handle, $bytes, $path);

        return $path;
    }

    /** @param resource $handle */
    private static function write($handle, string $bytes, string $path): void
    {
        if (fwrite($handle, $bytes) !== strlen($bytes) || !fflush($handle) || !fsync($handle)) {
            throw new \RuntimeException("Could not write $path.");
        }
        fclose($handle);
    }

    private static function delete(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                self::delete("$path/$entry");
            }
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
}
