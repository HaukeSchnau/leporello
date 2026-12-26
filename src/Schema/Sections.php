<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** A page body: a stack of Sections, each of a Section type from the Kit that this Field allows. */
final class Sections extends Field
{
    /** @var list<string> */
    private array $allow = [];

    /** The names of the Section types this Field may hold. */
    public function allow(string ...$types): static
    {
        $this->allow = array_values($types);

        return $this;
    }

    protected function type(): string
    {
        return 'sections';
    }

    protected function ruleProblems(string $path, Site $site): array
    {
        if ($this->allow === []) {
            return [['path' => $path, 'message' => 'allows no Section types: call allow() on it']];
        }
        $problems = [];
        foreach ($this->allow as $type) {
            if (!$site->hasSectionType($type)) {
                $problems[] = ['path' => $path, 'message' => "allows the Section type $type, which the Kit does not have"];
            }
        }

        return $problems;
    }

    protected function rules(): array
    {
        return ['allow' => $this->allow];
    }

    protected function problemsAt(string $path, mixed $value, Site $site): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            return self::at($path, self::listProblems($value, 'Sections'));
        }
        [$sections, $problems] = self::byId($value, 'se', 'Section', $path);
        foreach ($sections as $id => $section) {
            $type = $section->type ?? null;
            array_push($problems, ...(in_array($type, $this->allow, true)
                ? $site->sectionType($type)->problems($section, "$path/$id", $site)
                : [['field' => "$path/$id", 'message' => self::show($type) . self::NOT_ALLOWED . " $this->name; allowed: " . implode(', ', $this->allow)]]));
        }

        return $problems;
    }
}
