<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\Content\Page;
use Leporello\Render\Values;

/**
 * The shapes the Site cuts one photo to where it is used: those of each image Field that holds it, as the Schema
 * says them (Image::crops()). The panel shows a person these and no others.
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
        $shapes = [];
        foreach ($pages as $page) {
            $template = $page->id === Page::SITE ? $this->dump['site'] ?? null : $this->entry('templates', $page->template);
            $shapes = [...$shapes, ...$this->inFields($photo, $template, (object) $page->fields())];
        }

        return array_values(array_unique($shapes));
    }

    /** @return list<string> */
    private function inFields(string $photo, mixed $entry, mixed $values): array
    {
        if (!is_array($entry) || !$values instanceof \stdClass) {
            return [];
        }
        $shapes = [];
        foreach (Values::fields($entry) as $name => $field) {
            $value = $values->{$name} ?? null;
            array_push($shapes, ...match ($field['type'] ?? null) {
                'image' => $value === $photo ? Values::strings($field['crops'] ?? []) : [],
                'list' => $this->inEach($value, fn (\stdClass $item): array => $this->inFields($photo, $field, $item->fields ?? null)),
                'sections' => $this->inEach($value, fn (\stdClass $section): array => $this->inFields($photo, $this->entry('sectionTypes', $section->type ?? null), $section->fields ?? null)),
                'richtext' => $this->inNode($photo, $value),
                default => [],
            });
        }

        return $shapes;
    }

    /** @return list<string> */
    private function inNode(string $photo, mixed $node): array
    {
        if (!$node instanceof \stdClass) {
            return [];
        }
        $attrs = $node->attrs ?? null;
        $own = ($node->type ?? null) === 'embed' && $attrs instanceof \stdClass ? $this->inFields($photo, $this->entry('embeds', $attrs->type ?? null), $attrs->fields ?? null) : [];

        return [...$own, ...$this->inEach($node->content ?? null, fn (\stdClass $child): array => $this->inNode($photo, $child))];
    }

    /**
     * @param \Closure(\stdClass): list<string> $in
     * @return list<string>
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
