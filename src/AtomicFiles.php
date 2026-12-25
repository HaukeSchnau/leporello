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
        $temp = $this->tempName();
        $this->write($temp, $bytes);
        TestHooks::crashPoint('temp-written');
        if (!rename($temp, $path)) {
            @unlink($temp);
            throw new \RuntimeException("Could not rename a temp file to $path.");
        }
    }

    /** Replaces $path with a copy of the file $source, which is never in memory whole. */
    public function replaceWithCopy(string $path, string $source): void
    {
        $from = fopen($source, 'r');
        if ($from === false) {
            throw new \RuntimeException("Could not open $source.");
        }
        $this->move((string) $this->receive($from), $path);
        fclose($from);
    }

    /**
     * Copies a stream to a temp file, never in memory whole, for move() to give its name. Whoever
     * doesn't move it deletes it.
     *
     * @param resource $from
     * @param ?int $maxBytes null for no limit
     * @return ?string the temp file, or null when the stream holds more than $maxBytes
     */
    public function receive($from, ?int $maxBytes = null): ?string
    {
        if (!is_dir($this->tmp)) {
            @mkdir($this->tmp, 0777, true);
        }
        $temp = $this->tempName();
        $to = fopen($temp, 'x');
        $bytes = $to === false ? false : stream_copy_to_stream($from, $to, $maxBytes === null ? null : $maxBytes + 1);
        if ($to === false || $bytes === false || !fclose($to)) {
            @unlink($temp);
            throw new \RuntimeException("Could not write the temp file $temp.");
        }
        if ($maxBytes !== null && $bytes > $maxBytes) {
            unlink($temp);

            return null;
        }

        return $temp;
    }

    /** Replaces $path with the finished temp file $temp. */
    public function move(string $temp, string $path): void
    {
        $file = fopen($temp, 'r+');
        if ($file === false || !fsync($file) || !fclose($file) || !rename($temp, $path)) {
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
            self::finishWrite($handle, $bytes, $path);

            return true;
        }
        $temp = $this->tempName();
        $this->write($temp, $bytes);
        TestHooks::crashPoint('temp-written');
        $created = @link($temp, $path);
        TestHooks::crashPoint('linked');
        unlink($temp);

        return $created;
    }

    /**
     * The Site's own random key in the file $path, made on first use, for sealing what a browser
     * carries. It is written under a lock, so two first requests agree on one key, and a file that a
     * dead request left half-written is written again.
     */
    public static function key(string $path): string
    {
        $key = @file_get_contents($path);
        if (is_string($key) && strlen($key) === 64) {
            return $key;
        }
        $handle = @fopen($path, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new \RuntimeException("Could not open the key $path.");
        }
        $key = (string) stream_get_contents($handle);
        if (strlen($key) !== 64) {
            $key = bin2hex(random_bytes(32));
            ftruncate($handle, 0);
            rewind($handle);
            self::finishWrite($handle, $key, $path);
        }

        return $key;
    }

    /**
     * Deletes what dead writers left in the temp folder more than $lifetime seconds ago, a day by
     * default. A claim to the Site lock holds no Content, and its writer may wait long, so it always
     * gets the day.
     *
     * @return list<string> the names of what is left and may hold Content
     */
    public function deleteOldTemps(int $lifetime = self::TEMP_LIFETIME): array
    {
        $left = [];
        foreach (array_diff(@scandir($this->tmp) ?: [], ['.', '..']) as $entry) {
            $isClaim = str_starts_with($entry, 'lock-');
            $mtime = @filemtime("$this->tmp/$entry");
            if ($mtime !== false && time() - $mtime > ($isClaim ? self::TEMP_LIFETIME : $lifetime)) {
                self::removeTree("$this->tmp/$entry");
            } elseif ($mtime !== false && !$isClaim) {
                $left[] = $entry;
            }
        }

        return $left;
    }

    /** Creates the folder $path holding one file, by one `rename` of a finished temp folder. */
    public function createFolder(string $path, string $file, string $bytes): void
    {
        $temp = $this->tempName();
        if (!mkdir($temp)) {
            throw new \RuntimeException("Could not create the temp folder $temp.");
        }
        $this->write("$temp/$file", $bytes);
        if (!rename($temp, $path)) {
            throw new \RuntimeException("Could not rename a temp folder to $path.");
        }
    }

    /** Takes the folder $path away by one `rename` into the temp folder, then deletes what it held. */
    public function removeFolder(string $path): void
    {
        $temp = $this->tempName();
        if (!rename($path, $temp)) {
            throw new \RuntimeException("Could not move $path to the temp folder.");
        }
        self::removeTree($temp);
    }

    private function tempName(): string
    {
        return $this->tmp . '/' . bin2hex(random_bytes(8)) . '.tmp';
    }

    private function write(string $path, string $bytes): void
    {
        $handle = fopen($path, 'x');
        if ($handle === false) {
            throw new \RuntimeException("Could not create the temp file $path.");
        }
        self::finishWrite($handle, $bytes, $path);
    }

    /**
     * A write that fails, as on a full disk, takes the half file away.
     *
     * @param resource $handle
     */
    private static function finishWrite($handle, string $bytes, string $path): void
    {
        error_clear_last();
        if (@fwrite($handle, $bytes) !== strlen($bytes) || !fflush($handle) || !fsync($handle)) {
            $why = error_get_last()['message'] ?? 'The host gives no reason.';
            @unlink($path);
            throw new \RuntimeException("Could not write $path. $why");
        }
        fclose($handle);
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            unlink($path);

            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            self::removeTree("$path/$entry");
        }
        rmdir($path);
    }
}
