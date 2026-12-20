<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * One of the fixed background treatments from the Site's palette, set by its six colour roles.
 *
 * @phpstan-import-type SchemaProblem from Site
 */
final class Tone
{
    /** @var array<string, string> role => colour, in role order */
    private array $tokens = [];
    /** @var list<string> */
    private array $mistakes = [];

    private function __construct(
        public readonly string $name,
        private readonly string $label,
    ) {}

    public static function make(string $name, string $label): self
    {
        return new self($name, $label);
    }

    /** Each role as a colour `#rrggbb`. */
    public function tokens(string $bg, string $fg, string $muted, string $accent, string $onAccent, string $line): self
    {
        $tokens = ['bg' => $bg, 'fg' => $fg, 'muted' => $muted, 'accent' => $accent, 'onAccent' => $onAccent, 'line' => $line];
        foreach ($tokens as $role => $colour) {
            if (preg_match('/\A#[0-9a-f]{6}\z/i', $colour) !== 1) {
                $this->mistakes[] = "$role must be a colour as #rrggbb, got $colour";
            }
        }
        $this->tokens = $tokens;

        return $this;
    }

    /** @return list<SchemaProblem> */
    public function schemaProblems(string $path): array
    {
        $messages = $this->tokens === [] ? ['sets no colours: call tokens() on it'] : $this->mistakes;

        return array_map(static fn (string $message) => ['path' => $path, 'message' => $message], $messages);
    }

    /** @return array{label: string, tokens: array<string, string>} */
    public function toDump(): array
    {
        return ['label' => $this->label, 'tokens' => $this->tokens];
    }
}
