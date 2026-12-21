<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Page;
use Leporello\Json;
use Leporello\Media\Library;
use Leporello\SiteFiles;

/**
 * The Kit preview: every Section type of the Kit in each of its Variants and each Tone it accepts,
 * filled with its sample Content from `site/sections/<type>.sample.json`, for review and for
 * screenshots. Each Section renders through its own template, as on a Page in the source language.
 */
final readonly class Kit
{
    /** The Page the samples render on. It is never stored, so it never clashes with a real one. */
    private const string PAGE = 'pg_00000000000000000000000000';

    public function __construct(private SiteFiles $site) {}

    /**
     * The sample Content of the Section type $type, its Field values as stored, or why it has none.
     *
     * @return \stdClass|string the values, or a problem with the file
     */
    public static function sample(string $code, string $type): \stdClass|string
    {
        $json = @file_get_contents("$code/site/sections/$type.sample.json");
        if ($json === false) {
            return "is missing; it holds the Fields of a $type Section for the Kit preview";
        }
        try {
            $sample = Json::decode($json);
        } catch (\JsonException $e) {
            return "is not valid JSON: {$e->getMessage()}";
        }

        return $sample instanceof \stdClass ? $sample : 'must hold a JSON object with a key for each Field';
    }

    /** The preview page, with the design build's stylesheet and a label above each Section. */
    public function html(): string
    {
        $html = '';
        foreach ($this->sections() as [$label, $section]) {
            $html .= '<p class="kit-label">' . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . "</p>\n$section\n";
        }

        return "<!doctype html>\n<html lang=\"{$this->site->schema()->sourceLanguage()}\">\n<head>\n<meta charset=\"utf-8\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n<meta name=\"robots\" content=\"noindex\">\n"
            . "<title>Kit</title>\n" . Renderer::stylesheet($this->site)
            . "<style>.kit-label{margin:0;padding:.5rem 1rem;border-top:1px solid;font:600 .8125rem/1.4 system-ui,sans-serif}</style>\n"
            . "</head>\n<body>\n$html</body>\n</html>\n";
    }

    /**
     * `check`'s smoke test of the samples: for each Section type, the first of its Sections in the
     * preview that throws. A broken template mostly breaks every Variant and Tone alike.
     *
     * @return list<array{string, string, \Throwable}> the Section type, the label that names its Variant and Tone, and what it threw
     */
    public function failures(): array
    {
        $failures = [];
        foreach ($this->sections() as [$label, $section, $type]) {
            if (isset($failures[$type])) {
                continue;
            }
            try {
                (string) $section;
            } catch (\Throwable $e) {
                $failures[$type] = [$type, $label, $e];
            }
        }

        return array_values($failures);
    }

    /** @return list<array{string, SectionView, string}> each Section's label, the Section and its type */
    private function sections(): array
    {
        $dump = json_decode(Json::encode($this->site->schema()->toDump()), true, flags: JSON_THROW_ON_ERROR);
        $dump = is_array($dump) ? $dump : [];
        $source = is_string($dump['sourceLanguage'] ?? null) ? $dump['sourceLanguage'] : '';
        $tones = is_array($dump['tones'] ?? null) ? $dump['tones'] : [];
        $label = static fn (mixed $entry, string $name): string => is_array($entry) && is_string($entry['label'] ?? null) ? $entry['label'] : $name;

        $page = Page::fromDecoded((object) ['format' => 1, 'id' => self::PAGE, 'template' => '', 'status' => 'draft', 'fields' => new \stdClass()], 'the Kit preview');
        $values = new Values(new Links(UrlTree::of($this->site), $source, Library::of($this->site)), $dump, $this->site->code, $page, null, (new Renderer($this->site))->dates());
        TemplateClasses::load($this->site->code);

        $kit = [];
        foreach (is_array($dump['sectionTypes'] ?? null) ? $dump['sectionTypes'] : [] as $type => $entry) {
            $type = (string) $type;
            $entry = is_array($entry) ? $entry : [];
            $sample = self::sample($this->site->code, $type);
            $variants = is_array($entry['variants'] ?? null) ? $entry['variants'] : [];
            $accepts = array_filter(is_array($entry['tones'] ?? null) ? $entry['tones'] : [], is_string(...));
            foreach ($variants as $variant => $variantLabel) {
                foreach ($accepts as $tone) {
                    $id = sprintf('se_%026d', count($kit));
                    $section = new (TemplateClasses::section($type))($values, "\$kit/$id", is_string($sample) ? new \stdClass() : $sample, Values::fields($entry), $id, $type, (string) $variant, $tone);
                    $kit[] = [implode(' · ', [$label($entry, $type), is_string($variantLabel) ? $variantLabel : (string) $variant, $label($tones[$tone] ?? null, $tone)]), $section, $type];
                }
            }
        }

        return $kit;
    }
}
