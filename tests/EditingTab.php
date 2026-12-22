<?php

declare(strict_types=1);

namespace Leporello\Tests;

/**
 * A request to the panel's API names the editing Change set it builds on as a tab does: by the ID the
 * API last answered this session with for that record, beside the `rev` the test gives. A test about
 * another tab names its `changeSet` itself.
 */
trait EditingTab
{
    /** @var array<string, string> the ID of the set last seen, by session and record */
    private array $seenSets = [];

    /** $body with the set this tab last saw, when it carries the `rev` of one and names none. */
    private function namingItsSet(string $session, string $route, mixed $body): mixed
    {
        $record = self::recordOf($route);
        if ($record === null || !is_array($body) || ($body['rev'] ?? 0) === 0 || array_key_exists('changeSet', $body)) {
            return $body;
        }

        return ['changeSet' => $this->seenSets["$session $record"] ?? null] + $body;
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
        }

        return $answer;
    }

    private static function recordOf(string $route): ?string
    {
        return preg_match('~\A(?:pages|media)/([^/]+)~', $route, $match) === 1 ? $match[1] : null;
    }
}
