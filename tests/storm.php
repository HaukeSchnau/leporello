<?php

// The processes of LockTest's storms, after the change-log spike's concurrency script. Each one
// drives `leporello publish` as a client would and prints what it saw as JSON.
//
//   php storm.php writer <site> <field> <saves>    saves <field> 1..saves and the shared counter, retrying on conflict
//   php storm.php updater <site> <id> <stopfile>    publishes the stale Change set <id> until <stopfile> exists
//   php storm.php reader <site> <path> <stopfile>   reads <path> until <stopfile> exists

declare(strict_types=1);

const PAGE = 'pg_01JFQ9H0ME0000000000000000';

/** @return array{int, ?string, mixed} the exit code, the result it answered, and all it printed */
function publish(string $site, string $id): array
{
    $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/leporello', 'publish', $id], [1 => ['pipe', 'w']], $pipes, $site);
    if ($process === false) {
        throw new RuntimeException('Could not start leporello.');
    }
    $answer = json_decode((string) stream_get_contents($pipes[1]), true);
    $result = is_array($answer) && is_string($answer['result'] ?? null) ? $answer['result'] : null;

    return [proc_close($process), $result, $answer];
}

/** @return ?array<string, string> the Fields of the Page, or null for a torn read */
function fields(string $site): ?array
{
    $page = json_decode((string) @file_get_contents("$site/content/home/page.json"), true);
    if (!is_array($page) || !is_array($page['fields'] ?? null)) {
        return null;
    }

    $fields = [];
    foreach ($page['fields'] as $name => $value) {
        $fields[(string) $name] = is_string($value) ? $value : '';
    }

    return $fields;
}

/** A fresh Change set ID: `cs_` plus a ULID. */
function changeSetId(): string
{
    $crockford = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    $id = '';
    for ($time = (int) (microtime(true) * 1000), $i = 0; $i < 10; $i++, $time = intdiv($time, 32)) {
        $id = $crockford[$time % 32] . $id;
    }
    for ($i = 0; $i < 16; $i++) {
        $id .= $crockford[random_int(0, 31)];
    }

    return "cs_$id";
}

/**
 * Created without the lock, as the panel and the MCP server create pending Change sets.
 *
 * @param list<array<string, string>> $changes
 */
function writePending(string $site, string $id, array $changes): void
{
    $temp = "$site/content/.changes/pending/.$id.tmp";
    file_put_contents($temp, json_encode(['id' => $id, 'status' => 'editing', 'format' => 1, 'author' => 'user:storm', 'changes' => $changes], JSON_PRETTY_PRINT) . "\n");
    rename($temp, "$site/content/.changes/pending/$id.json");
}

[, $role, $site] = $argv;
$stats = ['torn' => 0];

if ($role === 'writer') {
    [, , , $field, $saves] = $argv;
    $stats += ['saves' => 0, 'conflicts' => 0, 'errors' => 0];
    for ($k = 1; $k <= (int) $saves && $stats['errors'] < 10; $k++) {
        while ($stats['errors'] < 10) {
            $fields = fields($site);
            if ($fields === null) {
                $stats['torn']++;
                continue;
            }
            $id = changeSetId();
            writePending($site, $id, [
                ['page' => PAGE, 'field' => $field, 'before' => $fields[$field], 'after' => (string) $k],
                ['page' => PAGE, 'field' => 'counter', 'before' => $fields['counter'], 'after' => (string) ((int) $fields['counter'] + 1)],
            ]);
            [$exitCode, $result, $answer] = publish($site, $id);
            if ($exitCode === 0 && $result === 'live') {
                $stats['saves']++;
                break;
            }
            if ($result !== 'conflicted') {
                $stats['errors']++;
                fwrite(STDERR, "publish $id: exit $exitCode, " . json_encode($answer) . "\n");
            }
            // Someone saved in between. The client drops its stale Change set, reads again and retries.
            @unlink("$site/content/.changes/pending/$id.json");
            $stats['conflicts']++;
        }
    }
} elseif ($role === 'updater') {
    [, , , $id, $stop] = $argv;
    $stats += ['publishes' => 0, 'errors' => 0];
    while (!is_file($stop)) {
        [, $result] = publish($site, $id);
        $stats['publishes']++;
        if ($result !== 'conflicted') {
            $stats['errors']++;
        }
    }
} elseif ($role === 'reader') {
    [, , , $path, $stop] = $argv;
    $stats += ['reads' => 0, 'versions' => []];
    $last = null;
    while (!is_file($stop)) {
        $raw = @file_get_contents("$site/$path");
        if ($raw === false) {
            continue;
        }
        $stats['reads']++;
        if (!is_array(json_decode($raw, true))) {
            $stats['torn']++;
        } elseif ($raw !== $last) {
            $stats['versions'][] = $last = $raw;
        }
    }
}

echo json_encode($stats), "\n";
