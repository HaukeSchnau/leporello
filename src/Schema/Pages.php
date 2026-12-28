<?php

declare(strict_types=1);

namespace Leporello\Schema;

use Leporello\Content\Ids;

/** Page IDs in the order chosen. Like a link, a reference survives its target going away. */
final class Pages extends Field
{
    /** @var list<string> */
    private array $templates = [];
    private ?int $max = null;

    public function of(string ...$templates): static
    {
        $this->templates = array_values(array_unique($templates));

        return $this;
    }

    public function allows(string $template): bool
    {
        return $this->templates === [] || in_array($template, $this->templates, true);
    }

    public function max(int $max): static
    {
        if ($max < 1) {
            $this->mistake('max() needs a positive number of Pages');
        }
        $this->max = $max;

        return $this;
    }

    protected function type(): string
    {
        return 'pages';
    }

    protected function rules(): array
    {
        return ($this->templates === [] ? [] : ['of' => $this->templates])
            + ($this->max === null ? [] : ['max' => $this->max]);
    }

    protected function ruleProblems(string $path, Site $site): array
    {
        $problems = [];
        foreach (array_diff($this->templates, $site->templateNames()) as $name) {
            $problems[] = ['path' => $path, 'message' => "of() names no such Template: $name"];
        }

        return $problems;
    }

    protected function problemsAt(string $path, mixed $value, Site $site): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            return self::at($path, self::listProblems($value, 'Page IDs'));
        }
        if ($this->max !== null && count($value) > $this->max) {
            return self::at($path, ["takes at most $this->max Pages"]);
        }
        $seen = [];
        foreach ($value as $id) {
            if (!Ids::is('pg', $id)) {
                return self::at($path, ['must hold Page IDs (pg_ and a ULID), got ' . self::show($id)]);
            }
            if (isset($seen[$id])) {
                return self::at($path, ["names $id twice"]);
            }
            $template = $this->templates === [] ? null : $site->chosenTemplate($path, $id);
            if ($template !== null && !$this->allows($template)) {
                return self::at($path, ["$id uses $template, expected " . implode(' or ', $this->templates)]);
            }
            $seen[$id] = true;
        }

        return [];
    }
}
