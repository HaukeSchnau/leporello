<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Ids;
use Leporello\ContentError;

/** Turns stored Field values into what a template prints, and renders the Embeds in rich text. */
final readonly class Values
{
    /**
     * @param array<array-key, array<string, string>> $embeds each Embed the Schema declares by name (PHP turns a numeric name into an int key), with its Field names and types
     * @param string $templates the folder of Embed templates, one `<name>.php` per Embed
     */
    public function __construct(
        private Links $links,
        private array $embeds,
        private string $templates,
    ) {}

    /** @param string $field the value's Field path */
    public function of(string $page, string $field, string $type, mixed $value): Text|RichText|Url|Image
    {
        return match (true) {
            $type === 'text' && ($value === null || is_string($value)) => new Text($page, $field, $value),
            $type === 'richtext' && ($value === null || $value instanceof \stdClass) => new RichText($page, $field, $value, $this),
            $type === 'link' && ($value === null || is_string($value)) => new Url($page, $field, $this->links->href($value)),
            $type === 'image' && ($value === null || is_string($value)) => is_string($value)
                ? new Image($page, $field, $this->links->media($value), $this->links->picture($value))
                : new Image($page, $field, null, null),
            !in_array($type, ['text', 'richtext', 'link', 'image'], true) => throw new \LogicException("Rendering $type Fields is not built yet ($field)."),
            default => throw new ContentError("$page $field: a $type Field cannot hold " . get_debug_type($value) . '.'),
        };
    }

    public function href(mixed $target): ?string
    {
        return $this->links->href($target);
    }

    /**
     * An `embed` node's HTML from its Embed's template. A node whose type the Schema does not
     * declare renders nothing, so stored Content never picks a template file.
     *
     * @param string $field the path of the rich text Field that holds it
     */
    public function embed(mixed $attrs, string $page, string $field): string
    {
        $type = $attrs instanceof \stdClass ? $attrs->type ?? null : null;
        $id = $attrs instanceof \stdClass ? $attrs->id ?? null : null;
        if (!is_string($type) || !isset($this->embeds[$type]) || !Ids::is('em', $id)) {
            return '';
        }
        $file = "$this->templates/$type.php";
        if (!is_file($file)) {
            throw new ContentError("The Embed $type has no site/embeds/$type.php.");
        }
        $fields = $attrs->fields ?? null;

        return Renderer::include($file, [
            'embed' => new (TemplateClasses::embed($type))($this, $page, "$field/$id", $fields instanceof \stdClass ? $fields : new \stdClass(), $this->embeds[$type]),
        ]);
    }
}
