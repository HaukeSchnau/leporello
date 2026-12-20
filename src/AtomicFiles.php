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
        $temp = $this->temp($bytes);
        if (!rename($temp, $path)) {
            throw new \RuntimeException("Could not rename a temp file to $path.");
        }
    }

    /** Creates $path with $bytes by `link`, which fails when $path exists. */
    public function create(string $path, string $bytes): bool
    {
        $temp = $this->temp($bytes);
        $created = @link($temp, $path);
        unlink($temp);

        return $created;
    }

    private function temp(string $bytes): string
    {
        $path = $this->tmp . '/' . bin2hex(random_bytes(8)) . '.tmp';
        $handle = fopen($path, 'x');
        if ($handle === false || fwrite($handle, $bytes) !== strlen($bytes) || !fflush($handle) || !fsync($handle)) {
            throw new \RuntimeException("Could not write the temp file $path.");
        }
        fclose($handle);

        return $path;
    }
}
