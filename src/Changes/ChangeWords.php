<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Json;
use Leporello\Media\MediaFile;
use Leporello\Render\UrlTree;
use Leporello\Schema\Field;
use Leporello\Schema\File;
use Leporello\Schema\Image;
use Leporello\Schema\Items;
use Leporello\Schema\Sections;
use Leporello\Schema\Site;

/**
 * What a published Change set did, in a few German words and by the labels the panel uses: "Titel und Raum
 * geändert", "2 Fotos in „Galerie“ hinzugefügt", "Adresse geändert". They never hold a value, so nothing
 * that `redact` erased can come back in them.
 */
final readonly class ChangeWords
{
    private const array LANGUAGES = ['de' => 'Deutsch', 'en' => 'Englisch', 'fr' => 'Französisch', 'nl' => 'Niederländisch', 'da' => 'Dänisch', 'pl' => 'Polnisch'];

    /** More labels than these are counted. */
    private const int NAMED = 3;

    public function __construct(private Site $schema) {}

    /**
     * What $set did to $record, the Page or media file, a phrase each.
     *
     * @param ?Page $page the Page as it is or was, which says what its Sections are; null when there is none to ask
     * @return non-empty-list<string>
     */
    public function of(ChangeSet $set, string $record, ?Page $page): array
    {
        $own = array_values(array_filter($set->changes, static fn (FieldChange $change): bool => $change->page === $record));
        $whole = array_values(array_filter($own, static fn (FieldChange $change): bool => in_array($change->field, ['$page', '$media'], true)))[0] ?? null;
        $ends = $set->isScheduledRevert();
        if ($whole !== null) {
            return [match (true) {
                $whole->after === null => $ends ? 'wie geplant gelöscht' : 'gelöscht',
                $set->reverts() !== null => 'zurückgeholt',
                $whole->field === '$media' => 'hochgeladen',
                $set->author === 'sync' => 'aus dem Bestand übernommen',
                default => 'neu angelegt',
            }];
        }
        $files = array_values(array_filter($set->changes, static fn (FieldChange $change): bool => $change->page !== $record && MediaChanges::addresses($change)));
        if ($ends || $set->reverts() !== null) {
            $labels = $this->labels($own, $page);

            return [($ends ? 'geplantes Ende: ' : 'rückgängig gemacht: ') . self::listed($labels === [] ? ['Inhalt'] : $labels)];
        }
        $phrases = [...$this->phrases($own, $page), ...self::onFiles($files)];

        return $phrases === [] ? ['geändert'] : $phrases;
    }

    /**
     * @param list<FieldChange> $changes on one record
     * @return list<string>
     */
    private function phrases(array $changes, ?Page $page): array
    {
        $phrases = $changed = [];
        $moves = in_array('$path', array_column($changes, 'field'), true);
        foreach ($changes as $change) {
            $phrase = match (true) {
                // Publish ends the place of a Page that moves, which nobody asked for.
                $change->field === Page::SORT => $moves ? '' : 'Reihenfolge geändert',
                $change->field === Page::STATUS => match (true) {
                    $change->after === 'draft' => 'von der Website genommen',
                    $change->before === 'draft' => 'wieder online gestellt',
                    default => $change->after === 'unlisted' ? 'auf „Nur mit Link“ gestellt' : 'für alle gezeigt',
                },
                $change->field === '$file' => 'Datei ausgetauscht',
                default => $this->sectionPhrase($change, $changes, $page) ?? $this->listPhrase($change, $page),
            };
            if ($phrase === null) {
                $changed[] = $this->label($change, $page);
            } elseif ($phrase !== '') {
                $phrases[] = $phrase;
            }
        }
        $changed = array_values(array_unique($changed));

        return [...($changed === [] ? [] : [self::listed($changed) . ' geändert']), ...array_values(array_unique($phrases))];
    }

    /**
     * A Section that came or went, or the order of them. The order of a Field whose Sections came or went says
     * nothing more: '' leaves it out.
     *
     * @param list<FieldChange> $changes
     */
    private function sectionPhrase(FieldChange $change, array $changes, ?Page $page): ?string
    {
        $segments = explode('/', $change->field);
        if (count($segments) !== 2 || $change->translates($this->schema->sourceLanguage())) {
            return null;
        }
        [$field, $section] = $segments;
        if ($section === '$order') {
            $others = array_filter($changes, static fn (FieldChange $other): bool => count(explode('/', $other->field)) === 2 && str_starts_with($other->field, "$field/se_"));

            return $others === [] ? 'Abschnitte umsortiert' : '';
        }

        return match (true) {
            !Ids::is('se', $section) => null,
            $change->after === null => 'Abschnitt' . self::quoted($this->sectionLabel($change->before)) . ' entfernt',
            $change->before === null => 'Abschnitt' . self::quoted($this->sectionLabel($change->after)) . ' hinzugefügt',
            default => null,
        };
    }

    /** What came into a list or left it, counted, when that is all that happened to it. */
    private function listPhrase(FieldChange $change, ?Page $page): ?string
    {
        $field = $this->field($change, $page);
        if (!$field instanceof Items || $change->translates($this->schema->sourceLanguage())) {
            return null;
        }
        [$before, $after] = [self::items($change->before), self::items($change->after)];
        $kept = array_intersect_key($before, $after);
        // An entry edited on the way is told as a change of the list.
        if (array_filter($kept, static fn (\stdClass $item, string $id): bool => !Json::equal($item, $after[$id]), ARRAY_FILTER_USE_BOTH) !== []) {
            return null;
        }
        $in = self::quoted($field->label);
        $told = [];
        foreach ([[count($after) - count($kept), 'hinzugefügt'], [count($before) - count($kept), 'entfernt']] as [$count, $verb]) {
            if ($count > 0) {
                $told[] = self::counted($count, $field) . " in$in $verb";
            }
        }

        return $told === [] ? "Reihenfolge in$in geändert" : implode(', ', $told);
    }

    private static function counted(int $count, Items $list): string
    {
        $dump = $list->toDump()['fields'] ?? [];
        $names = array_filter(is_array($dump) ? array_column($dump, 'name') : [], is_string(...));
        $fields = array_map(static fn (string $name): ?Field => $list->field($name), $names);
        $has = static fn (string $class): bool => array_filter($fields, static fn (?Field $field): bool => $field instanceof $class) !== [];
        [$one, $many] = match (true) {
            $list->noun() !== null => [$list->noun(), 'Einträge'],
            $has(Image::class) => ['Foto', 'Fotos'],
            $has(File::class) => ['Datei', 'Dateien'],
            default => ['Eintrag', 'Einträge'],
        };

        return $count === 1 ? "1 $one" : "$count $many";
    }

    /** @return array<string, \stdClass> a list's items by ID */
    private static function items(mixed $list): array
    {
        $items = [];
        foreach (is_array($list) ? $list : [] as $item) {
            if ($item instanceof \stdClass && is_string($item->id ?? null)) {
                $items[$item->id] = $item;
            }
        }

        return $items;
    }

    /**
     * @param list<FieldChange> $files changes on the media files that a Page's set changes along with it
     * @return list<string>
     */
    private static function onFiles(array $files): array
    {
        $gone = count(MediaChanges::deletes($files));
        $described = array_filter($files, static fn (FieldChange $change): bool => $change->field !== '$media');

        return [
            ...($described === [] ? [] : ['Bildbeschreibung geändert']),
            ...($gone === 0 ? [] : [$gone === 1 ? '1 Datei gelöscht' : "$gone Dateien gelöscht"]),
        ];
    }

    /**
     * @param list<FieldChange> $changes
     * @return list<string> what each changes, once
     */
    private function labels(array $changes, ?Page $page): array
    {
        $changes = array_filter($changes, static fn (FieldChange $change): bool => !str_ends_with($change->field, '/$order'));

        return array_values(array_unique(array_map(fn (FieldChange $change): string => $this->label($change, $page), $changes)));
    }

    /** What the panel calls the place $change is at, with the Section it lies in and its language when it is a Translation. */
    private function label(FieldChange $change, ?Page $page): string
    {
        $segments = explode('/', $change->field);
        $own = match ($change->field) {
            '$path', UrlTree::SLUG => 'Adresse',
            Page::SORT => 'Reihenfolge',
            Page::STATUS => 'Sichtbarkeit',
            '$file' => 'Datei',
            default => null,
        };
        $section = Ids::is('se', $segments[1] ?? null) ? $this->sectionLabel($this->section($change, $page)) : null;
        $label = $own ?? match (true) {
            count($segments) === 2 && $section !== null => "Abschnitt „{$section}“",
            in_array($segments[2] ?? null, ['$variant', '$tone'], true) => 'Aussehen',
            // An update of the Site may have removed the Field, and someone the Section.
            default => $this->field($change, $page)->label ?? (Ids::is('se', $segments[1] ?? null) ? 'ein früherer Abschnitt' : 'ein früheres Feld'),
        };
        $in = $section === null || count($segments) === 2 ? '' : " in „{$section}“";
        $lang = $change->lang !== null && $change->translates($this->schema->sourceLanguage()) ? ' (' . (self::LANGUAGES[$change->lang] ?? $change->lang) . ')' : '';

        return $label . $in . $lang;
    }

    /** The Field $change addresses: of a media file, of the Page, of a Section or of a list's entry in it. */
    private function field(FieldChange $change, ?Page $page): ?Field
    {
        if (MediaChanges::addresses($change)) {
            return MediaFile::fields()[$change->field] ?? null;
        }
        $segments = explode('/', $change->field);
        $field = ($page === null ? null : $this->schema->template($page->template))?->field($segments[0]);
        $inside = array_slice($segments, 1);
        if ($field instanceof Sections) {
            $section = $this->section($change, $page);
            $type = $section instanceof \stdClass && is_string($section->type ?? null) ? $section->type : '';
            $field = isset($inside[1]) && $this->schema->hasSectionType($type) ? $this->schema->sectionType($type)->field($inside[1]) : null;
            $inside = array_slice($inside, 2);
        }

        return $inside === [] ? $field : ($field instanceof Items && isset($inside[1]) ? $field->field($inside[1]) : null);
    }

    /** The Section a path lies in: as the change itself holds it, or as the Page does. */
    private function section(FieldChange $change, ?Page $page): mixed
    {
        $segments = explode('/', $change->field);
        if (count($segments) === 2) {
            return $change->after ?? $change->before;
        }
        $sections = $page?->field($segments[0]);

        return self::items($sections)[$segments[1] ?? ''] ?? null;
    }

    private function sectionLabel(mixed $section): ?string
    {
        $type = $section instanceof \stdClass && is_string($section->type ?? null) ? $section->type : '';

        return $this->schema->hasSectionType($type) ? $this->schema->sectionType($type)->label : null;
    }

    private static function quoted(?string $label): string
    {
        return $label === null ? '' : " „{$label}“";
    }

    /** @param non-empty-list<string> $labels */
    private static function listed(array $labels): string
    {
        $more = count($labels) - self::NAMED;
        if ($more > 0) {
            return implode(', ', array_slice($labels, 0, self::NAMED)) . " und $more weitere";
        }
        $last = array_pop($labels);

        return $labels === [] ? $last : implode(', ', $labels) . " und $last";
    }
}
