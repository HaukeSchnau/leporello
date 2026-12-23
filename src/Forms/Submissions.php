<?php

declare(strict_types=1);

namespace Leporello\Forms;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Json;
use Leporello\SiteFiles;

/**
 * The submissions a Site keeps, in `storage/forms/<form>/` (see Inbox for one's format), and how
 * long it keeps them. The Schema gives each form's period; a client's own choice sits beside the
 * submissions in `.retention.json`, `{days}`, and wins over it.
 *
 * A submission is never deleted before its period ends, counted in whole days of 24 hours from
 * `receivedAt`. Its end is one of the Site's wake-ups (see HtmlCache), so the first visit after it
 * deletes the submission, as does a cron tick.
 *
 * A form the Schema dropped or renamed keeps its folder. Its submissions are still listed and still
 * expire, so no personal data stays behind. Their period stays what the Schema last gave the form,
 * which `.schema-retention.json`, `{days}`, holds from the first submission on.
 *
 * @phpstan-type Submission array{id: string, path: string, receivedAt: int, fields: array<string, mixed>, notified: bool}
 */
final readonly class Submissions
{
    public const int MAX_DAYS = 3650;
    private const int DAY = 86400;

    /** The period a client chose. */
    private const string CHOSEN = '.retention.json';

    /** The period the Schema last gave the form. */
    private const string FROM_SCHEMA = '.schema-retention.json';

    /** When to try again to delete a submission the host would not let go of. */
    private const int RETRY = 3600;

    private function __construct(private SiteFiles $site) {}

    public static function of(SiteFiles $site): self
    {
        return new self($site);
    }

    /** @return list<string> the Schema's forms in its order, then the forms it dropped that still have a folder */
    public function forms(): array
    {
        $declared = $this->site->schema()->formNames();
        $folders = array_filter(
            @scandir($this->site->storagePath('forms')) ?: [],
            fn (string $name): bool => $name[0] !== '.' && is_dir($this->site->storagePath("forms/$name")),
        );

        return [...$declared, ...array_values(array_diff($folders, $declared))];
    }

    /** @return list<Submission> newest first */
    public function list(string $form): array
    {
        return array_reverse(array_values(array_filter(array_map(self::read(...), $this->files($form)))));
    }

    /** How many days the Site keeps a submission of $form. */
    public function retentionDays(string $form): int
    {
        // With no record, a dropped form's period is unknown, and a deletion may come late but never early.
        return $this->storedDays($form, self::CHOSEN) ?? $this->schemaDays($form) ?? $this->storedDays($form, self::FROM_SCHEMA) ?? self::MAX_DAYS;
    }

    /** The period the Schema gives $form, or null for a form it does not declare. */
    private function schemaDays(string $form): ?int
    {
        $schema = $this->site->schema();

        return $schema->hasForm($form) ? $schema->form($form)->toDump()['retentionDays'] : null;
    }

    /** The period in $file beside the submissions of $form, or null when there is no such file. */
    private function storedDays(string $form, string $file): ?int
    {
        $json = @file_get_contents($this->site->storagePath("forms/$form/$file"));
        if ($json === false) {
            return null;
        }
        $stored = json_decode($json);
        $days = $stored instanceof \stdClass ? $stored->days ?? null : null;
        if (!is_int($days) || $days < 1) {
            // Falling back to another period could delete what this one keeps.
            throw new \RuntimeException("storage/forms/$form/$file holds no number of days.");
        }

        return $days;
    }

    /** Remembers the period the Schema gives $form, for when a later release drops or renames it. */
    private function rememberSchemaDays(string $form): void
    {
        $days = $this->schemaDays($form);
        $file = $this->site->storagePath("forms/$form/" . self::FROM_SCHEMA);
        if ($days !== null && @file_get_contents($file) !== Json::encode(['days' => $days])) {
            $this->store($file, $days);
        }
    }

    private function store(string $file, int $days): void
    {
        (new AtomicFiles($this->site->storage('tmp')))->replace($file, Json::encode(['days' => $days]));
    }

    /** Keeps the submissions of $form for $days days from now on. The caller then refreshes the HTML cache, which deletes what is older. */
    public function keepFor(string $form, int $days): void
    {
        $this->store($this->site->storage("forms/$form") . '/' . self::CHOSEN, $days);
    }

    /** Deletes one submission for good, unless it is already gone. */
    public function delete(string $form, string $id): void
    {
        $file = $this->site->storagePath("forms/$form") . "/$id.json";
        if (!@unlink($file) && is_file($file)) {
            throw new \RuntimeException("Could not delete the submission $id.");
        }
    }

    /**
     * Deletes every submission whose period has ended.
     *
     * @return int|null when the next one ends, as a Unix time, or null with none left
     */
    public function deleteExpired(int $now): ?int
    {
        $next = null;
        foreach ($this->forms() as $form) {
            try {
                $end = $this->deleteExpiredOf($form, $now);
            } catch (\RuntimeException $e) {
                // The cache refresh runs this, and a form nobody can clean up must not take the Site down.
                error_log("Leporello: the submissions of $form were not cleaned up: {$e->getMessage()}");
                continue;
            }
            $next = $end === null ? $next : min($next ?? $end, $end);
        }

        return $next;
    }

    private function deleteExpiredOf(string $form, int $now): ?int
    {
        $files = $this->files($form);
        if ($files === []) {
            return null;
        }
        $this->rememberSchemaDays($form);
        $keep = $this->retentionDays($form) * self::DAY;
        foreach ($files as $file) {
            $submission = self::read($file);
            if ($submission === null) {
                continue;
            }
            $end = $submission['receivedAt'] + $keep;
            if ($end > $now) {
                // The files are in the order they arrived, so every later one ends later.
                return $end;
            }
            if (!@unlink($file) && is_file($file)) {
                error_log("Leporello: could not delete the submission {$submission['id']}, whose period has ended.");

                return $now + self::RETRY;
            }
        }

        return null;
    }

    /** @return list<string> the submission files of $form, oldest first, since a ULID starts with its time */
    private function files(string $form): array
    {
        $folder = $this->site->storagePath("forms/$form");
        $names = array_filter(@scandir($folder) ?: [], static fn (string $name): bool => str_ends_with($name, '.json') && Ids::is('fs', substr($name, 0, -5)));

        return array_map(static fn (string $name): string => "$folder/$name", array_values($names));
    }

    /** @return ?Submission null for a file that is gone since it was listed, or that is no submission */
    private static function read(string $file): ?array
    {
        $stored = json_decode((string) @file_get_contents($file));
        if (!$stored instanceof \stdClass || !is_string($stored->receivedAt ?? null) || !($stored->fields ?? null) instanceof \stdClass) {
            return null;
        }
        $receivedAt = strtotime($stored->receivedAt);
        $fields = [];
        foreach (get_object_vars($stored->fields) as $name => $value) {
            $fields[(string) $name] = $value;
        }

        return $receivedAt === false ? null : [
            'id' => basename($file, '.json'),
            'path' => is_string($stored->path ?? null) ? $stored->path : '',
            'receivedAt' => $receivedAt,
            'fields' => $fields,
            'notified' => ($stored->notified ?? null) === true,
        ];
    }
}
