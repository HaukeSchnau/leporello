<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\Content\Page;
use Leporello\Render\Values;

/**
 * The shapes the Site cuts one photo to where it is used: those of each image Field that holds it, as the Schema
 * says them (Image::crops()). The panel shows a person these and no others. And which photos a Field beside them
 * describes, so that nobody is asked to.
 *
 * A place is an image Field that holds a photo: its ID, what the Field that describes it says, if there is one, and its shapes.
 *
 * @phpstan-type Place array{string, ?string, list<string>}
 */
final readonly class Shapes
{
    /** @param array<mixed> $dump the Schema dump, decoded to arrays */
    public function __construct(private array $dump) {}

    /**
     * @param iterable<Page> $pages those that use the photo
     * @return list<string> the shapes' names, each once
     */
    public function of(string $photo, iterable $pages): array
    {
        $shapes = array_map(static fn (array $place): array => $place[2], $this->places($photo, $pages));

        return array_values(array_unique(array_merge(...$shapes)));
    }

    /**
     * The photos that a Field beside them describes wherever a Page has them (Image::describedBy()).
     *
     * @param array<string, Page> $pages every Page by ID
     * @param array<string, list<array{page: string, field: string, lang?: string}>> $uses where each file is used
     * @return array<string, true> by the photo's ID
     */
    public function described(array $pages, array $uses): array
    {
        $says = static fn (mixed $entry): bool => str_contains((string) json_encode($entry), '"describedBy":');
        $isInside = $says($this->dump['sectionTypes'] ?? null) || $says($this->dump['embeds'] ?? null);
        $may = [];
        foreach ($pages as $page) {
            foreach ($isInside || $says($this->entryOf($page)) ? $this->places(null, [$page]) : [] as [$photo, $by]) {
                $may += $by === null ? [] : [$photo => true];
            }
        }
        foreach (array_keys($may) as $photo) {
            $on = array_intersect_key($pages, array_flip(array_column($uses[$photo] ?? [], 'page')));
            if (array_filter($this->places($photo, $on), static fn (array $place): bool => $place[1] === null || $place[1] === '') !== []) {
                unset($may[$photo]);
            }
        }

        return $may;
    }

    /**
     * The image Fields that hold the photo, or any when it is null.
     *
     * @param iterable<Page> $pages
     * @return list<Place>
     */
    private function places(?string $photo, iterable $pages): array
    {
        $places = [];
        foreach ($pages as $page) {
            array_push($places, ...$this->inFields($photo, $this->entryOf($page), (object) $page->fields()));
        }

        return $places;
    }

    private function entryOf(Page $page): mixed
    {
        return $page->id === Page::SITE ? $this->dump['site'] ?? null : $this->entry('templates', $page->template);
    }

    /** @return list<Place> */
    private function inFields(?string $photo, mixed $entry, mixed $values): array
    {
        if (!is_array($entry) || !$values instanceof \stdClass) {
            return [];
        }
        $places = [];
        foreach (Values::fields($entry) as $name => $field) {
            $value = $values->{$name} ?? null;
            array_push($places, ...match ($field['type'] ?? null) {
                'image' => is_string($value) && ($photo === null || $value === $photo) ? [[$value, self::says($field, $values), Values::strings($field['crops'] ?? [])]] : [],
                'list' => $this->inEach($value, fn (\stdClass $item): array => $this->inFields($photo, $field, $item->fields ?? null)),
                'sections' => $this->inEach($value, fn (\stdClass $section): array => $this->inFields($photo, $this->entry('sectionTypes', $section->type ?? null), $section->fields ?? null)),
                'richtext' => $this->inNode($photo, $value),
                default => [],
            });
        }

        return $places;
    }

    /**
     * What the Field that describes an image says, '' when it says nothing, and null when there is none.
     *
     * @param array<mixed> $field
     */
    private static function says(array $field, \stdClass $values): ?string
    {
        $by = $field['describedBy'] ?? null;
        $says = is_string($by) ? $values->{$by} ?? '' : null;

        return is_string($says) ? $says : null;
    }

    /** @return list<Place> */
    private function inNode(?string $photo, mixed $node): array
    {
        if (!$node instanceof \stdClass) {
            return [];
        }
        $attrs = $node->attrs ?? null;
        $own = ($node->type ?? null) === 'embed' && $attrs instanceof \stdClass ? $this->inFields($photo, $this->entry('embeds', $attrs->type ?? null), $attrs->fields ?? null) : [];

        return [...$own, ...$this->inEach($node->content ?? null, fn (\stdClass $child): array => $this->inNode($photo, $child))];
    }

    /**
     * @param \Closure(\stdClass): list<Place> $in
     * @return list<Place>
     */
    private function inEach(mixed $values, \Closure $in): array
    {
        return array_merge(...array_map($in, array_values(array_filter(is_array($values) ? $values : [], static fn (mixed $value): bool => $value instanceof \stdClass))));
    }

    private function entry(string $kind, mixed $name): mixed
    {
        $entries = $this->dump[$kind] ?? null;

        return is_array($entries) && is_string($name) ? $entries[$name] ?? null : null;
    }
}
