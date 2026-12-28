<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * A custom Field type, which a Site declares for data the core types lack: a named value shape,
 * given as JSON Schema in the dump, plus PHP validation for what a shape cannot say and a render
 * helper that prints a value. A `Custom` Field holds a value of it.
 *
 * @phpstan-import-type SchemaProblem from Site
 */
final class FieldType
{
    /** The core types' names, which a custom type cannot take. */
    private const array CORE = ['text', 'richtext', 'image', 'file', 'link', 'pages', 'date', 'time', 'number', 'select', 'colour', 'toggle', 'tel', 'email', 'list', 'sections'];

    private ?ValueShape $shape = null;
    private ?\Closure $validate = null;
    private ?\Closure $render = null;
    /** @var list<string> */
    private array $mistakes = [];

    private function __construct(
        public readonly string $name,
        private readonly string $label,
    ) {}

    public static function make(string $name, string $label): self
    {
        $type = new self($name, $label);
        if (self::isCore($name)) {
            $type->mistakes[] = 'is the name of a core Field type; choose another name';
        }

        return $type;
    }

    public static function isCore(string $type): bool
    {
        return in_array($type, self::CORE, true);
    }

    /**
     * What a value looks like, as JSON Schema: `type` on every node, `title` and `description`, then
     * `minLength`, `maxLength`, `pattern` and `enum` for strings, `minimum` and `maximum` for numbers
     * and integers, `properties`, `required` and `additionalProperties` for objects, and `items`,
     * `minItems` and `maxItems` for lists.
     *
     * @param array<mixed> $shape
     */
    public function shape(array $shape): self
    {
        try {
            $this->shape = ValueShape::of($shape, "the Field type $this->name");
        } catch (SchemaError $e) {
            $this->mistakes[] = $e->getMessage();
        }

        return $this;
    }

    /**
     * What the shape cannot say, such as an end that comes before the start. The closure gets a
     * value that fits the shape, decoded as in `page.json` (objects as `stdClass`), and returns the
     * problems as messages: `[]` when the value is valid.
     */
    public function validate(\Closure $validate): self
    {
        $this->validate = $validate;

        return $this;
    }

    /**
     * How a value prints on a Page. The closure gets a value that fits the shape and passes
     * validate(), decoded as in `page.json`, and the language of the Page, and returns plain text,
     * which Leporello escapes.
     */
    public function render(\Closure $render): self
    {
        $this->render = $render;

        return $this;
    }

    /** What the render helper makes of a valid $value on a Page in $lang. */
    public function text(mixed $value, string $lang): string
    {
        $render = $this->render ?? throw new SchemaError("The Field type $this->name has no render helper: call render() on it to print its values.");
        $text = $render($value, $lang);

        return is_string($text) ? $text : throw new SchemaError("The render helper of the Field type $this->name must return a string.");
    }

    /** @return list<string> what is wrong with a value that is not `null` */
    public function problems(mixed $value): array
    {
        $problems = $this->valueShape()->problems($value);
        if ($problems !== [] || $this->validate === null) {
            return $problems;
        }
        $messages = ($this->validate)($value);
        if (!is_array($messages) || !array_is_list($messages) || array_filter($messages, is_string(...)) !== $messages) {
            throw new SchemaError("The validation of the Field type $this->name must return a list of messages, [] when the value is valid.");
        }

        /** @var list<string> $messages */
        return $messages;
    }

    /** @return list<SchemaProblem> */
    public function schemaProblems(string $path): array
    {
        $messages = $this->shape === null && $this->mistakes === [] ? ['has no value shape: call shape() on it'] : $this->mistakes;

        return array_map(static fn (string $message) => ['path' => $path, 'message' => $message], $messages);
    }

    /** @return array{label: string, shape: array<string, mixed>} */
    public function toDump(): array
    {
        return ['label' => $this->label, 'shape' => $this->valueShape()->toDump()];
    }

    private function valueShape(): ValueShape
    {
        return $this->shape ?? throw new SchemaError("The Field type $this->name has no value shape: call shape() on it.");
    }
}
