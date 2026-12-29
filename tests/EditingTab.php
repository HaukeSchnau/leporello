<?php

declare(strict_types=1);

namespace Leporello\Tests;

/**
 * A request to the panel's API says what a tab says: the editing Change set it builds on, by the ID the
 * API last answered this session with for that record, beside the `rev` the test gives, and for each
 * change the live value it replaces, as a tab that just read the record knows it. A test about another
 * tab names its `changeSet` itself, and one about a tab that read the record earlier each `before`.
 */
trait EditingTab
{
    /** @var array<string, string> the ID of the set last seen, by session and record */
    private array $seenSets = [];

    /** @var array<string, mixed> the `rev` of each further draft it was shown together with, by session and record */
    private array $seenWith = [];

    /** How many presses this test made. */
    private int $presses = 0;

    /** The ID that the panel gives the set a press makes at once: a ULID of this moment, so the server takes it for a press of now. */
    private function press(): string
    {
        $ulid = '';
        for ($ms = (int) (microtime(true) * 1000), $i = 0; $i < 10; $i++, $ms = intdiv($ms, 32)) {
            $ulid = '0123456789ABCDEFGHJKMNPQRSTVWXYZ'[$ms % 32] . $ulid;
        }

        return sprintf('cs_%s%016d', $ulid, ++$this->presses);
    }

    /** $body with the set this tab last saw and the drafts it was shown with, when it carries the `rev` of one and names none. */
    private function namingItsSet(string $session, string $route, mixed $body): mixed
    {
        $record = self::recordOf($route);
        foreach (['changes', 'inFlight'] as $key) {
            if ($record !== null && is_array($body) && is_array($body[$key] ?? null)) {
                $body[$key] = array_map(fn (mixed $change): mixed => is_array($change) && !array_key_exists('before', $change)
                    ? $change + ['before' => $this->readAt($this->reads($session, is_string($change['page'] ?? null) ? $change['page'] : $record), $change)]
                    : $change, $body[$key]);
            }
        }
        if ($record === null || !is_array($body) || ($body['rev'] ?? 0) === 0 || array_key_exists('changeSet', $body)) {
            return $body;
        }

        return ['changeSet' => $this->seenSets["$session $record"] ?? null, 'with' => (object) ($this->seenWith["$session $record"] ?? [])] + $body;
    }

    /** A Page or a media file as the API answers it to this session now, or null when it is not there. */
    private function reads(string $session, string $record): ?\stdClass
    {
        $answer = $this->request('GET', '/panel/api/' . (str_starts_with($record, 'md_') ? 'media' : 'pages') . "/$record", ['Cookie' => $session]);
        $read = $answer['status'] === 200 ? json_decode($answer['body']) : null;

        return $read instanceof \stdClass ? $read : null;
    }

    /**
     * The value a change addresses in what reads() gave, null when nothing is there.
     *
     * @param array<mixed> $change with its `field`, and its `lang` if any
     */
    private function readAt(?\stdClass $read, array $change): mixed
    {
        [$field, $lang] = [$change['field'] ?? null, $change['lang'] ?? null];
        $record = $read->page ?? $read->record ?? null;
        if (!is_string($field) || !$record instanceof \stdClass) {
            return null;
        }
        if (is_string($lang) && $lang !== 'de') {
            return $record->translations->{$lang}->{$field} ?? null;
        }
        [$name, $section, $part] = [...explode('/', $field), null, null];
        if ($section === null) {
            return match ($name) {
                '$page', '$media' => $record,
                '$path' => $read->path ?? null,
                '$file' => $record->file ?? null,
                '$status' => $record->status ?? null,
                default => $record->fields->{$name} ?? null,
            };
        }
        $sections = array_column((array) ($record->fields->{$name} ?? []), null, 'id');
        if ($section === '$order') {
            return array_keys($sections);
        }
        $whole = $sections[$section] ?? null;
        if ($part === null || !$whole instanceof \stdClass) {
            return $whole;
        }

        return str_starts_with($part, '$') ? $whole->{substr($part, 1)} ?? null : $whole->fields->{$part} ?? null;
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $answer
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function seeing(string $session, string $route, array $answer): array
    {
        $body = $answer['status'] < 300 ? json_decode($answer['body'], true) : null;
        $set = is_array($body) ? $body['changeSet'] ?? null : null;
        // A new Page's ID comes with the answer that creates it.
        $record = self::recordOf($route) ?? (is_array($body) ? $body['id'] ?? null : null);
        if (is_string($record) && is_array($set) && is_string($set['id'] ?? null)) {
            $this->seenSets["$session $record"] = $set['id'];
            $this->seenWith["$session $record"] = $set['with'] ?? [];
        }

        return $answer;
    }

    private static function recordOf(string $route): ?string
    {
        return preg_match('~\A(?:pages|media)/([^/]+)~', $route, $match) === 1 ? $match[1] : null;
    }
}
