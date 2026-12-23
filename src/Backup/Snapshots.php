<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\ContentError;

/**
 * The whole copies of the Content in `storage/snapshots/`, and how long each is kept:
 *
 * - `<release>.zip`, which a Deploy takes before a content format step, for a rollback past a step
 *   that cannot be reversed. That rollback restores the newest one its target can read, so a new
 *   snapshot ends every older one at its own format or a newer. The others go with their releases,
 *   of which a Deploy keeps 3.
 * - `<name>.replaced.zip`, the Content a restore replaced, for a person who wants an edit back from
 *   it. No command reads it, and it goes after 30 days.
 *
 * A redaction deletes them all.
 */
final readonly class Snapshots
{
    private const int REPLACED_DAYS = 30;

    private string $folder;

    /** @param string $content the Site's `content/` folder */
    public function __construct(string $content)
    {
        $this->folder = dirname($content) . '/storage/snapshots';
    }

    /**
     * The newest snapshot a Deploy up to $release took that a release of $format reads. An older one
     * may be left from a Deploy that was rolled back, and edits were published since.
     */
    public function newest(string $release, int $format): ?string
    {
        foreach (array_reverse($this->ofReleases()) as $name => $file) {
            if (strcmp((string) $name, $release) <= 0 && Snapshot::format($file) <= $format) {
                return $file;
            }
        }

        return null;
    }

    /** Deletes the snapshots that no rollback restores now that $release has one at $format. */
    public function supersede(string $release, int $format): void
    {
        foreach ($this->ofReleases() as $name => $file) {
            if (strcmp((string) $name, $release) >= 0) {
                continue;
            }
            try {
                $isSuperseded = Snapshot::format($file) >= $format;
            } catch (ContentError) {
                // Nothing can be restored from it, and newest() would stop at it.
                $isSuperseded = true;
            }
            if ($isSuperseded) {
                self::delete($file);
            }
        }
    }

    /** Deletes the Content that restores replaced more than 30 days ago. */
    public function deleteOldReplaced(): void
    {
        foreach (glob("$this->folder/*.replaced.zip") ?: [] as $file) {
            if (time() - (int) @filemtime($file) > self::REPLACED_DAYS * 86400) {
                self::delete($file);
            }
        }
    }

    /** @return list<string> the names of every copy, sorted */
    public function names(): array
    {
        return array_map('basename', glob("$this->folder/*.zip") ?: []);
    }

    public function deleteAll(): void
    {
        foreach ($this->names() as $name) {
            self::delete("$this->folder/$name");
        }
    }

    /** @return array<array-key, string> the file of each snapshot a Deploy took, by release, the oldest first */
    private function ofReleases(): array
    {
        $files = [];
        foreach ($this->names() as $name) {
            if (preg_match('/\A([0-9A-Za-z][0-9A-Za-z-]*)\.zip\z/', $name, $match) === 1) {
                $files[$match[1]] = "$this->folder/$name";
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    private static function delete(string $file): void
    {
        if (!@unlink($file) && is_file($file)) {
            throw new \RuntimeException('Could not delete storage/snapshots/' . basename($file) . '.');
        }
    }
}
