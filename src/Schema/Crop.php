<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * A shape the Site's design cuts photos to, such as 3:2 on its cards. A template names it, as in
 * `$page->foto->img('20rem', crop: \Site\Crop::Karte)`, the build writes the CSS that cuts, and the panel shows a
 * person each shape beside the photo. So the proportions stand here and nowhere else.
 *
 * @phpstan-type Ratio array{int, int}
 * @phpstan-import-type SchemaProblem from Site
 */
final class Crop
{
    /** Up to where a shape's phone form counts. */
    public const string PHONE = '40rem';

    /** @var array{label: string, ratio: Ratio}|null */
    private ?array $phone = null;

    private function __construct(
        public readonly string $name,
        private readonly string $label,
        private readonly int $width,
        private readonly int $height,
    ) {}

    /** @param int $width the shape's proportions, as in 3, 2 */
    public static function make(string $name, string $label, int $width, int $height): self
    {
        return new self($name, $label, $width, $height);
    }

    /** Another shape in its place on a screen no wider than PHONE, with its own label. */
    public function onPhones(string $label, int $width, int $height): self
    {
        $this->phone = ['label' => $label, 'ratio' => [$width, $height]];

        return $this;
    }

    /** @return list<SchemaProblem> */
    public function schemaProblems(string $path): array
    {
        $ratios = [[$this->width, $this->height], ...($this->phone === null ? [] : [$this->phone['ratio']])];

        return array_filter($ratios, static fn (array $ratio): bool => min($ratio) < 1) === [] ? [] : [['path' => $path, 'message' => 'needs proportions of 1 or more, as in 3, 2']];
    }

    /** The rules that cut an image to the shape. Any selector of the Site's wins over them. */
    public function css(): string
    {
        $rule = fn (int $width, int $height): string => ":where(img[data-crop=\"$this->name\"]) {\n\twidth: 100%;\n\theight: auto;\n\taspect-ratio: $width / $height;\n\tobject-fit: cover;\n}\n";

        return $rule($this->width, $this->height)
            . ($this->phone === null ? '' : '@media (max-width: ' . self::PHONE . ") {\n" . $rule(...$this->phone['ratio']) . "}\n");
    }

    /** @return array{label: string, ratio: Ratio, phone?: array{label: string, ratio: Ratio}} */
    public function toDump(): array
    {
        return ['label' => $this->label, 'ratio' => [$this->width, $this->height]] + ($this->phone === null ? [] : ['phone' => $this->phone]);
    }
}
