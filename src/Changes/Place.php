<?php

declare(strict_types=1);

namespace Leporello\Changes;

/**
 * Where on a Page something is, as a person would point at it: the Field, the entry or Embed it is about, and the
 * Section around them. "Telefon bei „Anna Möwe“", "Überschrift im Abschnitt „Unser Team“".
 */
final readonly class Place
{
    /**
     * @param list<string> $entries the entries around the Field, the innermost first
     * @param ?string $section the name of the Section around all of it
     * @param bool $isNamed whether the Section says that name itself, rather than being one of its type
     */
    public function __construct(public string $label, private array $entries = [], private ?string $section = null, private bool $isNamed = false, private string $lang = '') {}

    public function said(): string
    {
        return $this->label . $this->lang . $this->around(' bei ');
    }

    /** What came into the list that stands here, or left it: in the entry that holds the list, or else by the list's own label. */
    public function list(): string
    {
        $section = $this->isNamed ? $this->around('') : '';

        return $this->entries === [] ? ' in ' . TextWords::quoted($this->label) . $this->lang . $section : $this->lang . $this->around(' in ');
    }

    /** Another Field where this one is. */
    public function of(string $label): self
    {
        return new self($label, $this->entries, $this->section, $this->isNamed, $this->lang);
    }

    /** The Field $label of the entry or Embed $name that this one holds. */
    public function inside(string $label, string $name): self
    {
        return new self($label, [$name, ...$this->entries], $this->isNamed ? $this->section : null, $this->isNamed, $this->lang);
    }

    /** The same place in another language of the Site. */
    public function inLanguage(string $lang): self
    {
        return new self($this->label, $this->entries, $this->section, $this->isNamed, " auf $lang");
    }

    /** A place in a text, by the heading above it: with that, nobody needs the name of the Section. */
    public function under(string $heading): string
    {
        return 'Unter ' . TextWords::quoted($heading, 40) . $this->lang . (new self('', $this->entries))->around(' bei ');
    }

    private function around(string $first): string
    {
        $said = '';
        foreach ($this->entries as $i => $name) {
            $said .= ($i === 0 ? $first : ' in ') . $name;
        }

        return $said . ($this->section === null || ($this->entries !== [] && !$this->isNamed) ? '' : ' im Abschnitt ' . TextWords::quoted($this->section));
    }
}
