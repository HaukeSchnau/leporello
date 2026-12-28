<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Media\Picture;

/**
 * An image Field's value in a template. Printing it gives its master's URL, escaped, as `url()`
 * does. `img()` writes the whole `<picture>`, from which the browser picks a width;
 * `alt()`, `width()` and `height()` are there for markup of the template's own. An empty value, or
 * one that names no image in the library, prints ''.
 *
 * @phpstan-import-type Source from Picture
 */
final readonly class Image implements \Stringable
{
    /** The width of the plain `src`, for browsers that read no `srcset`. */
    private const int SRC_WIDTH = 1600;

    /**
     * @param ?string $media the media ID the value names
     * @param (\Closure(string): void)|null $onCut hears of each shape the photo is cut to
     * @param ?Text $describes the Field beside it that says what it shows, when the Schema names one (describedBy())
     */
    public function __construct(
        public string $page,
        public string $field,
        private ?string $media,
        private Url $url,
        private ?Picture $picture,
        private ?File $file,
        private ?FieldTags $tags = null,
        private ?\Closure $onCut = null,
        private ?Text $describes = null,
    ) {}

    public function __toString(): string
    {
        return (string) $this->url();
    }

    public function raw(): string
    {
        return $this->url()->raw();
    }

    public function isEmpty(): bool
    {
        return $this->url->isEmpty();
    }

    /** Its master's URL. `url()->absolute()` is the one for Open Graph. */
    public function url(): Url
    {
        $this->tags?->note($this->field, $this->url->raw());

        return $this->url;
    }

    /** What the library knows of the file: its title, type, size and when it was last replaced. */
    public function file(): ?File
    {
        return $this->file;
    }

    /** The file's caption in the page's language. */
    public function caption(): Text
    {
        return $this->file?->caption() ?? new Text($this->page, "$this->field/caption", null);
    }

    /** Who took the photo or drew the graphic. */
    public function credit(): Text
    {
        return $this->file?->credit() ?? new Text($this->page, "$this->field/credit", null);
    }

    /**
     * The file's alt text in the page's language, or in the source language when it has no Translation. Where a Field
     * beside the image describes it, that text, unless it is empty.
     */
    public function alt(): Text
    {
        if ($this->describes?->isEmpty() === false && $this->media !== null) {
            return $this->describes;
        }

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

    /** The point that stays visible, as CSS says a position: `30% 20%`. For a `background-position` of the template's own; img() has it already. */
    public function position(): string
    {
        return $this->picture->focus ?? '50% 50%';
    }

    /**
     * The image as `<picture>`: WebP for browsers that read it, the JPEG (or PNG) for the rest, and the
     * file's alt text in the page's language. The bundle's first rule (Design::IMAGES) gives the `<picture>` no box, so CSS lays the `<img>` out as
     * a child of the element the template puts it in, unless the Site's own CSS gives it one. Its `<source>` is hidden, since Chrome gives it a
     * box of its own there, which takes a grid's first cell.
     *
     * @param string $sizes how wide the image shows, as the `sizes` attribute says it, such as `(min-width: 60rem) 50vw, 100vw`
     * @param Text|string|null $alt alt text to use instead of the file's own
     * @param ?string $class the `<img>`'s class
     * @param 'lazy'|'eager'|null $loading lazy unless $fetchpriority is high
     * @param 'high'|'low'|'auto'|null $fetchpriority `high` for the one large image a visitor sees first
     * @param ?\BackedEnum $crop the shape to cut it to, one of `\Site\Crop`, which the Schema declares with crops()
     */
    public function img(string $sizes = '100vw', Text|string|null $alt = null, ?string $class = null, ?string $loading = null, ?string $fetchpriority = null, ?\BackedEnum $crop = null): string
    {
        $picture = $this->picture;
        if ($picture === null) {
            return '';
        }
        if ($crop !== null && $this->onCut !== null) {
            ($this->onCut)((string) $crop->value);
        }
        $alt = $alt instanceof Text ? $alt->raw() : $alt ?? $this->alt()->raw();
        $src = $picture->url;
        foreach ($picture->fallback as [$url, $width]) {
            if ($width <= self::SRC_WIDTH || $src === $picture->url) {
                $src = $url;
            }
        }

        // The panel finds a picture by its address, as it finds a text by its words.
        $this->tags?->note($this->field, $src);
        $attributes = ['class' => $class, 'loading' => $loading ?? ($fetchpriority === 'high' ? 'eager' : 'lazy'), 'fetchpriority' => $fetchpriority, 'data-crop' => $crop?->value, 'style' => self::style($picture)];
        $more = '';
        foreach (array_filter($attributes, is_string(...)) as $name => $value) {
            $more .= " $name=\"" . self::escaped($value) . '"';
        }
        $html = '<picture data-leporello-bild>'
            . ($picture->webp === [] ? '' : '<source hidden type="image/webp"' . self::srcset($picture->webp, $sizes) . '>')
            . sprintf('<img src="%s"%s width="%d" height="%d" alt="%s"%s>', self::escaped($src), self::srcset($picture->fallback, $sizes), $picture->width, $picture->height, self::escaped($alt), $more)
            . '</picture>';

        return $this->tags?->mark($this->field, $html) ?? $html;
    }

    /** What the client chose for the photo, in its own `style`, so that it holds in every template and against the Site's CSS. */
    private static function style(Picture $picture): ?string
    {
        return match (true) {
            $picture->isWhole => 'object-fit: contain' . ($picture->around === null ? '' : "; background: url($picture->around) center / 100% 100%"),
            $picture->focus !== null => "object-position: $picture->focus",
            default => null,
        };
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
