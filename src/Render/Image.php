<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Media\Picture;

/**
 * An image Field's value in a template. Printing it gives its master's URL, escaped, as a link
 * Field's value does. `img()` writes the whole `<picture>`, from which the browser picks a width;
 * `alt()`, `width()` and `height()` are there for markup of the template's own. An empty value, or
 * one that names no image in the library, prints ''.
 *
 * @phpstan-import-type Source from Picture
 */
final readonly class Image implements \Stringable
{
    /** The width of the plain `src`, for browsers that read no `srcset`. */
    private const int SRC_WIDTH = 1600;

    /** @param ?string $media the media ID the value names */
    public function __construct(
        public string $page,
        public string $field,
        private ?string $media,
        private ?string $url,
        private ?Picture $picture,
        private ?FieldTags $tags = null,
    ) {}

    public function __toString(): string
    {
        return self::escaped($this->raw());
    }

    public function raw(): string
    {
        return $this->url ?? '';
    }

    /** The file's alt text in the page's language, or in the source language when it has no Translation. */
    public function alt(): Text
    {
        return $this->media === null ? new Text($this->page, "$this->field/alt", null) : new Text($this->media, 'alt', $this->picture?->alt);
    }

    /** The master's width in pixels, null for an empty value. */
    public function width(): ?int
    {
        return $this->picture?->width;
    }

    public function height(): ?int
    {
        return $this->picture?->height;
    }

    /**
     * The image as `<picture>`: WebP for browsers that read it, the JPEG (or PNG) for the rest, and the
     * file's alt text in the page's language.
     *
     * @param string $sizes how wide the image shows, as the `sizes` attribute says it, such as `(min-width: 60rem) 50vw, 100vw`
     * @param Text|string|null $alt alt text to use instead of the file's own
     */
    public function img(string $sizes = '100vw', Text|string|null $alt = null): string
    {
        $picture = $this->picture;
        if ($picture === null) {
            return '';
        }
        $alt = $alt instanceof Text ? $alt->raw() : $alt ?? $picture->alt ?? '';
        $src = $picture->url;
        foreach ($picture->fallback as [$url, $width]) {
            if ($width <= self::SRC_WIDTH || $src === $picture->url) {
                $src = $url;
            }
        }

        $html = '<picture>'
            . ($picture->webp === [] ? '' : '<source type="image/webp"' . self::srcset($picture->webp, $sizes) . '>')
            . sprintf('<img src="%s"%s width="%d" height="%d" alt="%s">', self::escaped($src), self::srcset($picture->fallback, $sizes), $picture->width, $picture->height, self::escaped($alt))
            . '</picture>';

        return $this->tags?->mark($this->field, $html) ?? $html;
    }

    /** @param Source $files */
    private static function srcset(array $files, string $sizes): string
    {
        if ($files === []) {
            return '';
        }
        $candidates = [];
        foreach ($files as [$url, $width]) {
            $candidates[] = "$url {$width}w";
        }

        return sprintf(' srcset="%s" sizes="%s"', self::escaped(implode(', ', $candidates)), self::escaped($sizes));
    }

    private static function escaped(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
