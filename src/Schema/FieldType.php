<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * A custom Field type, which a Site declares for data the core types lack: a named value shape,
 * given as JSON Schema in the dump, plus PHP validation for what a shape cannot say. A `Custom`
 * Field holds a value of it.
 */
final class FieldType
{
    /** The core types' names, which a custom type cannot take. */
    private const array CORE = ['text', 'richtext', 'image', 'link', 'date', 'time', 'number', 'select', 'toggle', 'tel', 'email', 'list', 'sections'];

    private ?ValueShape $shape = null;
    private ?\Closure $validate = null;

    private function __construct(
        public readonly string $name,
        private readonly string $label,
    ) {}

    public static function make(string $name, string $label): self
    {
        if (self::isCore($name)) {
            throw new SchemaError("A custom Field type cannot be named $name: that is a core Field type.");
        }

        return new self($name, $label);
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
        $this->shape = ValueShape::of($shape, "the Field type $this->name");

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
