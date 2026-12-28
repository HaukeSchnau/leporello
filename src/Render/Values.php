<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\ContentError;
use Leporello\Schema\Colour as ColourField;
use Leporello\Schema\Link as LinkField;
use Leporello\Schema\Site;
use Leporello\Schema\Template;
use Leporello\Schema\When;

/**
 * One render of one Page in one language: turns stored Field values into what a template prints,
 * and renders the Sections and Embeds the Page holds. Stored Content never picks a file or a class:
 * a Section or Embed whose type the Schema does not declare renders nothing.
 */
final readonly class Values
{
    /**
     * @param array<mixed> $dump the Schema dump, decoded to arrays
     * @param Site $schema the Schema the dump comes from, which holds the custom Field types' render helpers
     * @param string $code the folder that holds `site/`
     * @param ?string $translation the language rendered when it is not the source language
     */
    public function __construct(
        private Links $links,
        private array $dump,
        private Site $schema,
        private string $code,
        private Page $page,
        private ?string $translation,
        private Dates $dates,
        public Listing $pages,
        public HeadingIds $headings,
        /** For the panel's preview: tags what shows a Field, and each Section's `<section>` names its path in `data-section`. */
        private ?FieldTags $tags = null,
        private Forms $forms = new Forms(),
        /** The Page of the Site Fields, and in the panel's preview the tags for its values. */
        private ?Page $site = null,
        private ?FieldTags $siteTags = null,
        /** Which part of its list the Page being rendered shows. */
        private ListPart $part = new ListPart(),
        /** For the Site Fields: the Page they show on, which an Embed in one of them reads. */
        private ?self $on = null,
        /** Whether these values are inside a list of the language's own, where nothing has a Translation. */
        private bool $inOwnList = false,
    ) {}

    /** The ID of the Page being rendered. */
    public function page(): string
    {
        return $this->page->id;
    }

    /** The language being rendered. */
    public function lang(): string
    {
        return $this->translation ?? $this->schema->sourceLanguage();
    }

    /**
     * What a template reads the Page through: an instance of its Template's typed class.
     */
    public function view(): PageView
    {
        $languages = [];
        // Search engines pair the first pages only: another language may have fewer.
        foreach ($this->part->number === 1 ? $this->pages->urls($this->page->id) : [] as $lang => $url) {
            $languages[$lang] = $this->pages->origin . $url . $this->part->path($lang);
        }

        return new ($this->page->template === '' ? KitPage::class : TemplateClasses::page($this->page->template))(
            $this,
            (object) $this->page->fields(),
            self::fields($this->entry('templates', $this->page->template) ?? []),
            $this->at($this->part),
            new Hreflang($languages),
        );
    }

    /**
     * The URL of the Page in the language being rendered, at a part of its list or as its Feed. A Page
     * without a Translation into that language has its source-language URL, as links to it do.
     */
    private function at(ListPart $part, ?string $format = null): ?string
    {
        $urls = $this->pages->urls($this->page->id);
        $lang = isset($urls[$this->lang()]) ? $this->lang() : $this->schema->sourceLanguage();

        return isset($urls[$lang]) ? (new Address($this->page, $lang, $part, $format))->under($urls[$lang]) : null;
    }

    /**
     * The page of $entries that the URL asks for, for PageView::paged().
     *
     * @template T
     * @param array<T> $entries
     * @return Paged<T>
     */
    public function paged(array $entries): Paged
    {
        $size = $this->template()?->pageSize() ?? max(1, count($entries));
        $count = max(1, (int) ceil(count($entries) / $size));
        // Of two lists on one Page, the longer one says how many pages there are.
        $this->part->count = max($this->part->count, $count);

        return new Paged(
            array_slice(array_values($entries), ($this->part->number - 1) * $size, $size),
            $this->part->number,
            $count,
            fn (int $number): Url => $this->url(new ListPart($this->part->filter, $number)),
        );
    }

    /** The option the URL filters the list by, for PageView::filter(). */
    public function filter(): ?\BackedEnum
    {
        $by = $this->template()?->filter();

        return $by === null || $this->part->filter === null
            ? null
            : $this->option(TemplateClasses::option(TemplateClasses::page($by[0]), $by[1]), $this->part->filter, '$path');
    }

    /** For PageView::pageNumber(). */
    public function pageNumber(): int
    {
        return $this->part->number;
    }

    /** Where a part of the Page's list is. */
    public function url(ListPart $part): Url
    {
        return new Url($this->page->id, '$path', $this->at($part), $this->pages->origin);
    }

    /** Where the Page's Feed is, for PageView::feed(). */
    public function feed(string $format): Url
    {
        $template = $this->page->template;

        return Renderer::hasFeed($this->code, $template, $format)
            ? new Url($this->page->id, '$path', $this->at(new ListPart(), $format), $this->pages->origin)
            : throw new ContentError("The Template $template has no Feed in $format: site/templates/$template.$format.php is not there.");
    }

    private function template(): ?Template
    {
        return $this->schema->template($this->page->template);
    }

    /** @return array{site?: SiteView} `$site` for a template, when the Schema declares Site Fields */
    public function site(): array
    {
        $entry = $this->dump[Template::SITE] ?? null;
        if ($this->site === null || !is_array($entry)) {
            return [];
        }
        $values = new self($this->links, $this->dump, $this->schema, $this->code, $this->site, $this->translation, $this->dates, $this->pages, $this->headings, $this->siteTags, $this->forms, $this->site, $this->siteTags, on: $this);

        return ['site' => new (TemplateClasses::site())($values, '', (object) $this->site->fields(), self::fields($entry))];
    }

    /**
     * A Field's value in the language being rendered: its Translation's value at $path, or the
     * stored value when it has none.
     *
     * @param string $owner the typed class that reads it, which names its select enums and item classes
     * @param array<mixed> $field the Field's entry in the dump
     * @param mixed $stored the value stored in the source language
     * @param bool $hidden whether another Field's value hides it, so that it reads as empty in every language
     * @param ?Text $describes the Field beside an image that says what it shows
     */
    public function of(string $owner, string $path, array $field, mixed $stored, bool $hidden = false, ?Text $describes = null): mixed
    {
        $stored = $hidden ? null : $stored;
        $type = is_string($field['type'] ?? null) ? $field['type'] : '';
        // A list may have a Translation from when each language had its own, which counts only while the Schema says so.
        $untranslated = $hidden || $type === 'pages' || $this->inOwnList || ($type === 'list' && ($field['translatable'] ?? false) !== true);
        $translation = $untranslated || $this->translation === null ? null : $this->page->translation($this->translation, $path);
        $isTranslated = $translation instanceof \stdClass && property_exists($translation, 'value');
        $value = $isTranslated ? $translation->value : $stored;
        $name = is_string($field['name'] ?? null) ? $field['name'] : '';
        $id = $this->page->id;

        return match (true) {
            in_array($type, ['text', 'tel', 'email', 'time'], true) && ($value === null || is_string($value)) => new Text($id, $path, $value, $this->tags),
            $type === 'date' && ($value === null || (is_string($value) && preg_match(Date::STORED, $value) === 1)) => new Date($id, $path, $value, $this->lang(), $this->tags),
            $type === 'richtext' && ($value === null || $value instanceof \stdClass) => new RichText($id, $path, $value, $this, $this->tags),
            $type === 'pages' && ($value === null || is_array($value)) => $this->pages->selected(self::strings($value), self::strings($field['of'] ?? [])),
            $type === 'link' && ($value === null || is_string($value)) => new Link($id, $path, $this->links->href($value), $this->pages->origin, fn (): PageView|File|null => $this->target($value)),
            $type === 'image' && ($value === null || is_string($value)) => is_string($value)
                ? new Image($id, $path, $value, new Url($id, $path, $this->links->media($value), $this->pages->origin), $this->links->picture($value), $this->links->file($value), $this->tags, function (string $crop) use ($owner, $name, $field): void {
                    if (!in_array($crop, self::strings($field['crops'] ?? []), true)) {
                        $this->links->cutUndeclared($owner, $name, $crop);
                    }
                }, $describes)
                : new Image($id, $path, null, new Url($id, $path, null), null, null),
            $type === 'file' && ($value === null || is_string($value)) => $value === null ? null : $this->links->file($value),
            $type === 'number' && ($value === null || is_int($value) || is_float($value)) => $this->noted($path, $value),
            $type === 'toggle' && ($value === null || is_bool($value)) => $value === true,
            $type === 'select' && ($field['multiple'] ?? false) === true && ($value === null || is_array($value)) => array_map(
                fn (string $option): \BackedEnum => $this->chosen($field, TemplateClasses::option($owner, $name), $option, $path),
                self::strings($value),
            ),
            $type === 'colour' && ($value === null || is_string($value)) => new Colour($id, $path, $value === null ? null : $this->colour($value, $path)),
            $type === 'select' && ($field['multiple'] ?? false) !== true && ($value === null || is_string($value)) => $value === null ? null : $this->chosen($field, TemplateClasses::option($owner, $name), $value, $path),
            $type === 'list' && ($value === null || is_array($value)) => $this->items(TemplateClasses::item($owner, $name), $path, $value ?? [], self::fields($field), $isTranslated),
            $type === 'sections' && ($value === null || is_array($value)) => $this->sections($path, $value ?? [], self::strings($field['allow'] ?? [])),
            $this->schema->hasFieldType($type) => $this->custom($type, $path, $value),
            default => throw new ContentError("$id $path: a $type Field cannot hold " . get_debug_type($value) . '.'),
        };
    }

    /** A custom Field's value, which prints through its Field type's render helper in the language being rendered. */
    private function custom(string $type, string $path, mixed $value): Custom
    {
        $fieldType = $this->schema->fieldType($type);
        $problems = $value === null ? [] : $fieldType->problems($value);
        if ($problems !== []) {
            throw new ContentError("{$this->page->id} $path: " . implode('; ', $problems) . '.');
        }
        $lang = $this->lang();

        return new (TemplateClasses::custom($type))($this->page->id, $path, $value, static fn (): string => $fieldType->text($value, $lang), $this->tags);
    }

    /** A colour as `#rrggbb`: as stored, or what the Site's colour of that name is now. */
    private function colour(string $value, string $path): string
    {
        $hex = str_starts_with($value, '#') ? $value : $this->schema->colour($value) ?? '';

        return preg_match(ColourField::HEX, $hex) === 1 ? $hex : throw new ContentError("{$this->page->id} $path: \"$value\" is not one of the Site's colours.");
    }

    /** The Page's Tone: what its Template's Tone Field says, or else the Template, or else the Site's first. */
    public function tone(): string
    {
        $template = $this->entry('templates', $this->page->template) ?? [];
        $field = $template['toneField'] ?? null;
        $values = (object) $this->page->fields();
        $chosen = is_string($field) && !isset(When::hidden(self::fields($template), $values)[$field]) ? $values->{$field} ?? null : null;
        $tone = $chosen ?? $template['tone'] ?? null;

        return is_string($tone) ? $tone : $this->schema->toneNames()[0] ?? '';
    }

    private function noted(string $path, int|float|null $value): int|float|null
    {
        $this->tags?->note($path, (string) $value);

        return $value;
    }

    /**
     * An option of a select Field, which a template shows by its label.
     *
     * @param array<mixed> $field the Field's entry in the dump
     * @param class-string<\BackedEnum> $enum
     */
    private function chosen(array $field, string $enum, string $value, string $path): \BackedEnum
    {
        foreach (is_array($field['options'] ?? null) ? $field['options'] : [] as $option) {
            if (is_array($option) && ($option['value'] ?? null) === $value && is_string($option['label'] ?? null)) {
                $this->tags?->note($path, $option['label']);
            }
        }

        return $this->option($enum, $value, $path);
    }

    /** @param class-string<\BackedEnum> $enum */
    public function option(string $enum, string $value, string $path): \BackedEnum
    {
        return $enum::tryFrom($value) ?? throw new ContentError("{$this->page->id} $path: \"$value\" is not one of its options.");
    }

    /** The Page or the file a stored link leads to, or null when it leads out of the Site or nowhere. */
    private function target(?string $link): PageView|File|null
    {
        [$id] = ($link === null ? null : LinkField::reference($link)) ?? [null];

        return match (true) {
            $id === null => null,
            Ids::isPage($id) => $this->pages->page($id),
            default => $this->links->file($id),
        };
    }

    public function href(mixed $target): ?string
    {
        return $this->links->href($target);
    }

    /**
     * A Section's HTML from its Section type's template, inside the `<section>` its CSS selects on.
     * The Section's ID is its anchor, the same in every language, so a link to `pg_…#se_…` finds it
     * wherever it moves.
     * Whatever fails is a SectionError that names the Section.
     */
    public function section(SectionView $section, string $path, string $id, string $type, string $variant, string $tone): string
    {
        try {
            $file = "$this->code/site/sections/$type.php";
            if (!is_file($file)) {
                throw new ContentError("The Section type $type has no site/sections/$type.php.");
            }
            $html = Renderer::include($file, ['section' => $section, 'page' => $this->view(), 'dates' => $this->dates, 'pages' => $this->pages] + $this->site());
        } catch (\Throwable $e) {
            throw new SectionError($path, $e);
        }

        $tag = $this->tags?->marks === true ? sprintf(' data-section="%s"', self::escape($path)) : '';

        return sprintf('<section id="%s" class="%s" data-variant="%s" data-tone="%s"%s>%s</section>', self::escape($id), self::escape($type), self::escape($variant), self::escape($tone), $tag, $html);
    }

    /**
     * An `embed` node's HTML from its Embed's template, which also sees the Page it is on. A node whose type the Schema does not
     * declare renders nothing.
     *
     * @param string $field the path of the rich text Field that holds it
     */
    public function embed(mixed $attrs, string $field): string
    {
        $type = $attrs instanceof \stdClass ? $attrs->type ?? null : null;
        $id = $attrs instanceof \stdClass ? $attrs->id ?? null : null;
        $embed = is_string($type) ? $this->entry('embeds', $type) : null;
        if ($embed === null || !Ids::is('em', $id)) {
            return '';
        }
        $file = "$this->code/site/embeds/$type.php";
        if (!is_file($file)) {
            throw new ContentError("The Embed $type has no site/embeds/$type.php.");
        }
        $fields = $attrs->fields ?? null;

        $html = Renderer::include($file, [
            'embed' => new (TemplateClasses::embed((string) $type))($this, "$field/$id", $fields instanceof \stdClass ? $fields : new \stdClass(), self::fields($embed), (string) $type, $id),
            'page' => ($this->on ?? $this)->view(),
        ] + $this->site());

        return $this->tags?->embed($id, $html) ?? $html;
    }

    /**
     * The form a Section type or an Embed places, for one Section or Embed.
     *
     * @param 'sectionTypes'|'embeds' $kind
     * @param string $instance the Section's or Embed's ID
     */
    public function form(string $kind, string $type, string $instance): Form
    {
        $name = $this->entry($kind, $type)['form'] ?? null;
        $forms = $this->dump['forms'] ?? null;
        $entry = is_string($name) && is_array($forms) ? $forms[$name] ?? null : null;
        if (!is_string($name) || !is_array($entry)) {
            throw new \LogicException("The $kind entry $type places no form.");
        }

        return new Form($name, $entry, $instance, $this->forms, $this->links->href($this->page->id), $this->lang(), $this->translation !== null);
    }

    /**
     * @param class-string<ItemView> $class
     * @param array<mixed> $stored
     * @param array<string, array<mixed>> $fields
     * @param bool $own whether the list is the language's own
     * @return list<ItemView>
     */
    private function items(string $class, string $path, array $stored, array $fields, bool $own): array
    {
        $items = [];
        $values = $own ? $this->inOwnList() : $this;
        foreach ($stored as $item) {
            $id = $item instanceof \stdClass ? $item->id ?? null : null;
            if ($item instanceof \stdClass && is_string($id) && Ids::is('it', $id)) {
                $held = $item->fields ?? null;
                $items[] = new $class($values, "$path/$id", $held instanceof \stdClass ? $held : new \stdClass(), $fields, $id);
            }
        }

        return $items;
    }

    private function inOwnList(): self
    {
        return new self($this->links, $this->dump, $this->schema, $this->code, $this->page, $this->translation, $this->dates, $this->pages, $this->headings, $this->tags, $this->forms, $this->site, $this->siteTags, $this->part, $this->on, true);
    }

    /**
     * Each Section a visitor sees, in their stored order: not hidden, and of a type the Field allows.
     *
     * @param array<mixed> $stored
     * @param list<string> $allow
     * @return list<SectionView>
     */
    private function sections(string $path, array $stored, array $allow): array
    {
        $sections = [];
        foreach ($stored as $section) {
            if (!$section instanceof \stdClass || ($section->hidden ?? false) === true) {
                continue;
            }
            [$id, $type, $variant, $tone] = [$section->id ?? null, $section->type ?? null, $section->variant ?? null, $section->tone ?? null];
            $entry = is_string($type) && in_array($type, $allow, true) ? $this->entry('sectionTypes', $type) : null;
            $tone = $entry !== null && ($entry['tones'] ?? []) === [] ? $this->tone() : $tone;
            if ($entry === null || !is_string($id) || !Ids::is('se', $id) || !is_string($variant) || !is_string($tone)) {
                continue;
            }
            $fields = $section->fields ?? null;
            $sections[] = new (TemplateClasses::section((string) $type))(
                $this,
                "$path/$id",
                $fields instanceof \stdClass ? $fields : new \stdClass(),
                self::fields($entry),
                $id,
                (string) $type,
                $variant,
                $tone,
            );
        }

        return $sections;
    }

    /**
     * A Template's, a Section type's or an Embed's entry in the dump.
     *
     * @return array<mixed>|null
     */
    private function entry(string $kind, string $name): ?array
    {
        $entries = $this->dump[$kind] ?? null;
        $entry = is_array($entries) ? $entries[$name] ?? null : null;

        return is_array($entry) ? $entry : null;
    }

    /**
     * @param array<mixed> $owner a dump entry with `fields`
     * @return array<string, array<mixed>> each Field's entry by name
     */
    public static function fields(array $owner): array
    {
        $fields = [];
        foreach (is_array($owner['fields'] ?? null) ? $owner['fields'] : [] as $field) {
            if (is_array($field) && is_string($field['name'] ?? null)) {
                $fields[$field['name']] = $field;
            }
        }

        return $fields;
    }

    /** @return list<string> */
    public static function strings(mixed $values): array
    {
        return array_values(array_filter(is_array($values) ? $values : [], is_string(...)));
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
