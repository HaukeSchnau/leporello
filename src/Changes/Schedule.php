<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\ContentError;

/**
 * The approved pending Change sets with a `publishAt`, which `due` publishes when their time comes
 * and the wake-up waits for. A file that does not read as a Change set, or whose `publishAt` is
 * not a time, is left out, so it cannot hold back the others; `check` reports it.
 */
final readonly class Schedule
{
    /** An instant as RFC 3339 with seconds, such as `2027-12-20T00:00:00Z`. */
    private const string INSTANT = '/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)\z/';

    /** @param string $pending the Site's `content/.changes/pending/` folder */
    public function __construct(private string $pending, private string $sourceLanguage) {}

    /** @return list<array{int, string}> each set's `publishAt` as a Unix time and its ID, earliest first */
    public function sets(): array
    {
        return $this->read()[0];
    }

    /**
     * The earliest `publishAt`, as a Unix time, even when it has passed: a set still pending after
     * its time is due until `due` applies it.
     */
    public function next(): ?int
    {
        return $this->sets()[0][0] ?? null;
    }

    /** @return list<array{file: string, message: string}> the pending files sets() leaves out, by file name */
    public function problems(): array
    {
        return $this->read()[1];
    }

    /** @return array{list<array{int, string}>, list<array{file: string, message: string}>} */
    private function read(): array
    {
        $sets = [];
        $problems = [];
        foreach (glob("$this->pending/*.json") ?: [] as $file) {
            $name = basename($file);
            try {
                $set = ChangeSet::fromJson((string) file_get_contents($file), "pending/$name", $this->sourceLanguage);
            } catch (ContentError $e) {
                $problems[] = ['file' => $name, 'message' => $e->getMessage()];
                continue;
            }
            $at = $set->publishAt();
            if ($at === null) {
                continue;
            }
            $time = self::instant($at);
            if ($time === null) {
                $problems[] = ['file' => $name, 'message' => "publishAt $at is not a time such as 2027-12-20T00:00:00Z"];
            } elseif ($set->status === 'approved') {
                $sets[] = [$time, $set->id];
            }
        }
        sort($sets);

        return [$sets, $problems];
    }

    /** The Unix time $time names, or null when it is not written as an instant. */
    public static function instant(string $time): ?int
    {
        if (preg_match(self::INSTANT, $time) !== 1) {
            return null;
        }
        try {
            $instant = new \DateTimeImmutable($time);
        } catch (\Exception) {
            return null;
        }

        // DateTime rolls 2027-02-30 over to March; a real date reads back as it was written.
        return $instant->format('Y-m-d') === substr($time, 0, 10) ? $instant->getTimestamp() : null;
    }
}
