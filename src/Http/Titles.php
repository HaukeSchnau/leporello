<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Changes\History;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Media\Library;
use Leporello\Render\UrlTree;
use Leporello\Schema\Site;
use Leporello\SiteFiles;
use Leporello\Users\Access;

/** What the Pages and files that a change mentions are called, those that are deleted too. A file that the person may not use has no name for them. */
final class Titles
{
    /** @var array<string, ?string> */
    private array $known = [];

    public function __construct(private readonly Site $schema, private readonly Pages $pages, private readonly Library $library, private readonly History $history, private readonly ?Access $access) {}

    /** What the panel calls the live Page $id in every list: the start page and the one for wrong addresses go by what they are for. */
    public static function purpose(Pages $pages, string $id): ?string
    {
        return match ($pages->pathOf($id)) {
            'home' => 'Startseite',
            UrlTree::MISSING => 'Hinweis bei falscher Adresse',
            default => null,
        };
    }

    /** What the Site is called: the title of its home Page, without what follows the name there. Brand.tsx reads it the same way. */
    public static function ofSite(SiteFiles $site): ?string
    {
        // Its one file, since a lookup by path reads every Page there is.
        $json = @file_get_contents("$site->content/home/page.json");
        try {
            $title = $json === false ? null : Page::fromJson($json, 'home/page.json')->field('title');
        } catch (ContentError) {
            // The panel opens all the same.
            return null;
        }

        return is_string($title) ? (preg_split('/\s+[–—|·-]\s+/u', $title) ?: [$title])[0] : null;
    }

    public function of(string $record): ?string
    {
        return $this->known[$record] ??= $this->look($record);
    }

    private function look(string $record): ?string
    {
        if (Ids::isMedia($record) && $this->access?->mayUse($record) === false) {
            return null;
        }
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
