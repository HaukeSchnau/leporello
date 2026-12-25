<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\Changes\ChangeSet;
use Leporello\Changes\FieldChange;
use Leporello\Changes\Publish;
use Leporello\Content\Ids;
use Leporello\SiteFiles;

/**
 * A new file in the library, from `media:import` or the panel's upload.
 *
 * @phpstan-import-type Answer from Publish
 * @phpstan-import-type Version from Upload
 */
final class Import
{
    /**
     * Checks and resizes the file before the library has it. Its bytes go into a new folder first,
     * and the Change set that adds its record goes live at once.
     *
     * @param string $path the file from Library::receive()
     * @param string $name the client's file name, which is the file's first title
     * @return array{string, Version, Answer} the file's new ID, its version, and what Publish answered
     */
    public static function file(SiteFiles $site, string $path, string $name, string $author): array
    {
        $upload = Upload::check($path, $name);
        $publish = Publish::of($site, $site->schema());
        $id = Ids::new('md');
        $title = trim(pathinfo($name, PATHINFO_FILENAME));
        $version = Library::of($site)->add($id, $path, $upload, $name);
        $record = MediaFile::new(ChangeSet::siteFormat("$site->content/.changes"), $id, $version, $title === '' ? null : $title)->decoded();

        return [$id, $version, $publish->now([new FieldChange($id, '$media', null, null, $record)], $author)];
    }
}
