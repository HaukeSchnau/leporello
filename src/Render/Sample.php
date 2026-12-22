<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Page;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Schema\Field;
use Leporello\Schema\SectionType;
use Leporello\Schema\Site;

/**
 * A Section type's sample for the Kit preview, from `site/sections/<type>.sample.json`: a value for each
 * of its Fields, and beside them what its template reads that is not in the Section.
 *
 * - `$now`: the moment the sample shows the Section at, `YYYY-MM-DDTHH:MM` on the Site's wall clock. A
 *   Section type whose template reads the clock needs it, or its sample would go stale as its dates pass.
 * - `$pages`: the Pages its template lists, each as its `page.json` holds it. The preview never lists the
 *   Site's own, so it looks the same on every Site and on every day.
 *
 * @phpstan-import-type Problem from Field
 */
final readonly class Sample
{
    /**
     * @param \stdClass $fields the Section's Field values as stored
     * @param list<Page> $pages
     */
    private function __construct(
        public \stdClass $fields,
        public ?string $now,
        public array $pages,
    ) {}

    /** The sample of the Section type $type, or a problem with its file. */
    public static function of(string $code, string $type): self|string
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
        if (!$sample instanceof \stdClass) {
            return 'must hold a JSON object with a key for each Field';
        }
        $now = $sample->{'$now'} ?? null;
        if ($now !== null && (!is_string($now) || !self::isMoment($now))) {
            return '$now must be a date and time as YYYY-MM-DDTHH:MM';
        }
        $pages = $sample->{'$pages'} ?? [];
        if (!is_array($pages)) {
            return '$pages must be a list of Pages, each as its page.json holds it';
        }
        try {
            $pages = array_map(static fn (mixed $page): Page => Page::fromDecoded($page, 'a Page in $pages'), array_values($pages));
        } catch (ContentError $e) {
            return $e->getMessage();
        }
        unset($sample->{'$now'}, $sample->{'$pages'});

        return new self($sample, $now, $pages);
    }

    /**
     * What is wrong with the sample's values, each at its Field's path. A Field of a Page in `$pages` sits
     * at `$pages/pg_…/<field>`.
     *
     * @return list<Problem>
     */
    public function problems(SectionType $type, Site $schema): array
    {
        $problems = $type->sampleProblems($this->fields, $schema);
        foreach ($this->pages as $page) {
            $at = "\$pages/$page->id";
            $template = $schema->template($page->template);
            $found = $template === null
                ? [['field' => $at, 'message' => "uses the Template $page->template, which the Schema does not declare"]]
                : array_map(static fn (array $problem): array => ['field' => "$at/{$problem['field']}", 'message' => $problem['message']], $template->pageProblems((object) $page->fields(), $schema));
            array_push($problems, ...$found);
        }

        return $problems;
    }

    private static function isMoment(string $text): bool
    {
        $moment = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $text, new \DateTimeZone('UTC'));

        return $moment !== false && $moment->format('Y-m-d\TH:i') === $text;
    }
}
