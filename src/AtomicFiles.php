<?php

declare(strict_types=1);

namespace Leporello;

/** Every write goes to a temp file first and is fsynced before it takes its final name. */
final readonly class AtomicFiles
{
    public function __construct(private string $tmp) {}

    /** Replaces $path with $bytes by `rename`. */
    public function replace(string $path, string $bytes): void
    {
        $temp = $this->tempName();
        $this->write($temp, $bytes);
        if (!rename($temp, $path)) {
            throw new \RuntimeException("Could not rename a temp file to $path.");
        }
    }

    /** Creates $path with $bytes by `link`, which fails when $path exists. */
    public function create(string $path, string $bytes): bool
    {
        $temp = $this->tempName();
        $this->write($temp, $bytes);
        $created = @link($temp, $path);
        unlink($temp);

        return $created;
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
        if ($handle === false || fwrite($handle, $bytes) !== strlen($bytes) || !fflush($handle) || !fsync($handle)) {
            throw new \RuntimeException("Could not write the temp file $path.");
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
