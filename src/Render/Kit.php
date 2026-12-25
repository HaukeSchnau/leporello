<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Page;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Media\Library;
use Leporello\SiteFiles;

/**
 * The Kit preview: every Section type of the Kit in each of its Variants and each Tone it may have,
 * filled with its sample Content from `site/sections/<type>.sample.json`, for review and for
 * screenshots. Each Section renders through its own template, as on a Page in the source language, at the
 * moment and with the Pages its sample names, so the preview shows the same today and in a year.
 */
final readonly class Kit
{
    /** The Page the samples render on. It is never stored, so it never clashes with a real one. */
    private const string PAGE = 'pg_00000000000000000000000000';

    public function __construct(private SiteFiles $site) {}

    /** The preview page, with the design build's stylesheet and a label above each Section. */
    public function html(): string
    {
        $html = '';
        foreach ($this->sections() as [$label, $section, , $sample]) {
            $label .= $sample?->now === null ? '' : ' · Stand ' . new Date(self::PAGE, '$now', $sample->now, 'de');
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
     * preview that throws. A broken template mostly breaks every Variant and Tone alike. A Section type
     * that reads the clock or lists Pages its sample does not give fails too, since its preview would
     * go stale or show an empty list.
     *
     * @return list<array{string, string, \Throwable}> the Section type, the label that names its Variant and Tone, and what it threw
     */
    public function failures(): array
    {
        $failures = [];
        foreach ($this->sections() as [$label, $section, $type, $sample, $dates, $pages]) {
            if (isset($failures[$type])) {
                continue;
            }
            try {
                (string) $section;
                if ($sample !== null) {
                    self::demandWhatWasRead($sample, $dates, $pages);
                }
            } catch (\Throwable $e) {
                $failures[$type] = [$type, $label, $e];
            }
        }

        return array_values($failures);
    }

    private static function demandWhatWasRead(Sample $sample, Dates $dates, Listing $pages): void
    {
        if ($sample->now === null && $dates->wereRead()) {
            throw new ContentError('reads the clock, so the sample needs $now, the moment it shows the Section at, such as "2027-02-01T09:00"');
        }
        $missing = array_diff($pages->templates(), array_map(static fn (Page $page): string => $page->template, $sample->pages));
        if ($missing !== []) {
            throw new ContentError('lists the Pages of ' . implode(' and ', $missing) . ', so the sample needs some in $pages, each as its page.json holds it');
        }
    }

    /**
     * @return list<array{string, SectionView, string, ?Sample, Dates, Listing}> each Section's label, the Section, its
     *     type, its sample unless the file has a problem, and the clock and the Pages it reads
     */
    private function sections(): array
    {
        $schema = $this->site->schema();
        $dump = Renderer::dump($schema);
        $tones = is_array($dump['tones'] ?? null) ? $dump['tones'] : [];
        $label = static fn (mixed $entry, string $name): string => is_array($entry) && is_string($entry['label'] ?? null) ? $entry['label'] : $name;

        $lang = $schema->sourceLanguage();
        $page = Page::fromDecoded((object) ['format' => 1, 'id' => self::PAGE, 'template' => '', 'status' => 'draft', 'fields' => new \stdClass()], 'the Kit preview');
        $live = UrlTree::of($this->site);
        $links = new Links($live, $lang, Library::of($this->site), new Replacements($this->site));
        $headings = new HeadingIds();
        TemplateClasses::load($this->site->code);

        $kit = [];
        foreach (is_array($dump['sectionTypes'] ?? null) ? $dump['sectionTypes'] : [] as $type => $entry) {
            $type = (string) $type;
            $entry = is_array($entry) ? $entry : [];
            $sample = Sample::of($this->site->code, $type);
            $sample = $sample instanceof Sample ? $sample : null;
            $dates = (new Renderer($this->site))->dates($sample?->now);
            $values = fn (Page $page, Listing $pages): Values => new Values($links, $dump, $schema, $this->site->code, $page, null, $dates, $pages, $headings, site: $live->site);
            // The sample's Pages sit below the one the Section stands on. They have no URL, so a link to one stays on the preview.
            $tree = ['kit' => [$page, []]];
            foreach ($sample->pages ?? [] as $i => $below) {
                $tree["kit/$i"] = [$below, [$lang => '#']];
            }
            $pages = new Listing($schema, $tree, $lang, '', $page->id, $values);
            $variants = is_array($entry['variants'] ?? null) ? $entry['variants'] : [];
            $accepts = array_filter(is_array($entry['tones'] ?? null) ? $entry['tones'] : [], is_string(...));
            // A Section type without Tones of its own may stand on a Page in any.
            $accepts = $accepts === [] ? $schema->toneNames() : $accepts;
            foreach ($variants as $variant => $variantLabel) {
                foreach ($accepts as $tone) {
                    $id = sprintf('se_%026d', count($kit));
                    // A copy, since a heading's ID belongs to its node, and each Section shows it again.
                    $fields = Json::decode(Json::encode($sample->fields ?? new \stdClass()));
                    $section = new (TemplateClasses::section($type))($values($page, $pages), "\$kit/$id", $fields instanceof \stdClass ? $fields : new \stdClass(), Values::fields($entry), $id, $type, (string) $variant, $tone);
                    $kit[] = [implode(' · ', [$label($entry, $type), is_string($variantLabel) ? $variantLabel : (string) $variant, $label($tones[$tone] ?? null, $tone)]), $section, $type, $sample, $dates, $pages];
                }
            }
        }

        return $kit;
    }
}
