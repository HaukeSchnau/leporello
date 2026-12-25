<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Page;
use Leporello\ContentError;

/**
 * `$pages` in a template: the Pages of a Template, for a list such as the upcoming events. It notes
 * which Templates the render listed, so the HTML cache renders the list again when one of their
 * Pages changes.
 */
final class Listing
{
    /** @var array<string, true> */
    private array $listed = [];

    /**
     * @param list<string> $templates the names of the Schema's Templates
     * @param list<array{Page, array<string, string>}> $pages each Page and its URL in each language it exists in, in order
     * @param string $lang the language being rendered
     * @param string $origin what makes those URLs absolute
     * @param \Closure(Page, self): Values $values reads a Page's Fields as part of this render
     */
    public function __construct(
        private readonly array $templates,
        private readonly array $pages,
        private readonly string $lang,
        private readonly string $origin,
        private readonly \Closure $values,
    ) {}

    /**
     * Every listed Page of a Template that exists in the language being rendered, in the order the editors
     * gave them (Pages::inOrder()). As in
     * the menu, drafts and unlisted Pages stay out. A template sorts and filters the list by the Pages'
     * own Fields:
     *
     *     $termine = $pages->of(\Site\TerminPage::class);
     *     usort($termine, static fn ($a, $b) => $a->start->raw() <=> $b->start->raw());
     *
     * @template T of PageView
     * @param class-string<T> $class the typed class of the Template's Pages, such as `\Site\TerminPage::class`
     * @return list<T>
     */
    public function of(string $class): array
    {
        $template = $this->template($class);
        $this->listed[$template] = true;
        $views = [];
        foreach ($this->pages as [$page, $urls]) {
            if ($page->template === $template && $page->status === 'listed' && isset($urls[$this->lang])) {
                $view = ($this->values)($page, $this)->view($urls, $this->origin);
                if ($view instanceof $class) {
                    $views[] = $view;
                }
            }
        }

        return $views;
    }

    private function template(string $class): string
    {
        foreach ($this->templates as $name) {
            if (TemplateClasses::page($name) === $class) {
                return $name;
            }
        }
        throw new ContentError("\$pages->of() takes the class of a Template's Pages, such as \Site\TerminPage::class, not $class.");
    }

    /** @return list<string> the Templates whose Pages the render listed, found or not */
    public function templates(): array
    {
        return array_keys($this->listed);
    }
}
