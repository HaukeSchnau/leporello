<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Changes\SiteLock;
use Leporello\Forms\Answers;
use Leporello\Forms\Submissions;
use Leporello\Render\HtmlCache;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * The panel's routes under `forms`: what visitors sent through each form. PanelApi checks the
 * session and the CSRF token first. Submissions belong to the client, so an editor reaches every
 * route here, as an admin does; no Assistant reaches any.
 *
 * Every JSON answer is `{forms}`, all forms with their submissions, so the panel shows what is left
 * after a write without asking again.
 */
final readonly class SubmissionsApi
{
    private Submissions $submissions;

    public function __construct(private SiteFiles $site)
    {
        $this->submissions = Submissions::of($site);
    }

    /** @return array{int, string, array<string, string>} */
    public function list(): array
    {
        return self::json(200, ['forms' => array_map(fn (string $form): array => [
            'name' => $form,
            'label' => $this->form($form)['label'],
            'retentionDays' => $this->submissions->retentionDays($form),
            'submissions' => array_map(fn (array $submission): array => [
                'id' => $submission['id'],
                'path' => $submission['path'],
                'receivedAt' => gmdate('Y-m-d\TH:i:s\Z', $submission['receivedAt']),
                'notified' => $submission['notified'],
                'answers' => Answers::of($this->form($form)['fields'], $submission['fields']),
            ], $this->submissions->list($form)),
        ], $this->submissions->forms())]);
    }

    /**
     * The submissions of $form as a CSV file that a German Excel opens by double-click: UTF-8 with a
     * byte order mark, semicolons and CRLF.
     *
     * @return array{int, string, array<string, string>}
     */
    public function export(string $form): array
    {
        if (!$this->has($form)) {
            return self::noForm();
        }
        $zone = $this->site->config()->zone;
        $local = static fn (int $time, string $format): string => (new \DateTimeImmutable("@$time"))->setTimezone($zone)->format($format);
        $fields = $this->form($form)['fields'];
        // The form's Fields first, then every other name a submission holds, so one from before a change to the form loses nothing.
        $columns = array_column(Answers::of($fields, []), 'label', 'name');
        $rows = [];
        foreach ($this->submissions->list($form) as $submission) {
            $answers = Answers::of($fields, $submission['fields']);
            $columns += array_column($answers, 'label', 'name');
            $rows[] = [$submission, array_column($answers, 'value', 'name')];
        }
        $csv = fopen('php://temp', 'w+');
        if ($csv === false) {
            throw new \RuntimeException('Could not open a temp file for the export.');
        }
        self::putRow($csv, ['Eingegangen', 'Seite', ...array_values($columns), 'Benachrichtigung']);
        foreach ($rows as [$submission, $values]) {
            self::putRow($csv, [
                $local($submission['receivedAt'], 'd.m.Y H:i'),
                $submission['path'],
                ...array_map(static fn (int|string $name): string => $values[$name] ?? '', array_keys($columns)),
                $submission['notified'] ? 'gesendet' : 'nicht gesendet',
            ]);
        }

        return [200, "\u{FEFF}" . stream_get_contents($csv, offset: 0), [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"$form-{$local(TestHooks::time(), 'Y-m-d')}.csv\"",
            'Cache-Control' => 'no-store',
        ]];
    }

    /**
     * Sets how long the Site keeps the submissions of $form, from `{days}`. A shorter period deletes
     * what is already older at once.
     *
     * @return array{int, string, array<string, string>}
     */
    public function keepFor(string $form, \stdClass $input): array
    {
        if (!$this->has($form)) {
            return self::noForm();
        }
        $days = $input->days ?? null;
        if (!is_int($days) || $days < 1 || $days > Submissions::MAX_DAYS) {
            return self::json(400, ['error' => 'Nachrichten lassen sich zwischen 1 und ' . Submissions::MAX_DAYS . ' Tagen aufbewahren.']);
        }
        $this->submissions->keepFor($form, $days);
        $cache = HtmlCache::of($this->site);
        if ($cache !== null) {
            SiteLock::of($this->site)->hold($cache->refresh(...));
        }

        return $this->list();
    }

    /** @return array{int, string, array<string, string>} */
    public function delete(string $form, string $id): array
    {
        if (!$this->has($form)) {
            return self::noForm();
        }
        $this->submissions->delete($form, $id);

        return $this->list();
    }

    /** Whether the Site has a form $form. Its name comes from the request, so nothing builds a path from it before this. */
    private function has(string $form): bool
    {
        return in_array($form, $this->submissions->forms(), true);
    }

    /** @return array{label: string, fields: list<array<string, mixed>>} what the Schema says of $form, or its bare name when it dropped the form */
    private function form(string $form): array
    {
        $schema = $this->site->schema();
        $entry = $schema->hasForm($form) ? $schema->form($form)->toDump() : ['label' => $form, 'fields' => []];

        return ['label' => $entry['label'], 'fields' => $entry['fields']];
    }

    /**
     * Writes one row. A visitor chose most of its cells, and Excel runs a cell that starts with one
     * of these characters as a formula, so such a cell gets an apostrophe in front, which makes it
     * text. So does a number with a leading zero, such as a phone number, whose zero Excel would drop.
     *
     * @param resource $csv
     * @param list<string> $cells
     */
    private static function putRow($csv, array $cells): void
    {
        $text = array_map(static fn (string $cell): string => preg_match('/\A(?:[=+\-@\t\r]|0\d+\z)/', $cell) === 1 ? "'$cell" : $cell, $cells);
        fputcsv($csv, $text, ';', escape: '', eol: "\r\n");
    }

    /** @return array{int, string, array<string, string>} */
    private static function noForm(): array
    {
        return self::json(404, ['error' => 'Dieses Formular gibt es nicht.']);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{int, string, array<string, string>}
     */
    private static function json(int $status, array $body): array
    {
        return [$status, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]];
    }
}
