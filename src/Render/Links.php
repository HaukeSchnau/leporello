<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Ids;
use Leporello\Media\Library;
use Leporello\Media\Picture;
use Leporello\Schema\Link;

/**
 * Turns a stored link target into the URL a visitor follows, as it is at render time. Everything a render
 * reads from the media library goes through here, whichever Field it comes from, and is noted, so the
 * HTML cache lets go of the Page when one of those files changes.
 */
final class Links
{
    /** @var array<string, true> */
    private array $read = [];

    /** @var array<string, array{string, string, string}> */
    private array $undeclaredCuts = [];

    /** @param string $lang the language of the text that holds the links */
    public function __construct(
        private readonly UrlTree $tree,
        private readonly string $lang,
        private readonly Library $library,
        private readonly Replacements $replacements,
        private readonly ?FieldTags $tags = null,
    ) {}

    /**
     * The URL of $target, or null when it is no allowed target or names no public Page or no file in the
     * library. An external URL stays as it is. A Page reference becomes the Page's URL in the text's
     * language, or in the source language when the Page has no Translation into it, so a moved Page keeps
     * its links. A media reference becomes its file's current version, the same in every language.
     */
    public function href(mixed $target): ?string
    {
        if (!is_string($target) || !Link::allows($target)) {
            return null;
        }
        $reference = Link::reference($target);
        if ($reference === null) {
            return $target;
        }
        [$id, $fragment] = $reference;
        $url = Ids::isPage($id) ? $this->tree->href($id, $this->lang) : $this->media($id);

        return $url === null || $fragment === null ? $url : "$url#$fragment";
    }

    /** The URL of the media file's current version, or null when no file in the library has the ID. */
    public function media(string $id): ?string
    {
        $this->read[$id] = true;

        return $this->library->url($id);
    }

    /** The media file as a template reads it, or null when no file in the library has the ID. */
    public function file(string $id): ?File
    {
        $this->read[$id] = true;
        $file = $this->library->get($id);

        return $file === null ? null : new File($file, new Url($id, '$file', $this->media($id), $this->tree->origin), $this->lang, fn (): ?string => $this->replacements->of($id), $this->tags?->noting($id));
    }

    /** The image as a page in the text's language shows it, or null when no image in the library has the ID. */
    public function picture(string $id): ?Picture
    {
        $this->read[$id] = true;

        return $this->library->picture($id, $this->lang);
    }

    /** Notes that a template cuts the photo of the image Field $name of $owner, a typed class, to a shape the Field doesn't name. */
    public function cutUndeclared(string $owner, string $name, string $crop): void
    {
        $this->undeclaredCuts["$owner $name $crop"] = [$owner, $name, $crop];
    }

    /** @return array<string, array{string, string, string}> each such cut once: the typed class, the Field and the shape */
    public function undeclaredCuts(): array
    {
        return $this->undeclaredCuts;
    }

    /** @return list<string> the IDs of the media files the render read so far, those the library lacks too, since an undone deletion brings them back */
    public function read(): array
    {
        return array_keys($this->read);
    }
}
