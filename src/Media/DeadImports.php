<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\AtomicFiles;
use Leporello\Changes\Migration;
use Leporello\Changes\Publish;
use Leporello\Schema\Site;
use Leporello\SiteFiles;

/**
 * What an import that was killed left: the bytes it stored before its Change set went live, and that set
 * if it was written already. The next import takes it away once it is a day old.
 *
 * Every import shares the lock on `storage/state/import.lock` while it runs, which ends with its process,
 * so nothing goes while another import may still publish it. Where `flock` does not exclude, the day has to do.
 */
final readonly class DeadImports
{
    private const int DAY = 86400;

    private Library $library;
    private string $changes;

    public function __construct(private SiteFiles $site, private Site $schema)
    {
        $this->library = Library::of($site);
        $this->changes = "$site->content/.changes";
    }

    /**
     * Runs $import once what dead ones left is gone.
     *
     * @template T
     * @param \Closure(): T $import
     * @return T
     */
    public function clearedFor(\Closure $import): mixed
    {
        $lock = fopen($this->site->storage('state') . '/import.lock', 'c') ?: throw new \RuntimeException('Could not open storage/state/import.lock.');
        if (flock($lock, LOCK_EX | LOCK_NB) && $this->left()[0] !== []) {
            // Asked again under the Site lock, where no Change set that names a file can go live.
            Publish::of($this->site, $this->schema)->hold(function (): void {
                [$ids, $sets] = $this->left();
                foreach ($sets as $set) {
                    unlink($set);
                }
                foreach ($ids as $id) {
                    $this->library->deleteBytes($id, $this->library->oldBytes($id));
                }
            });
        }
        flock($lock, LOCK_SH);
        try {
            return $import();
        } finally {
            fclose($lock);
        }
    }

    /**
     * The files without a record that nobody touched for a day and that no log entry, no Page and no other
     * Change set names, pending or set aside, and the sets that would have added them. A deleted file is named in the
     * log, which keeps its bytes for Rückgängig until its history is pruned. A set that adds a file someone names stays, and
     * with it all its files.
     *
     * @return array{list<string>, list<string>} the files' IDs, and the paths of the sets
     */
    private function left(): array
    {
        $ids = array_flip($this->library->withoutRecord(time() - self::DAY));
        if ($ids === []) {
            return [[], []];
        }
        $adding = [];
        foreach ([...glob("$this->changes/log/*/*.json") ?: [], ...glob("$this->changes/pending/*.json") ?: [], ...glob("$this->changes/" . Migration::SET_ASIDE . '/*.json') ?: []] as $file) {
            $json = (string) @file_get_contents($file);
            preg_match_all('/md_[0-9A-HJKMNP-TV-Z]{26}/', $json, $named);
            if (self::isImport($json)) {
                $adding[$file] = array_flip($named[0]);
            } else {
                $ids = array_diff_key($ids, array_flip($named[0]));
            }
        }
        foreach ($ids === [] ? [] : (new Uses($this->site->content, new AtomicFiles("$this->changes/tmp")))->now() as $uses) {
            $ids = array_diff_key($ids, $uses);
        }
        do {
            $before = $ids;
            $staying = array_filter($adding, static fn (array $named): bool => array_diff_key($named, $ids) !== []);
            $ids = array_diff_key($ids, ...array_values($staying));
        } while ($ids !== $before);

        return [array_keys($ids), array_keys(array_diff_key($adding, $staying))];
    }

    /** Whether a pending Change set only adds files and waits for nobody, as an import writes it just before it goes live. A person's waits for them: the panel puts it online when they open it again. */
    private static function isImport(string $json): bool
    {
        $set = json_decode($json);
        $changes = $set instanceof \stdClass && ($set->status ?? null) === 'editing' && is_string($set->author ?? null) && !str_starts_with($set->author, 'user:') && is_array($set->changes ?? null) ? $set->changes : [];

        return $changes !== [] && array_filter($changes, static fn (mixed $change): bool => !$change instanceof \stdClass || ($change->field ?? null) !== '$media' || ($change->before ?? null) !== null) === [];
    }
}
