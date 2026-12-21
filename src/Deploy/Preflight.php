<?php

declare(strict_types=1);

namespace Leporello\Deploy;

use Leporello\Changes\ChangeSet;
use Leporello\Changes\Migrate;
use Leporello\Changes\Migrations;
use Leporello\Changes\Publish;
use Leporello\Changes\SiteLock;
use Leporello\Content\Pages;
use Leporello\Doctor;
use Leporello\SiteFiles;

/**
 * Whether the release that runs can take over the webspace, checked before a Deploy switches to it:
 * PHP and its extensions, the folders the Site writes, the Site lock, whether the release reads the
 * Content's format, and a dry run of every migration the switch would start. The dry run migrates a
 * copy of the Content in `storage/tmp/`, taken under the Site lock, and deletes it after.
 *
 * It writes nothing the Site reads, so it runs while the release before stays live. A Deploy runs it
 * over HTTPS, in the web's PHP; a host with a shell runs it with `leporello preflight`.
 *
 * @phpstan-type Check array<string, mixed>
 * @phpstan-type Report array{release: string, ok: bool, checks: array{php: Check, extensions: Check, writable: Check, lock: Check, format: Check, migrations: Check}}
 */
final readonly class Preflight
{
    /** The folders the Site writes, by their path in the docroot. */
    private const array FOLDERS = ['.', 'content', 'content/.changes', 'content/.changes/pending', 'content/.changes/log', 'media', 'storage', 'cache'];

    /** @return Report */
    public static function run(SiteFiles $site): array
    {
        $webspace = $site->webspace ?? throw new DeployError('preflight runs on a webspace, in the release it checks.');
        $migrations = Migrations::shipped();
        $missing = array_values(array_filter(Doctor::EXTENSIONS, static fn (string $name): bool => !extension_loaded($name)));
        $notWritable = array_values(array_filter(self::FOLDERS, static fn (string $folder): bool => is_dir("$webspace/$folder") && !is_writable("$webspace/$folder")));
        $scratch = $site->storage('tmp') . '/preflight-' . bin2hex(random_bytes(8));
        try {
            try {
                SiteLock::of($site)->hold(static fn () => self::copyContent($site->content, "$scratch/content"));
                $lock = ['ok' => true, 'mode' => Doctor::lockMode($site)];
            } catch (\Throwable $e) {
                $lock = ['ok' => false, 'mode' => Doctor::lockMode($site), 'error' => "The Site lock could not be taken: {$e->getMessage()}"];
            }
            $format = self::format(ChangeSet::siteFormat("$site->content/.changes"), $migrations->format());
            $dryRun = $lock['ok'] && $format['ok']
                ? self::dryRun($site, "$scratch/content", $migrations)
                : ['ok' => null, 'error' => 'Not run, because a check above failed.'];
        } finally {
            self::removeTree($scratch);
        }
        $checks = [
            // A PHP older than the floor cannot parse this release, so its preflight answers no report at all.
            'php' => ['ok' => true, 'version' => PHP_VERSION],
            'extensions' => ['ok' => $missing === [], 'missing' => $missing],
            'writable' => ['ok' => $notWritable === [], 'notWritable' => $notWritable],
            'lock' => $lock,
            'format' => $format,
            'migrations' => $dryRun,
        ];

        return [
            'release' => basename($site->code),
            'ok' => array_filter($checks, static fn (array $check): bool => $check['ok'] !== true) === [],
            'checks' => $checks,
        ];
    }

    /** @return Check */
    private static function format(int $site, int $release): array
    {
        $check = ['ok' => $site <= $release, 'site' => $site, 'release' => $release];

        return $check['ok'] ? $check : $check + ['error' => "The Content is at format $site, newer than the format $release this release reads. Only the release that migrated it can bring it back down."];
    }

    /**
     * Migrates the copy at $content as the switch would migrate the Content.
     *
     * @return Check
     */
    private static function dryRun(SiteFiles $site, string $content, Migrations $migrations): array
    {
        try {
            $answer = (new Migrate($content, new Publish($content, $site->schema(), SiteLock::flock("$content/.changes")), $migrations))();
        } catch (\Throwable $e) {
            error_log("Leporello: the preflight's dry run failed: $e");

            return ['ok' => false, 'error' => $e->getMessage()];
        }

        return ['ok' => true, 'steps' => array_map(static fn (array $step): array => ['from' => $step['from'], 'to' => $step['to'], 'pages' => $step['pages']], $answer['steps'])];
    }

    /** Copies what a migration reads and rewrites: the Pages, the format and the pending Change sets. */
    private static function copyContent(string $from, string $to): void
    {
        $files = [...Pages::files($from), "$from/.changes/format.json", ...glob("$from/.changes/pending/*.json") ?: []];
        foreach ($files as $file) {
            $copy = $to . substr($file, strlen($from));
            if (!is_dir(dirname($copy)) && !mkdir(dirname($copy), 0777, true) && !is_dir(dirname($copy))) {
                throw new \RuntimeException('Could not copy the Content for the dry run.');
            }
            // A fresh pending file needs no lock, so one may be gone by now.
            if (!@copy($file, $copy) && is_file($file)) {
                throw new \RuntimeException('Could not copy the Content for the dry run.');
            }
        }
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);

            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            self::removeTree("$path/$entry");
        }
        @rmdir($path);
    }
}
