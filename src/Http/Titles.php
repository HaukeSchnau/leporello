<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Changes\History;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Media\Library;
use Leporello\Render\UrlTree;
use Leporello\Schema\Site;

/** What the Pages and files that a change mentions are called, those that are deleted too. */
final class Titles
{
    /** @var array<string, ?string> */
    private array $known = [];

    public function __construct(private readonly Site $schema, private readonly Pages $pages, private readonly Library $library, private readonly History $history) {}

    /** What the panel calls the live Page $id in every list: the start page and the one for wrong addresses go by what they are for. */
    public static function purpose(Pages $pages, string $id): ?string
    {
        return match ($pages->pathOf($id)) {
            'home' => 'Startseite',
            UrlTree::MISSING => 'Hinweis bei falscher Adresse',
            default => null,
        };
    }

    public function of(string $record): ?string
    {
        return $this->known[$record] ??= $this->look($record);
    }

    private function look(string $record): ?string
    {
        $title = match (true) {
            $record === Page::SITE => $this->schema->siteFields()?->label,
            Ids::isMedia($record) => $this->library->get($record)?->field('title'),
            default => $this->pages->pathOf($record) === null ? null : $this->pages->get($record)->field('title'),
        };
        foreach (is_string($title) ? [] : $this->history->set($this->history->deleted()[$record] ?? 0)->changes ?? [] as $change) {
            if ($change->page === $record && $change->before instanceof \stdClass && ($change->before->fields ?? null) instanceof \stdClass) {
                $title = $change->before->fields->title ?? null;
            }
        }

        return is_string($title) ? $title : null;
    }
}
