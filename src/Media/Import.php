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
     * Checks and resizes the file before anything is written. Its bytes go into a new folder first,
     * and the Change set that adds its record goes live at once.
     *
     * @param string $name the client's file name, which says what type the bytes claim to be and is the file's first title
     * @return array{string, Version, Answer} the file's new ID, its version, and what Publish answered
     */
    public static function file(SiteFiles $site, string $bytes, string $name, string $author): array
    {
        [$version, $files] = ImagePipeline::files($bytes, Upload::check($bytes, $name), $name);
        $publish = Publish::of($site, $site->schema());
        $id = Ids::new('md');
        $title = trim(pathinfo($name, PATHINFO_FILENAME));
        Library::of($site)->store($id, $files);
        $record = MediaFile::new(ChangeSet::siteFormat("$site->content/.changes"), $id, $version, $title === '' ? null : $title)->decoded();

        return [$id, $version, $publish->now([new FieldChange($id, '$media', null, null, $record)], $author)];
    }
}
