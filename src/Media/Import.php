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
 */
final class Import
{
    /**
     * Checks and resizes the file before anything is written. Its bytes go into a new folder first,
     * and the Change set that adds its record goes live at once.
     *
     * @param string $name the client's file name, which says what type the bytes claim to be
     * @return array{string, Answer} the file's new ID, and what Publish answered
     */
    public static function file(SiteFiles $site, string $bytes, string $name, string $author, ?string $title = null): array
    {
        [$version, $files] = ImagePipeline::files($bytes, Upload::check($bytes, $name), $name);
        $publish = Publish::of($site, $site->schema());
        $id = Ids::new('md');
        Library::of($site)->store($id, $files);
        $record = MediaFile::new(ChangeSet::siteFormat("$site->content/.changes"), $id, $version, $title)->decoded();

        return [$id, $publish->now([new FieldChange($id, '$media', null, null, $record)], $author)];
    }
}
