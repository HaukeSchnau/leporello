<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Media\MediaFile;
use Leporello\Media\Upload;

/**
 * A file of the media library in a template: a file Field's value, which is null when the Field is
 * empty, or what a link or an image leads to. It knows its current version and its own Fields, in the
 * language being rendered. A player is the template's own markup:
 * `<audio controls src="<?= $audio->url() ?>"></audio>`.
 */
final readonly class File
{
    /** @param \Closure(): ?string $replaced when its current version went live, as a date Field stores it */
    public function __construct(
        private MediaFile $file,
        private Url $url,
        private string $lang,
        private \Closure $replaced,
        private ?FieldTags $tags = null,
    ) {}

    public function url(): Url
    {
        return $this->url;
    }

    public function title(): Text
    {
        return $this->text('title');
    }

    public function caption(): Text
    {
        return $this->text('caption');
    }

    /** Who took the photo or drew the graphic. */
    public function credit(): Text
    {
        return $this->text('credit');
    }

    /** Its type for the browser, such as `video/mp4`, as a `<source>`'s `type` says it. */
    public function mime(): string
    {
        return $this->file->file()['type'];
    }

    /** What people call its type: `PDF`, `JPEG`, `PNG`, `WebP`, `GIF`, `MP3`, `M4A`, `WAV` or `MP4`. */
    public function type(): string
    {
        return Upload::NAMES[$this->file->file()['type']] ?? '';
    }

    public function bytes(): int
    {
        return $this->file->file()['size'];
    }

    /** Its size as people read it, `1,2 MB` in German and `1.2 MB` in English. */
    public function size(): string
    {
        $kilobytes = max(1, (int) round($this->bytes() / 1000));

        return $kilobytes < 1000 ? "$kilobytes KB" : number_format($this->bytes() / 1_000_000, 1, $this->lang === 'de' ? ',' : '.', '') . ' MB';
    }

    /**
     * When its current version went live, on the Site's wall clock: its upload, or the last time it was
     * replaced. Empty once `prune` has taken that entry out of the Change log.
     */
    public function replaced(): Date
    {
        return new Date($this->file->id, '$file', ($this->replaced)(), $this->lang);
    }

    private function text(string $field): Text
    {
        $value = $this->file->fieldIn($field, $this->lang);

        return new Text($this->file->id, $field, is_string($value) ? $value : null, $this->tags);
    }
}
