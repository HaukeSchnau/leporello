<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Content\Page;
use Leporello\Media\Library;
use Leporello\Media\Uses;
use Leporello\Schema\Date;
use Leporello\Schema\Site;

/** What an Area's list shows of a Page besides its title and its date (Template::area()). */
final readonly class AreaEntries
{
    public function __construct(private Site $schema, private Library $library) {}

    /**
     * `chosen` holds the options by which a list on the Site can be filtered. `until` is the last date any of its
     * Fields names, with its time if it has one, on a Page that takes place: it is over after that day. `thumbnail` shows its first image.
     *
     * @return array{entry?: \stdClass} `{chosen?, until?, thumbnail?}`, or nothing for a Page of no Area
     */
    public function of(Page $page): array
    {
        $template = $this->schema->template($page->template);
        if ($template === null || !$template->isArea()) {
            return [];
        }
        $filter = $this->schema->filterOf($page->template);
        $chosen = $filter === null ? [] : array_values(array_filter((array) $page->field($filter), is_string(...)));
        $dates = [];
        foreach ($template->looksAhead() ? $template->allFields() : [] as $field) {
            $value = $field instanceof Date ? $page->field($field->name) : null;
            if (is_string($value)) {
                $dates[] = $value;
            }
        }
        $thumbnail = $this->thumbnail($page);

        return ['entry' => (object) (($chosen === [] ? [] : ['chosen' => $chosen])
            + ($dates === [] ? [] : ['until' => max($dates)])
            + ($thumbnail === null ? [] : ['thumbnail' => $thumbnail]))];
    }

    private function thumbnail(Page $page): ?string
    {
        foreach (array_keys(Uses::inPage($page)) as $id) {
            $file = $this->library->get((string) $id);
            if ($file !== null && isset($file->file()['width'])) {
                return $this->library->urls($file->id, $file->file())['thumbnail'];
            }
        }

        return null;
    }
}
