<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Json;
use Leporello\Schema\Items;
use Leporello\Schema\Link;
use Leporello\Schema\SectionType;
use Leporello\Schema\Site;
use Leporello\Schema\Template;
use Leporello\SiteFiles;

/**
 * Where each media file is used: every Field of every Page that references it, by ID or in a link.
 * It is derived from `content/`, so it can always be rebuilt. `storage/state/media-uses.json` holds it
 * with the seq it is true at, and refresh() brings it up to the log's head by reading again only the
 * Pages the newer entries touched, as the HTML cache does. A hand edit has no entry until something
 * records it, so before a file goes, Publish calls rebuild() instead.
 *
 * A reference inside a sections Field or a list names its Section or list item by ID. Rich text is
 * one value, so a reference inside it, or inside one of its Embeds, names the rich text Field.
 *
 * @phpstan-type Use array{page: string, field: string, lang?: string}
 * @phpstan-type Index array{seq: int, uses: array<string, list<Use>>}
 */
final readonly class Uses
{
    private string $file;
    private ChangeLog $log;

    /** @param string $content the Site's `content/` folder */
    public function __construct(private string $content, private AtomicFiles $files)
    {
        $this->file = dirname($content) . '/storage/state/media-uses.json';
        $this->log = new ChangeLog("$content/.changes/log", $files);
    }

    /** Drops the stored index, so the next refresh() rebuilds it: for when `content/` was replaced as a whole. */
    public function forget(): void
    {
        if (is_file($this->file) && !unlink($this->file)) {
            throw new \RuntimeException('Could not delete storage/state/media-uses.json.');
        }
    }

    /**
     * The index at the log's head. The caller holds the Site lock.
     *
     * @return Index
     */
    public function refresh(): array
    {
        $index = $this->stored();
        $head = $this->log->head();
        if ($index === null || $index['seq'] > $head) {
            return $this->rebuild();
        }
        if ($index['seq'] === $head) {
            return $index;
        }
        $touched = [];
        foreach ($this->log->since($index['seq']) as [, , $changes]) {
            foreach ($changes as $change) {
                if (Ids::isPage($change->page)) {
                    $touched[$change->page] = true;
                }
            }
        }
        $byPage = self::byPage($index['uses']);
        $pages = $this->pages();
        foreach (array_keys($touched) as $id) {
            unset($byPage[$id]);
            if ($pages->pathOf($id) !== null) {
                $byPage[$id] = self::inPage($pages->get($id));
            }
        }

        return $this->write($head, $byPage);
    }

    /**
     * The index read again from every Page. The caller holds the Site lock.
     *
     * @return Index
     */
    public function rebuild(): array
    {
        return $this->write($this->log->head(), $this->now());
    }

    /**
     * Each live Page's references, read from every Page and written nowhere, for a caller that does
     * not hold the Site lock.
     *
     * @return array<string, array<string, list<Use>>> by Page, then by media ID
     */
    public function now(): array
    {
        $byPage = [];
        $pages = $this->pages();
        foreach (array_keys($pages->paths()) as $id) {
            $byPage[$id] = self::inPage($pages->get($id));
        }

        return $byPage;
    }

    /**
     * Each live Page's references as the last Publish left them, for a caller that only says where a file is and holds no lock.
     *
     * @return array<string, array<string, list<Use>>> by Page, then by media ID
     */
    public function last(): array
    {
        $stored = $this->stored();

        return $stored === null ? $this->now() : self::byPage($stored['uses']);
    }

    /** The Pages as they are now: a Publish creates, moves and deletes some between two calls. */
    private function pages(): Pages
    {
        return new Pages($this->content, $this->files);
    }

    /**
     * Every reference to a media file on a Page, by media ID.
     *
     * @return array<string, list<Use>>
     */
    public static function inPage(Page $page): array
    {
        $uses = [];
        foreach (self::inFields((object) $page->fields()) as [$media, $field]) {
            $uses[$media][] = ['page' => $page->id, 'field' => $field];
        }
        foreach ($page->translations() as $lang => $byPath) {
            foreach ($byPath instanceof \stdClass ? get_object_vars($byPath) : [] as $path => $translation) {
                $value = $translation instanceof \stdClass ? $translation->value ?? null : null;
                foreach (self::references($value, (string) $path) as [$media, $field]) {
                    $uses[$media][] = ['page' => $page->id, 'field' => $field, 'lang' => $lang];
                }
            }
        }

        return $uses;
    }

    /**
     * Those of the files on $page that visitors see while it is online: not one that only a hidden Section holds, or a
     * Field that another Field's value hides.
     *
     * @param array<string, list<Use>> $uses what inPage() says of $page
     * @return list<string>
     */
    public static function seen(array $uses, Page $page, Site $schema): array
    {
        $template = $uses === [] ? null : $schema->template($page->template);
        if ($template === null) {
            return [];
        }
        $hidden = self::hiddenIn($template, (object) $page->fields(), $schema);
        $isSeen = static fn (string $field): bool => array_filter($hidden, static fn (string $path): bool => str_starts_with("$field/", "$path/")) === [];

        return array_map(strval(...), array_keys(array_filter($uses, static fn (array $on): bool => array_filter(array_column($on, 'field'), $isSeen) !== [])));
    }

    /** @return list<string> the paths of what no visitor sees of $values, each Section and Field once */
    private static function hiddenIn(Template|SectionType|Items $holder, \stdClass $values, Site $schema): array
    {
        $paths = array_map(strval(...), array_keys($holder->hidden($values)));
        foreach (array_diff_key(get_object_vars($values), array_flip($paths)) as $name => $value) {
            foreach (is_array($value) ? $value : [] as $item) {
                if (!$item instanceof \stdClass || !is_string($item->id ?? null) || !($item->fields ?? null) instanceof \stdClass) {
                    continue;
                }
                $type = $item->type ?? null;
                $inner = is_string($type) && $schema->hasSectionType($type) ? $schema->sectionType($type) : $holder->field($name);
                $found = match (true) {
                    ($item->hidden ?? false) === true => [null],
                    $inner instanceof SectionType, $inner instanceof Items => self::hiddenIn($inner, $item->fields, $schema),
                    default => [],
                };
                array_push($paths, ...array_map(static fn (?string $path): string => "$name/$item->id" . ($path === null ? '' : "/$path"), $found));
            }
        }

        return $paths;
    }

    /**
     * @param array<string, array<string, list<Use>>> $byPage each Page's references, by media ID
     * @return array<string, list<Use>>
     */
    public static function merged(array $byPage): array
    {
        $uses = [];
        foreach ($byPage as $references) {
            foreach ($references as $media => $list) {
                $uses[$media] = [...$uses[$media] ?? [], ...$list];
            }
        }
        ksort($uses);
        foreach ($uses as &$list) {
            usort($list, static fn (array $a, array $b) => [$a['page'], $a['field'], $a['lang'] ?? ''] <=> [$b['page'], $b['field'], $b['lang'] ?? '']);
        }

        return $uses;
    }

    /**
     * The index's references grouped by the Page they sit on, as merged() takes them.
     *
     * @param array<string, list<Use>> $uses
     * @return array<string, array<string, list<Use>>>
     */
    public static function byPage(array $uses): array
    {
        $byPage = [];
        foreach ($uses as $media => $list) {
            foreach ($list as $use) {
                $byPage[$use['page']][$media][] = $use;
            }
        }

        return $byPage;
    }

    /**
     * The media IDs that Field values reference, as a Page or a Section stores them, each with its Field path.
     *
     * @return list<array{string, string}>
     */
    public static function inFields(\stdClass $fields): array
    {
        $found = [];
        foreach (get_object_vars($fields) as $name => $value) {
            array_push($found, ...self::references($value, (string) $name));
        }

        return $found;
    }

    /**
     * The media IDs a value references, each with the Field path it sits at.
     *
     * @return list<array{string, string}>
     */
    private static function references(mixed $value, string $path): array
    {
        if (is_string($value)) {
            $reference = Link::reference($value);

            return $reference !== null && Ids::isMedia($reference[0]) ? [[$reference[0], $path]] : [];
        }
        $found = [];
        if (is_array($value)) {
            foreach ($value as $item) {
                $id = $item instanceof \stdClass ? $item->id ?? null : null;
                $fields = $item instanceof \stdClass ? $item->fields ?? null : null;
                if ((Ids::is('se', $id) || Ids::is('it', $id)) && $fields instanceof \stdClass) {
                    foreach (get_object_vars($fields) as $name => $inner) {
                        array_push($found, ...self::references($inner, "$path/$id/$name"));
                    }
                } else {
                    array_push($found, ...self::references($item, $path));
                }
            }
        } elseif ($value instanceof \stdClass) {
            foreach (get_object_vars($value) as $inner) {
                array_push($found, ...self::references($inner, $path));
            }
        }

        return $found;
    }

    /**
     * @param array<string, array<string, list<Use>>> $byPage
     * @return Index
     */
    private function write(int $seq, array $byPage): array
    {
        $index = ['seq' => $seq, 'uses' => self::merged($byPage)];
        SiteFiles::storageBeside($this->content, 'state');
        $this->files->replace($this->file, Json::encode(['seq' => $seq, 'uses' => (object) $index['uses']]));

        return $index;
    }

    /** @return Index|null */
    private function stored(): ?array
    {
        $json = @file_get_contents($this->file);
        try {
            $index = $json === false ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($index) || !is_int($index['seq'] ?? null) || !is_array($index['uses'] ?? null)) {
            return null;
        }
        /** @var Index $index the file only ever holds what write() wrote */
        return $index;
    }
}
