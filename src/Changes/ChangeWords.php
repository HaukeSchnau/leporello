<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Json;
use Leporello\Media\Focus;
use Leporello\Media\MediaFile;
use Leporello\Render\UrlTree;
use Leporello\Schema\Colour;
use Leporello\Schema\Custom;
use Leporello\Schema\Email;
use Leporello\Schema\Embed;
use Leporello\Schema\Field;
use Leporello\Schema\Image;
use Leporello\Schema\Items;
use Leporello\Schema\Pages;
use Leporello\Schema\RichText;
use Leporello\Schema\Sections;
use Leporello\Schema\SectionType;
use Leporello\Schema\Select;
use Leporello\Schema\Site;
use Leporello\Schema\Tel;
use Leporello\Schema\Text;
use Leporello\Schema\Toggle;

/**
 * What a Change set does, a line for each change: where, as a person sees it on the Page, and the change itself.
 * "Telefon bei „Anna Möwe“: „04651 1“ statt „04651 2“", "Im Menü zeigen: aus". The history, the start page, the
 * question before undoing and a colleague's draft all say it in these words.
 *
 * The lines quote values, so they are made from the log each time and stored nowhere: what `redact` erased is in none.
 */
final readonly class ChangeWords
{
    private const array LANGUAGES = ['de' => 'Deutsch', 'en' => 'Englisch', 'fr' => 'Französisch', 'nl' => 'Niederländisch', 'da' => 'Dänisch', 'pl' => 'Polnisch'];

    /** More entries than these that came into a list or left it are counted. */
    private const int NAMED = 3;

    private Names $names;

    /**
     * @param \Closure(string): ?string $titleOf the title of the Page or file with an ID, null when nothing says it
     * @param ?\Closure(ChangeSet): bool $bringsBack whether a set in the log undoes one that undid another
     */
    public function __construct(private Site $schema, private \Closure $titleOf, private ?\Closure $bringsBack = null)
    {
        $this->names = new Names($schema, $titleOf);
    }

    /**
     * What $set did to $record, the Page or media file, or would do while it is pending.
     *
     * @param ?Page $page the Page as it is or was, which says what its Sections are; null when there is none to ask
     * @param ?\Closure(): ?Page $then the Page as $set left it, asked only for what $page has no more
     * @return non-empty-list<string>
     */
    public function of(ChangeSet $set, string $record, ?Page $page, ?\Closure $then = null): array
    {
        $own = array_values(array_filter($set->changes, static fn (FieldChange $change): bool => $change->page === $record));
        $whole = array_values(array_filter($own, static fn (FieldChange $change): bool => in_array($change->field, ['$page', '$media'], true)))[0] ?? null;
        [$onFiles, $said] = [[], []];
        foreach ($set->changes as $change) {
            $lines = $change->page !== $record && MediaChanges::addresses($change) ? $this->onFile($change) : [];
            array_push($onFiles, ...$lines);
            array_push($said, ...($change->field === '$media' ? [] : $lines));
        }
        if ($whole !== null) {
            // What the set says about a file besides happens with it, such as the description of a new Page's photo. That files come and go with a Page is said by the Page.
            return [match (true) {
                $whole->after === null => $set->isScheduledRevert() ? 'Wie geplant gelöscht' : ($set->appliedAt === null ? 'Soll gelöscht werden' : 'Gelöscht'),
                $set->reverts() !== null => 'Zurückgeholt',
                $whole->field === '$media' => 'Hochgeladen',
                $set->author === 'sync' => 'Neu eingespielt',
                default => $set->appliedAt === null ? 'Neu, noch nie online' : 'Neu angelegt',
            }, ...array_values(array_unique($said))];
        }
        $lines = [];
        $moves = in_array('$path', array_column($own, 'field'), true);
        // A list has room for one line, and another file or a Page that went offline matters more than its title.
        usort($own, static fn (FieldChange $a, FieldChange $b): int => self::weight($a) <=> self::weight($b));
        foreach ($own as $change) {
            // Publish ends the place of a Page that moves, which nobody asked for.
            array_push($lines, ...($change->field === Page::SORT && $moves ? [] : $this->change($change, $own, [static fn (): ?Page => $page, $then ?? static fn (): ?Page => null])));
        }
        array_push($lines, ...$onFiles);
        $waits = static fn (string $line): string => $line === 'Datei ausgetauscht' ? 'Neue Fassung der Datei' : $line;
        $lines = array_values(array_unique($set->appliedAt === null ? array_map($waits, $lines) : $lines));
        $undone = match (true) {
            $set->isScheduledRevert() => 'Geplantes Ende',
            $set->reverts() !== null => $this->bringsBack !== null && ($this->bringsBack)($set) ? 'Wieder veröffentlicht' : 'Veröffentlichung zurückgenommen',
            default => null,
        };
        if ($undone !== null) {
            // On one line with the first change, since a list has room for only one.
            return [$lines === [] ? $undone : "$undone. $lines[0]", ...array_slice($lines, 1)];
        }

        return $lines ?: ['Geändert'];
    }

    private static function weight(FieldChange $change): int
    {
        return match ($change->field) {
            '$file' => 0,
            Page::STATUS => 1,
            default => 2,
        };
    }

    /**
     * What $set would change online if it went there now: what a question before that has to say. A set that undoes
     * another says here what is there afterwards, not that it undoes.
     *
     * @param ?Page $page the Page as it is online
     * @param \Closure(): ?Page $then the Page as $set would leave it
     * @return list<string> none when it holds no change
     */
    public function would(ChangeSet $set, string $record, ?Page $page, \Closure $then): array
    {
        return $set->changes === [] ? [] : $this->of(ChangeSet::editing('cs_' . substr($set->id, 3), $set->format, $set->author, '', 0, $set->changes), $record, $page, $then);
    }

    /**
     * What is other in $to than in $from, a Page or a file at another time. Its address, its place and who sees it are left out.
     *
     * @return list<string>
     */
    public function between(Page|MediaFile $from, Page|MediaFile $to): array
    {
        if ($from instanceof MediaFile || $to instanceof MediaFile) {
            $before = $from instanceof MediaFile ? $from : null;
            $after = $to instanceof MediaFile ? $to : null;
            $changes = [new FieldChange($to->id, '$file', null, $before?->file()['name'], $after?->file()['name'])];
            foreach ([...array_keys(MediaFile::fields()), Focus::NAME] as $name) {
                $changes[] = new FieldChange($to->id, $name, null, $before?->field($name), $after?->field($name));
            }
            [$was, $is] = [$before?->translations() ?? [], $after?->translations() ?? []];
        } else {
            $changes = [];
            foreach ($from->fields() + $to->fields() as $name => $_) {
                array_push($changes, ...$this->fieldBetween($to->id, (string) $name, $from->field((string) $name), $to->field((string) $name)));
            }
            [$was, $is] = [$from->translations(), $to->translations()];
        }
        foreach ($was + $is as $lang => $_) {
            [$old, $new] = [(array) ($was[$lang] ?? []), (array) ($is[$lang] ?? [])];
            foreach ($old + $new as $path => $_) {
                $changes[] = new FieldChange($to->id, (string) $path, (string) $lang, $old[$path] ?? null, $new[$path] ?? null);
            }
        }
        $changes = array_values(array_filter($changes, static fn (FieldChange $change): bool => !Json::equal($change->before, $change->after) && $change->field !== UrlTree::SLUG));
        $pages = array_map(static fn (Page|MediaFile $record): \Closure => static fn (): ?Page => $record instanceof Page ? $record : null, [$to, $from]);

        return array_values(array_unique(array_merge(...array_map(fn (FieldChange $change): array => $this->change($change, $changes, $pages), $changes))));
    }

    /** @return list<FieldChange> */
    private function fieldBetween(string $page, string $name, mixed $from, mixed $to): array
    {
        [$old, $new] = [self::items($from), self::items($to)];
        if (array_filter([...array_keys($old), ...array_keys($new)], static fn (string $id): bool => !Ids::is('se', $id)) !== [] || $old + $new === []) {
            return [new FieldChange($page, $name, null, $from, $to)];
        }
        $changes = [];
        foreach ($old + $new as $id => $_) {
            $changes[] = new FieldChange($page, "$name/$id", null, $old[$id] ?? null, $new[$id] ?? null);
        }

        return [...$changes, new FieldChange($page, "$name/\$order", null, array_keys($old), array_keys($new))];
    }

    /**
     * @param list<FieldChange> $all every change on the record
     * @param list<\Closure(): ?Page> $pages where to look for the Sections and entries a path names
     * @return list<string>
     */
    private function change(FieldChange $change, array $all, array $pages): array
    {
        $language = $change->lang !== null && $change->translates($this->schema->sourceLanguage()) ? (self::LANGUAGES[$change->lang] ?? $change->lang) : null;
        [$before, $after] = $language === null ? [$change->before, $change->after] : [self::translated($change->before), self::translated($change->after)];
        $in = static fn (Place $place): Place => $language === null ? $place : $place->inLanguage($language);
        $own = match ($change->field) {
            '$path' => ['Adresse: ' . self::address($after) . ' statt ' . self::address($before)],
            UrlTree::SLUG => $this->value(Text::make('slug', 'Adresse'), $in(new Place('Adresse')), $before, $after),
            Page::SORT => ['An eine andere Stelle geschoben'],
            Page::STATUS => [match (true) {
                $after === 'draft' => $before === 'draft' ? 'Nicht online' : 'Von der Website genommen',
                $before === 'draft' => 'Wieder online gestellt',
                default => $after === 'unlisted' ? 'Nur noch mit Link zu finden' : 'Auf der Website für alle zu finden',
            }],
            '$file' => ['Datei ausgetauscht'],
            Focus::NAME => [Focus::isWhole($after) ? 'Foto überall ganz zu sehen' : 'Ausschnitt des Fotos neu gewählt'],
            default => null,
        };
        if ($own !== null) {
            return $own;
        }
        if (MediaChanges::addresses($change)) {
            $field = MediaFile::fields()[$change->field] ?? null;

            return $field === null ? [] : $this->value($field, $in(new Place($field->label)), $before, $after);
        }
        $segments = explode('/', $change->field);
        if (count($segments) === 2 && $segments[1] === '$order') {
            return $this->order($change, $all, $pages);
        }
        if (count($segments) === 2 && $language === null && Ids::is('se', $segments[1])) {
            return $this->section($change->before, $change->after);
        }
        [$field, $place] = $this->at($segments, $pages);
        if ($field === null) {
            return $this->gone($in($place), $before, $after);
        }
        if ($language !== null && $change->before !== null && Json::equal($before, $after)) {
            return [$in($place)->said() . ': passt weiterhin'];
        }

        return $this->value($field, $in($place), $before, $after);
    }

    /**
     * The Field at a path and where that is: on the Page, in a Section, or in an entry of a list, which Translations address.
     *
     * @param list<string> $segments
     * @param list<\Closure(): ?Page> $pages
     * @return array{?Field, Place} no Field when an update of the Site removed it, or nobody knows what it lay in
     */
    private function at(array $segments, array $pages): array
    {
        $name = array_shift($segments) ?? '';
        $field = null;
        $value = null;
        foreach ($pages as $page) {
            $page = $page();
            $field = ($page === null ? null : $this->schema->template($page->template))?->field($name);
            $value = $page?->field($name);
            if ($field !== null && ($segments === [] || isset(self::items($value)[$segments[0]]))) {
                break;
            }
        }
        $place = new Place($field->label ?? 'Ein früheres Feld');
        if ($field instanceof Sections) {
            $section = self::items($value)[array_shift($segments) ?? ''] ?? null;
            $type = $section instanceof \stdClass ? $this->typeOf($section) : null;
            $part = array_shift($segments) ?? '';
            if ($section === null || $type === null) {
                return [null, new Place('Ein früherer Abschnitt')];
            }
            if ($part === '$variant' || $part === '$tone') {
                return [$this->look($part, $type), $this->inSection(new Place($part === '$variant' ? 'Darstellung' : 'Hintergrund'), $section, $type, '')];
            }
            $field = $type->field($part);
            $place = $this->inSection(new Place($field->label ?? 'Ein früheres Feld'), $section, $type, $part);
            $value = ($section->fields ?? null) instanceof \stdClass ? $section->fields->{$part} ?? null : null;
        }
        while ($segments !== [] && $field instanceof Items) {
            $entry = self::items($value)[array_shift($segments)] ?? null;
            $part = array_shift($segments) ?? '';
            $list = $field;
            $field = $list->field($part);
            $values = $entry instanceof \stdClass && ($entry->fields ?? null) instanceof \stdClass ? $entry->fields : new \stdClass();
            $place = $this->inEntry($place->of($list->label), $list->allFields(), $values, $part, $field->label ?? 'Ein früheres Feld');
            $value = $values->{$part} ?? null;
        }

        return [$segments === [] ? $field : null, $place];
    }

    /** The Variant or the Tone of a Section as a Field with its options. */
    private function look(string $part, SectionType $type): Select
    {
        $options = [];
        if ($part === '$variant') {
            $variants = $type->toDump()['variants'] ?? [];
            foreach (is_array($variants) ? $variants : [] as $name => $label) {
                $options[(string) $name] = is_string($label) ? $label : (string) $name;
            }
        } else {
            foreach ($this->schema->toneNames() as $tone) {
                $options[$tone] = $this->schema->tone($tone)->label;
            }
        }

        return Select::make('look', '')->options(...$options);
    }

    /** $place in a Section, which goes by its type where $part, the Field that changed, is what names it. */
    private function inSection(Place $place, \stdClass $section, SectionType $type, string $part): Place
    {
        [$field, $name] = $this->names->ofSection($section) ?? [null, $type->label];
        $name = $field === $part ? $type->label : $name;

        // "Text im Abschnitt „Text“" says nothing twice.
        return new Place($place->label, [], $name === $place->label ? null : $name, $name !== $type->label);
    }

    /**
     * The Field $label of an entry with $values, whose name is what a person finds it by. Where $part, the Field that
     * changed, is that name itself, the list has to do.
     *
     * @param list<Field> $fields
     */
    private function inEntry(Place $list, array $fields, \stdClass $values, string $part, string $label): Place
    {
        $named = $this->names->ofEntry($fields, $values);

        return $named === null || $named[0] === $part ? new Place($label . $list->list()) : $list->inside($label, TextWords::quoted($named[1]));
    }

    private function typeOf(\stdClass $section): ?SectionType
    {
        $type = $section->type ?? null;

        return is_string($type) && $this->schema->hasSectionType($type) ? $this->schema->sectionType($type) : null;
    }

    /** @return list<string> a Section that came, went or changed as a whole */
    private function section(mixed $before, mixed $after): array
    {
        $section = $after ?? $before;
        $type = $section instanceof \stdClass ? $this->typeOf($section) : null;
        if (!$section instanceof \stdClass || $type === null) {
            return ['Ein früherer Abschnitt ' . ($before === null ? 'hinzugefügt' : ($after === null ? 'entfernt' : 'geändert'))];
        }
        $name = 'Abschnitt ' . TextWords::quoted($this->names->ofSection($section)[1] ?? $type->label);
        if (!$before instanceof \stdClass || !$after instanceof \stdClass) {
            return ["$name " . ($before === null ? 'hinzugefügt' : 'entfernt')];
        }
        $lines = ($before->hidden ?? false) === ($after->hidden ?? false) ? [] : ["$name " . (($after->hidden ?? false) === true ? 'ausgeblendet' : 'wieder eingeblendet')];
        foreach (['$variant' => 'variant', '$tone' => 'tone'] as $part => $key) {
            array_push($lines, ...$this->value($this->look($part, $type), $this->inSection(new Place($part === '$variant' ? 'Darstellung' : 'Hintergrund'), $section, $type, ''), $before->{$key} ?? null, $after->{$key} ?? null));
        }
        foreach ($type->allFields() as $field) {
            array_push($lines, ...$this->value($field, $this->inSection(new Place($field->label), $section, $type, $field->name), self::values($before)->{$field->name} ?? null, self::values($after)->{$field->name} ?? null));
        }

        return $lines;
    }

    /**
     * Which Sections moved. One that came or went says so itself.
     *
     * @param list<FieldChange> $all
     * @param list<\Closure(): ?Page> $pages
     * @return list<string>
     */
    private function order(FieldChange $change, array $all, array $pages): array
    {
        $field = substr($change->field, 0, -strlen('/$order'));
        $moved = self::moved(self::strings($change->before), self::strings($change->after));
        if ($moved === []) {
            // Its `before` lacks the Sections that came with it, and those say so themselves.
            $others = array_filter($all, static fn (FieldChange $other): bool => $other !== $change && str_starts_with($other->field, "$field/se_") && count(explode('/', $other->field)) === 2);

            return $others === [] ? ['Reihenfolge der Abschnitte geändert'] : [];
        }
        if (count($moved) > self::NAMED) {
            return ['Reihenfolge der Abschnitte geändert'];
        }
        $names = [];
        foreach ($moved as $id) {
            foreach ($pages as $page) {
                $section = self::items($page()?->field($field))[$id] ?? null;
                if ($section !== null) {
                    $names[] = TextWords::quoted($this->names->ofSection($section)[1] ?? $this->typeOf($section)->label ?? 'ohne Namen');
                    break;
                }
            }
        }

        return $names === [] ? ['Reihenfolge der Abschnitte geändert'] : [(count($names) === 1 ? 'Abschnitt ' : 'Abschnitte ') . self::listed($names) . ' verschoben'];
    }

    /**
     * The fewest of what both rows hold that moved on the way from one to the other.
     *
     * @param list<string> $before
     * @param list<string> $after
     * @return list<string>
     */
    private static function moved(array $before, array $after): array
    {
        $was = array_values(array_intersect($before, $after));
        $is = array_values(array_intersect($after, $before));
        $stays = $is;
        foreach (TextWords::hunks($was, $is, 1) as [, , $start, $end]) {
            for ($i = $start; $i < $end; $i++) {
                unset($stays[$i]);
            }
        }

        return array_values(array_diff($is, $stays));
    }

    /** @return list<string> a value nobody can say more about than what it holds, as its Field is gone */
    private function gone(Place $place, mixed $before, mixed $after): array
    {
        $said = static fn (mixed $value): ?string => is_string($value) && !Ids::is('it', $value) ? TextWords::quoted($value) : (RichTextWords::of($value)->opening() === null ? null : TextWords::quoted(RichTextWords::of($value)->opening()));

        return [$this->turned($place, $said($before), $said($after), $before === null, $after === null) ?? $place->said() . ' geändert'];
    }

    /** @return list<string> */
    private function value(Field $field, Place $place, mixed $before, mixed $after): array
    {
        if (Json::equal($before, $after)) {
            return [];
        }
        if ($field instanceof Items) {
            return $this->list($field, $place, $before, $after);
        }
        if ($field instanceof RichText && $before !== null && $after !== null) {
            return $this->richText($place, $before, $after);
        }
        if ($field instanceof Toggle) {
            return [$place->said() . ': ' . ($after === true ? 'an' : 'aus')];
        }
        if (($field instanceof Select || $field instanceof Pages) && is_array($before ?? []) && is_array($after ?? [])) {
            return $this->choices($field, $place, $before ?? [], $after ?? []);
        }
        if (($field instanceof Text || $field instanceof Tel || $field instanceof Email) && is_string($before) && is_string($after)) {
            return self::texts($place, $before, $after);
        }
        if ($field instanceof Custom) {
            return $this->custom($field, $place, $before, $after);
        }
        [$was, $is] = [$before === null ? null : $this->names->said($field, $before), $after === null ? null : $this->names->said($field, $after)];
        if ($was === $is) {
            // Two photos of one name, for one.
            return [$place->said() . ': ' . ($field instanceof Image ? "ein anderes Foto mit dem Titel $is" : 'geändert')];
        }

        return [$this->turned($place, $was, $is, $before === null, $after === null) ?? $place->said() . ' geändert'];
    }

    /** One value for another in a line, or null when one of them has no words. */
    private function turned(Place $place, ?string $was, ?string $is, bool $wasEmpty, bool $isEmpty): ?string
    {
        return match (true) {
            $wasEmpty && $is !== null => $place->said() . ": $is, vorher leer",
            $isEmpty && $was !== null => $place->said() . ": jetzt leer, vorher $was",
            $was !== null && $is !== null => $place->said() . ": $is statt $was",
            default => null,
        };
    }

    /** @return list<string> */
    private static function texts(Place $place, string $before, string $after): array
    {
        return array_map(static fn (string $words): string => $place->said() . ": $words", TextWords::changed($before, $after));
    }

    /** @return list<string> what was chosen and what no longer is */
    private function choices(Select|Pages $field, Place $place, mixed $before, mixed $after): array
    {
        [$was, $is] = [self::strings($before), self::strings($after)];
        $say = fn (array $values): string => (string) $this->names->said($field, array_values($values));
        [$came, $went] = [array_diff($is, $was), array_diff($was, $is)];
        $parts = [...($came === [] ? [] : [$say($came) . ' dazu']), ...($went === [] ? [] : [$say($went) . ' weg'])];

        return [$place->said() . ': ' . ($parts === [] ? 'andere Reihenfolge' : implode(', ', $parts))];
    }

    /** @return list<string> a value of the Site's own Field type: as it prints, or part by part */
    private function custom(Custom $field, Place $place, mixed $before, mixed $after): array
    {
        $name = $field->toDump()['type'];
        $type = $this->schema->fieldType(is_string($name) ? $name : '');
        $printed = function (mixed $value) use ($type): ?string {
            try {
                return $value === null ? null : $type->text($value, $this->schema->sourceLanguage());
            } catch (\Throwable) {
                // The type has no words for it, or the value is from before its rules.
                return null;
            }
        };
        [$was, $is] = [$printed($before), $printed($after)];
        if ($was !== null && $is !== null && $was !== $is) {
            return self::texts($place, $was, $is);
        }
        if (($was ?? '') !== '' xor ($is ?? '') !== '') {
            $turned = $this->turned($place, $was === null ? null : TextWords::quoted($was), $is === null ? null : TextWords::quoted($is), $before === null, $after === null);
            if ($turned !== null) {
                return [$turned];
            }
        }
        $parts = self::parts($type->toDump()['shape'], $before, $after, []);

        return $parts === [] ? [$place->said() . ' geändert'] : array_map(static fn (string $part): string => $place->said() . ", $part", $parts);
    }

    /**
     * @param array<mixed> $shape the JSON Schema of the value
     * @param list<string> $at the names of the parts around it
     * @return list<string>
     */
    private static function parts(array $shape, mixed $before, mixed $after, array $at): array
    {
        if (Json::equal($before, $after)) {
            return [];
        }
        $properties = $shape['properties'] ?? null;
        $properties = $properties instanceof \stdClass ? get_object_vars($properties) : (is_array($properties) ? $properties : []);
        [$was, $is] = [$before instanceof \stdClass ? $before : new \stdClass(), $after instanceof \stdClass ? $after : new \stdClass()];
        $lines = [];
        foreach ($before instanceof \stdClass || $after instanceof \stdClass ? $properties : [] as $name => $part) {
            $part = is_array($part) ? $part : [];
            array_push($lines, ...self::parts($part, $was->{$name} ?? null, $is->{$name} ?? null, [...$at, is_string($part['title'] ?? null) ? $part['title'] : (string) $name]));
        }
        if ($lines !== []) {
            return $lines;
        }
        $say = static fn (mixed $value): ?string => match (true) {
            is_bool($value) => $value ? 'ja' : 'nein',
            is_int($value) || is_float($value) => str_replace('.', ',', (string) $value),
            is_string($value) => TextWords::quoted($value),
            is_array($value) && array_filter($value, is_string(...)) === $value => TextWords::quoted(implode(', ', $value)),
            $value === null => 'leer',
            default => null,
        };
        [$old, $new] = [$say($before), $say($after)];

        return $old === null || $new === null ? ($at === [] ? [] : [implode(', ', $at) . ' geändert']) : [($at === [] ? '' : implode(', ', $at) . ': ') . "$new statt $old"];
    }

    /** @return list<string> what came into a list and left it, what moved, and what changed in the entries that stay */
    private function list(Items $list, Place $place, mixed $before, mixed $after): array
    {
        [$was, $is] = [self::items($before), self::items($after)];
        $lines = [];
        foreach ([[array_diff_key($is, $was), 'hinzugefügt'], [array_diff_key($was, $is), 'entfernt']] as [$entries, $verb]) {
            if ($entries !== []) {
                $lines[] = $this->entries($list, $entries) . $place->list() . " $verb";
                array_push($lines, ...$this->inside($list, $entries, $verb));
            }
        }
        foreach (array_intersect_key($is, $was) as $id => $entry) {
            foreach ($list->allFields() as $field) {
                $inside = $this->inEntry($place, $list->allFields(), self::values($entry), $field->name, $field->label);
                array_push($lines, ...$this->value($field, $inside, self::values($was[$id])->{$field->name} ?? null, self::values($entry)->{$field->name} ?? null));
            }
        }
        $moved = self::moved(array_keys($was), array_keys($is));
        if (count($moved) === 1) {
            $lines[] = $this->entries($list, [$is[$moved[0]]]) . $place->list() . ' verschoben';
        } elseif ($moved !== []) {
            $lines[] = 'Reihenfolge' . $place->list() . ' geändert';
        }

        return $lines;
    }

    /**
     * What lies in the lists of entries that came or went as a whole, such as the people of a new group: whoever looks
     * for a person looks for their name.
     *
     * @param non-empty-array<\stdClass> $entries
     * @return list<string>
     */
    private function inside(Items $list, array $entries, string $verb): array
    {
        $lines = [];
        foreach (count($entries) > self::NAMED ? [] : $entries as $entry) {
            foreach ($list->allFields() as $field) {
                $inner = $field instanceof Items ? self::items(self::values($entry)->{$field->name} ?? null) : [];
                if ($field instanceof Items && $inner !== []) {
                    $name = $this->names->ofEntry($list->allFields(), self::values($entry))[1] ?? $field->label;
                    $lines[] = $this->entries($field, $inner) . ' in ' . TextWords::quoted($name) . " $verb";
                    array_push($lines, ...$this->inside($field, $inner, $verb));
                }
            }
        }

        return $lines;
    }

    /**
     * Entries by their names, or counted when they are many or say nothing.
     *
     * @param non-empty-array<\stdClass> $entries
     */
    private function entries(Items $list, array $entries): string
    {
        $isPhotos = array_filter($list->allFields(), static fn (Field $field): bool => $field instanceof Image) !== [] && array_filter($list->allFields(), static fn (Field $field): bool => $field instanceof Text && ($field->toDump()['required'] ?? false) === true) === [];
        $names = array_values(array_unique(array_filter(array_map(fn (\stdClass $entry): ?string => $this->names->ofEntry($list->allFields(), self::values($entry))[1] ?? null, $entries), is_string(...))));
        $count = count($entries);
        [$one, $many] = $isPhotos ? ['Foto', 'Fotos'] : [$list->noun() ?? 'Eintrag', 'Einträge'];
        // Two of one name are told apart by neither.
        if ($names === [] || $count > self::NAMED || count($names) < $count) {
            return $count === 1 ? "1 $one" : "$count $many";
        }

        return ($isPhotos ? ($count === 1 ? 'Foto ' : 'Fotos ') : ($count === 1 && $list->noun() !== null ? "{$list->noun()} " : '')) . self::listed(array_map(static fn (string $name): string => TextWords::quoted($name), $names));
    }

    /** @return list<string> what changed in a text, each under the heading it stands under, and in its Embeds */
    private function richText(Place $place, mixed $before, mixed $after): array
    {
        [$was, $is] = [RichTextWords::of($before), RichTextWords::of($after)];
        $at = static fn (?string $heading): string => $heading === null ? $place->said() : $place->under($heading);
        $lines = [];
        foreach ($was->changedTo($is, $this->names->target(...)) as $said) {
            $lines[] = ($said['isHeading'] ? $place->of('Überschrift')->said() : $at($said['heading'])) . ": {$said['words']}";
        }
        foreach ($is->embeds as $id => [$embed]) {
            $type = $this->embedOf($embed);
            if ($type === null) {
                continue;
            }
            $name = $this->embedName($type, $embed);
            $old = $was->embeds[$id][0] ?? null;
            if ($old === null) {
                $lines[] = $at($is->headingOf($id)) . ": $name eingefügt";
                continue;
            }
            foreach ($type->allFields() as $field) {
                array_push($lines, ...$this->value($field, $place->inside($field->label, $name), self::values($old)->{$field->name} ?? null, self::values($embed)->{$field->name} ?? null));
            }
        }
        foreach (array_diff_key($was->embeds, $is->embeds) as $id => [$embed]) {
            $type = $this->embedOf($embed);
            $lines[] = $at($was->headingOf((string) $id)) . ': ' . ($type === null ? 'etwas, das es nicht mehr gibt,' : $this->embedName($type, $embed)) . ' entfernt';
        }
        foreach ($lines === [] ? array_slice(array_keys($is->embeds), 0, 1) : [] as $_) {
            $lines[] = $place->said() . ': etwas an eine andere Stelle geschoben';
        }

        return $lines === [] ? [$place->said() . ': Leerzeilen geändert'] : $lines;
    }

    private function embedOf(\stdClass $embed): ?Embed
    {
        $type = $embed->type ?? null;

        return is_string($type) && $this->schema->hasEmbed($type) ? $this->schema->embed($type) : null;
    }

    private function embedName(Embed $type, \stdClass $embed): string
    {
        $named = $this->names->ofEntry($type->allFields(), self::values($embed));

        return $type->label . ($named === null ? '' : ' ' . TextWords::quoted($named[1]));
    }

    /** @return list<string> a change on a media file that a Page's set makes along with it */
    private function onFile(FieldChange $change): array
    {
        $title = ($this->titleOf)($change->page);
        $name = $title === null ? '' : ' ' . TextWords::quoted($title);
        $language = $change->lang !== null && $change->translates($this->schema->sourceLanguage());
        if ($change->field === '$media') {
            $record = $change->before ?? $change->after;
            $title ??= $record instanceof \stdClass && ($record->fields ?? null) instanceof \stdClass && is_string($record->fields->title ?? null) ? $record->fields->title : null;

            return ['Datei' . ($title === null ? '' : ' ' . TextWords::quoted($title)) . ($change->after === null ? ' gelöscht' : ' zurückgeholt')];
        }
        if ($change->field === Focus::NAME) {
            return [Focus::isWhole($change->after) ? "Foto$name überall ganz zu sehen" : "Ausschnitt des Fotos$name neu gewählt"];
        }
        $field = MediaFile::fields()[$change->field] ?? null;
        $place = new Place(($field->label ?? 'Datei') . " beim Foto$name");

        return $field === null ? [$place->said() . ' geändert'] : $this->value($field, $language ? $place->inLanguage(self::LANGUAGES[(string) $change->lang] ?? (string) $change->lang) : $place, $language ? self::translated($change->before) : $change->before, $language ? self::translated($change->after) : $change->after);
    }

    private static function address(mixed $path): string
    {
        return is_string($path) ? ($path === 'home' ? '/' : "/$path/") : 'keine';
    }

    private static function translated(mixed $translation): mixed
    {
        return $translation instanceof \stdClass ? $translation->value ?? null : $translation;
    }

    /** The Fields of a Section, an entry or an Embed. */
    private static function values(\stdClass $holder): \stdClass
    {
        return ($holder->fields ?? null) instanceof \stdClass ? $holder->fields : new \stdClass();
    }

    /** @return array<string, \stdClass> a list's entries or Sections by ID */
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

    /** @return list<string> */
    private static function strings(mixed $values): array
    {
        return array_values(array_filter(is_array($values) ? $values : [], is_string(...)));
    }

    /** @param non-empty-list<string> $names */
    private static function listed(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? $last : implode(', ', $names) . " und $last";
    }
}
