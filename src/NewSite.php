<?php

declare(strict_types=1);

namespace Leporello;

use Leporello\Changes\Migrations;
use Leporello\Content\Ids;
use Leporello\Content\Page;

/**
 * `leporello new`: the smallest Site that builds, passes `check` and opens in the panel, from `skeleton/`
 * and one home Page. Its Change log is empty, so its history starts with the first edit or `adopt --all`.
 *
 * @phpstan-type Answer array{site: string, created: list<string>, next: list<string>}
 */
final class NewSite
{
    /** @return Answer */
    public static function in(string $folder): array
    {
        $site = str_starts_with($folder, '/') ? $folder : getcwd() . "/$folder";
        foreach (['site', 'content', 'media'] as $taken) {
            if (file_exists("$site/$taken")) {
                throw new ContentError("$folder has a $taken/ already. leporello new starts a Site where there is none.");
            }
        }
        $isNew = !is_dir($site);
        $created = [];
        try {
            foreach (self::files() as $path => $bytes) {
                // What Composer or the forge put there first, such as a composer.json, stays.
                if (file_exists("$site/$path")) {
                    continue;
                }
                $parent = dirname("$site/$path");
                if (!is_dir($parent) && !@mkdir($parent, 0777, true)) {
                    throw new ContentError("Could not create $parent.");
                }
                $created[] = $path;
                if (@file_put_contents("$site/$path", $bytes) !== strlen($bytes)) {
                    throw new ContentError("Could not write $site/$path.");
                }
            }
        } catch (ContentError $e) {
            self::takeBack($site, $created);
            $isNew && @rmdir($site);
            throw $e;
        }

        return [
            'site' => (string) realpath($site),
            'created' => $created,
            'next' => [...($folder === '.' ? [] : ["cd $folder"]), 'composer install', 'vendor/bin/leporello serve'],
        ];
    }

    /** @return array<string, string> the bytes of each file, by path */
    private static function files(): array
    {
        $skeleton = dirname(__DIR__) . '/skeleton';
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($skeleton, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo) {
                $files[substr($file->getPathname(), strlen($skeleton) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files, SORT_STRING);
        $files['composer.json'] = str_replace('{version}', implode('.', array_slice(explode('.', Cli::VERSION), 0, 2)), $files['composer.json'] ?? '');
        $format = Migrations::shipped()->format();
        $files['content/.changes/format.json'] = Json::encode(['format' => $format]);
        $files['content/home/page.json'] = Page::fromDecoded((object) [
            'format' => $format,
            'id' => Ids::new('pg'),
            'template' => 'seite',
            'status' => 'listed',
            'fields' => (object) [
                'title' => 'Startseite',
                'inhalt' => [(object) [
                    'id' => Ids::new('se'),
                    'type' => 'text',
                    'variant' => 'normal',
                    'tone' => 'hell',
                    'fields' => (object) ['text' => (object) [
                        'type' => 'doc',
                        'content' => [(object) ['type' => 'paragraph', 'content' => [(object) ['type' => 'text', 'text' => 'Hier entsteht eine neue Website.']]]],
                    ]],
                ]],
            ],
        ], 'content/home/page.json')->toJson();

        return $files;
    }

    /**
     * Deletes the files a run that failed wrote, and each folder that is empty then.
     *
     * @param list<string> $created
     */
    private static function takeBack(string $site, array $created): void
    {
        foreach (array_reverse($created) as $path) {
            @unlink("$site/$path");
            for ($folder = dirname($path); $folder !== '.' && @rmdir("$site/$folder"); $folder = dirname($folder));
        }
    }
}
