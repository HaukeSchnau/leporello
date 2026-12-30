<?php

declare(strict_types=1);

namespace Leporello\Mcp;

use Leporello\Changes\ChangeSet;
use Leporello\Changes\FieldChange;
use Leporello\Content\FieldPath;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Content\Translations;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Render\UrlTree;
use Leporello\Schema\Field;
use Leporello\Schema\Items;
use Leporello\Schema\RichText;
use Leporello\Schema\Sections;
use Leporello\Schema\SchemaError;
use Leporello\Schema\SectionType;
use Leporello\Schema\Select;
use Leporello\Schema\Site;
use Leporello\Schema\Template;

/**
 * The Field changes that the operations of one `propose_change` call ask for, read against the live
 * Site, and every problem with the argument it sits at. The Assistant says what to change, and which
 * version of the Page it read: a Page that changed since is read again first, so no Proposal replaces a
 * value its Assistant never saw. The server reads each `before` from the live Page, mints the IDs of new Pages, Sections, list items and Embeds,
 * turns Markdown into rich text, and stamps each Translation's `source` with the hash of the source
 * value this Proposal publishes. A Section or list item that goes takes its Translations along.
 *
 * Adding or removing a Section changes the Section alone. The order of a sections Field is a change of
 * its own only when the operations leave it other than where Publish puts a new Section: last.
 *
 * @phpstan-type Problem array{at: string, label?: string, message: string}
 * @phpstan-type Locator \Closure(string, ?string, string): array{string, ?Field}
 * @phpstan-type Order array{page: string, field: string, label: string, op: int, before: list<string>, after: list<string>, added: list<string>, removed: list<string>}
 */
final class Proposal
{
    /** The arguments each operation takes. */
    public const array OPERATIONS = [
        'set' => ['op', 'page', 'version', 'field', 'lang', 'value'],
        'add_section' => ['op', 'page', 'version', 'field', 'type', 'variant', 'tone', 'fields', 'after'],
        'remove_section' => ['op', 'page', 'version', 'field', 'section'],
        'move_section' => ['op', 'page', 'version', 'field', 'section', 'after'],
        'create_page' => ['op', 'template', 'path', 'fields', 'translations'],
    ];

    private const string PAGE_TONE = 'the Section type has no Tones of its own: its Sections take the Tone of the Page';
    private const string HIDDEN = 'is hidden, so no visitor would see the value: its rules in get_page say when it shows; change that Field too, or leave this one out';

    /** How Markdown names what rich text problems name by node and mark. */
    private const array IN_MARKDOWN = [
        'paragraph' => 'paragraphs', 'heading' => '# headings', 'bulletList' => '"- " lists', 'orderedList' => '"1. " lists',
        'embed' => '```embed blocks', 'bold' => '**bold**', 'italic' => '*italic*', 'link' => '[links](url)',
    ];

    /** @var list<FieldChange> */
    private array $changes = [];

    /** @var list<array{int, string, Locator}> for each change: its operation, its label for the reviewer, and where its problems sit */
    private array $origins = [];

    /** @var list<Problem> */
    private array $problems = [];

    /** @var array<string, Order> the Sections of each sections Field the operations touch, by page and field */
    private array $orders = [];

    /** @var array<string, Page> */
    private array $read = [];

    /** @var array<string, true> the Pages an operation named another version of than the live one */
    private array $outdated = [];

    /** @var list<string> the paths of the Pages this Proposal creates */
    private array $creates = [];

    private readonly string $source;

    public function __construct(private readonly Site $schema, private readonly Pages $pages, private readonly int $format, private readonly \DateTimeImmutable $now)
    {
        $this->source = $schema->sourceLanguage();
    }

    /**
     * The Proposal a stored Change set holds, pending or live, so that shown() shows its changes
     * with the labels propose_change gave them.
     */
    public static function ofChangeSet(Site $schema, Pages $pages, ChangeSet $set): self
    {
        $proposal = new self($schema, $pages, $set->format, new \DateTimeImmutable());
        $proposal->changes = $set->changes;
        $created = [];
        foreach ($set->changes as $change) {
            try {
                if ($change->field === '$page' && $change->after !== null) {
                    $created[$change->page] = Page::fromDecoded($change->after, '$page');
                } elseif (!isset($proposal->read[$change->page]) && $pages->pathOf($change->page) !== null) {
                    $proposal->read[$change->page] = $pages->get($change->page);
                }
            } catch (ContentError) {
                // A Page that does not read keeps its paths as labels.
            }
        }
        foreach ($set->changes as $change) {
            [$label, $field] = $proposal->label($change, $created[$change->page] ?? $proposal->read[$change->page] ?? null);
            $proposal->origins[] = [0, $label, static fn (): array => ['', $field]];
        }

        return $proposal;
    }

    /**
     * What a stored change is called for the reviewer, and the Field it changes, read from the Page with
     * the Proposal applied, or else from the Page as it is.
     *
     * @return array{string, ?Field}
     */
    private function label(FieldChange $change, ?Page $page): array
    {
        $template = $page === null ? null : $this->schema->template($page->template);
        $label = static fn (?array $dump, string $or): string => is_string($dump['label'] ?? null) ? $dump['label'] : $or;
        $segments = explode('/', $change->field);
        if ($change->field === '$page' || $change->field === '$path' || $page === null || $template === null) {
            return [match ($change->field) {
                '$page' => 'Neue Seite: ' . $label($template?->toDump(), $page->template ?? ''),
                '$path' => 'Adresse der neuen Seite',
                default => $change->field,
            }, null];
        }
        if ($change->field === Page::STATUS) {
            return ['Wo finden Besucher die Seite?', null];
        }
        $sections = $template->field($segments[0]);
        if (count($segments) === 2 && $segments[1] === '$order') {
            return ['Reihenfolge: ' . $label($sections?->toDump(), $segments[0]), null];
        }
        if (count($segments) === 3 && in_array($segments[2], ['$variant', '$tone'], true)) {
            return [$segments[2] === '$tone' ? 'Ton' : 'Variante', null];
        }
        if (count($segments) === 2 && $sections instanceof Sections) {
            $section = $change->after ?? $change->before;
            $type = $section instanceof \stdClass && is_string($section->type ?? null) ? $section->type : '';
            $name = $this->schema->hasSectionType($type) ? $label($this->schema->sectionType($type)->toDump(), $type) : $type;

            return [$change->before === null ? "Neuer Abschnitt: $name" : 'Abschnitt entfernt' . ($name === '' ? '' : ": $name"), null];
        }
        $field = $this->walk($template, $this->applied($page), $change->field)[0] ?? $this->walk($template, $page, $change->field)[0];

        return [$label($field?->toDump(), $change->field), $field];
    }

    /** Turns the operation at changes[$i] into Field changes, or records why it cannot be one. */
    public function add(int $i, mixed $op): void
    {
        if (!$op instanceof \stdClass) {
            $this->problem("changes[$i]", 'an operation is an object with op');

            return;
        }
        $name = $op->op ?? null;
        if (!is_string($name) || !isset(self::OPERATIONS[$name])) {
            $this->problem("changes[$i].op", 'one of ' . implode(', ', array_keys(self::OPERATIONS)));

            return;
        }
        $unknown = array_diff(array_keys(get_object_vars($op)), self::OPERATIONS[$name]);
        if ($unknown !== []) {
            $this->problem("changes[$i]", "$name takes " . self::listed(self::OPERATIONS[$name]) . ', not ' . implode(', ', $unknown));

            return;
        }
        match ($name) {
            'set' => $this->set($i, $op),
            'add_section' => $this->addSection($i, $op),
            'remove_section', 'move_section' => $this->moveSection($i, $op, $name === 'remove_section'),
            'create_page' => $this->createPage($i, $op),
        };
    }

    /**
     * The Field changes once every operation is in: the order of each sections Field where it needs a
     * change, the Translations that go with what goes, each Translation's `source`, and no change that
     * changes nothing.
     *
     * @return list<FieldChange>
     */
    public function changes(): array
    {
        foreach ($this->orders as $order) {
            $natural = [...array_values(array_diff($order['before'], $order['removed'])), ...$order['added']];
            if ($order['after'] !== $natural) {
                $i = $order['op'];
                $this->change($i, new FieldChange($order['page'], "{$order['field']}/\$order", null, $order['before'], $order['after']), "Reihenfolge: {$order['label']}", static fn (): array => ["changes[$i]", null]);
            }
        }
        $this->dropTranslationsOfWhatGoes();
        $this->stampSources();

        $kept = array_flip(array_keys(array_filter($this->changes, static fn (FieldChange $change): bool => !Json::equal($change->before, $change->after))));
        $this->changes = array_values(array_intersect_key($this->changes, $kept));
        $this->origins = array_values(array_intersect_key($this->origins, $kept));
        $this->refuseHidden();

        return $this->changes;
    }

    /**
     * Records each value for a Field that is hidden once the Proposal applies, in a list, a new Section or a new Page too:
     * a person would accept what no visitor sees. One that lay there before may stay, since a list is set whole.
     */
    private function refuseHidden(): void
    {
        $problems = [];
        foreach ($this->changes as $k => $change) {
            $created = $change->field === '$page' && $change->after instanceof \stdClass;
            $page = $created ? Page::fromDecoded($change->after, "changes[{$this->origins[$k][0]}]") : $this->read[$change->page] ?? null;
            $template = $page === null ? null : $this->schema->template($page->template);
            if ($page === null || $template === null || $change->after === null) {
                continue;
            }
            $found = [];
            if ($created) {
                // What a Field starts with is the Schema's word, not the Assistant's.
                $found[] = [null, $this->hiddenAmong($template, (object) $page->fields(), (object) $template->defaults($this->now), '')];
                foreach ($page->translations() as $lang => $byPath) {
                    foreach ($byPath instanceof \stdClass ? get_object_vars($byPath) : [] as $path => $translation) {
                        $path = (string) $path;
                        [$field, , $hidden] = $path === UrlTree::SLUG ? [null, null, false] : $this->walk($template, $page, $path);
                        $found[] = [$lang, $hidden ? [$path] : $this->hiddenIn($field, self::inTranslation($translation), null, $path)];
                    }
                }
            } elseif (preg_match('~\A[^/]+/se_[^/]+\z~', $change->field) === 1) {
                $found[] = [null, $this->hiddenIn($template->field(explode('/', $change->field)[0]), [$change->after], null, explode('/', $change->field)[0])];
            } elseif (!str_contains($change->field, '$')) {
                [$field, , $hidden] = $this->walk($template, $this->applied($page), $change->field);
                if ($hidden) {
                    $this->problem("changes[{$this->origins[$k][0]}].field", self::HIDDEN, $field);
                    continue;
                }
                [$after, $before] = $change->translates($this->source) ? [self::inTranslation($change->after), self::inTranslation($change->before)] : [$change->after, $change->before];
                $found[] = [$change->lang, $this->hiddenIn($field, $after, $before, $change->field)];
            }
            foreach ($found as [$lang, $paths]) {
                foreach ($paths as $path) {
                    $problems[] = ['page' => $change->page, 'field' => $path, 'message' => self::HIDDEN] + ($lang === null ? [] : ['lang' => $lang]);
                }
            }
        }
        $this->locate($problems);
    }

    private static function inTranslation(mixed $translation): mixed
    {
        return $translation instanceof \stdClass ? $translation->value ?? null : null;
    }

    /**
     * The paths of what the items or Sections in $after hold for a hidden Field, and did not hold in $before.
     *
     * @return list<string>
     */
    private function hiddenIn(?Field $field, mixed $after, mixed $before, string $path): array
    {
        if (!$field instanceof Items && !$field instanceof Sections) {
            return [];
        }
        $had = [];
        foreach (is_array($before) ? $before : [] as $item) {
            if ($item instanceof \stdClass && is_string($item->id ?? null)) {
                $had[$item->id] = $item->fields ?? null;
            }
        }
        $found = [];
        foreach (is_array($after) ? $after : [] as $item) {
            if (!$item instanceof \stdClass || !is_string($item->id ?? null) || !($item->fields ?? null) instanceof \stdClass) {
                continue;
            }
            $type = is_string($item->type ?? null) ? $item->type : '';
            $owner = $field instanceof Items ? $field : ($this->schema->hasSectionType($type) ? $this->schema->sectionType($type) : null);
            array_push($found, ...($owner === null ? [] : $this->hiddenAmong($owner, $item->fields, $had[$item->id] ?? null, "$path/$item->id/")));
        }

        return $found;
    }

    /**
     * The same for the Fields of one Page, Section or list item.
     *
     * @return list<string>
     */
    private function hiddenAmong(Template|SectionType|Items $owner, \stdClass $after, mixed $before, string $at): array
    {
        $hidden = $owner->hidden($after);
        $found = [];
        foreach (get_object_vars($after) as $name => $value) {
            $name = (string) $name;
            $had = $before instanceof \stdClass ? $before->{$name} ?? null : null;
            if ($value === null || Json::equal($value, $had)) {
                continue;
            }
            array_push($found, ...(isset($hidden[$name]) ? ["$at$name"] : $this->hiddenIn($owner->field($name), $value, $had, "$at$name")));
        }

        return $found;
    }

    /**
     * Each change as the result shows it: with its label, and rich text as Markdown.
     *
     * @return list<array<string, mixed>>
     */
    public function shown(): array
    {
        return array_map(function (FieldChange $change, array $origin): array {
            $field = $origin[2]($change->field, $change->lang, '')[1];

            return ['page' => $change->page, 'field' => $change->field]
                + ($change->lang === null ? [] : ['lang' => $change->lang])
                + ['label' => $origin[1], 'before' => self::markdown($field, $change->before), 'after' => self::markdown($field, $change->after)];
        }, $this->changes, $this->origins);
    }

    /**
     * Records problems that Publish or the URL tree find in the changes, each at the operation it comes from.
     *
     * @param list<array{page: string, field?: string, lang?: string, message: string}> $problems
     */
    public function locate(array $problems): void
    {
        foreach ($problems as $problem) {
            $path = $problem['field'] ?? '';
            $lang = $problem['lang'] ?? null;
            $lang = $lang === $this->source ? null : $lang;
            [$specific, $loose] = [null, null];
            foreach ($this->changes as $k => $change) {
                if ($change->page !== $problem['page']) {
                    continue;
                }
                // A Page the Proposal creates has every problem in its $page, but where it goes.
                if ($change->field === '$page') {
                    $specific = $path === '$path' ? $specific : $k;
                } elseif (($change->translates($this->source) ? $change->lang : null) !== $lang) {
                    continue;
                } elseif ($path === $change->field || str_starts_with($path, "$change->field/")) {
                    $specific = $specific !== null && strlen($this->changes[$specific]->field) >= strlen($change->field) ? $specific : $k;
                } elseif (explode('/', $path)[0] === explode('/', $change->field)[0]) {
                    $loose = $k;
                }
            }
            $best = $specific ?? $loose;
            if ($best === null) {
                $this->problem('changes', "{$problem['page']} $path: {$problem['message']}");
                continue;
            }
            if ($specific === null) {
                // The change brings the problem about in another Field, such as one it makes show.
                $this->problem("changes[{$this->origins[$best][0]}]", "$path {$problem['message']}");
                continue;
            }
            [$at, $field] = $this->origins[$best][2]($path, $lang, $problem['message']);
            $this->problem($at, $problem['message'], $field);
        }
    }

    /** @return list<Problem> those of the arguments first, then those of each operation in turn */
    public function problems(): array
    {
        $byOperation = [];
        foreach ($this->problems as $problem) {
            $byOperation[preg_match('/\Achanges\[(\d+)\]/', $problem['at'], $match) === 1 ? (int) $match[1] : -1][] = $problem;
        }
        ksort($byOperation);

        return array_merge(...array_values($byOperation));
    }

    /** Records a problem at an argument, such as `changes[2].type`, or at no argument when $at is ''. */
    public function problem(string $at, string $message, ?Field $field = null): void
    {
        $label = $field?->toDump()['label'];
        $this->problems[] = ['at' => $at] + (is_string($label) ? ['label' => $label] : []) + ['message' => $field instanceof RichText ? self::inMarkdown($message) : $message];
    }

    private function set(int $i, \stdClass $op): void
    {
        [$page, $template] = $this->page($i, $op);
        if ($page === null || $template === null) {
            return;
        }
        $path = $op->field ?? null;
        $lang = $op->lang ?? null;
        if (!is_string($path)) {
            $this->problem("changes[$i].field", 'a Field path from get_page, such as title');

            return;
        }
        if ($lang !== null && $lang !== $this->source && !in_array($lang, $this->schema->translationLanguages(), true)) {
            $languages = $this->schema->translationLanguages();
            $this->problem("changes[$i].lang", "the Site is in $this->source and " . ($languages === [] ? 'has no Translations' : 'translates into ' . implode(', ', $languages)));

            return;
        }
        if (!property_exists($op, 'value')) {
            $this->problem("changes[$i].value", 'is missing; null empties the Field');

            return;
        }
        $translates = is_string($lang) && $lang !== $this->source;
        [$field, $problem] = $translates ? $this->translatable($page, $template, $path) : $this->settable($page, $template, $path);
        if ($problem !== null) {
            // A Field that is there but not translatable is a problem of the whole change, not of its path.
            $this->problem($field === null ? "changes[$i].field" : "changes[$i]", $problem);

            return;
        }
        try {
            $value = self::stored($field, $op->value);
        } catch (ContentError $e) {
            $this->problem("changes[$i].value", $e->getMessage(), $field);

            return;
        }
        $label = $field?->toDump()['label'];
        $label = is_string($label) ? $label : (str_ends_with($path, '/$tone') ? 'Ton' : 'Variante');
        $locate = static fn (string $at): array => ["changes[$i].value" . substr($at, strlen($path)), self::below($field, substr($at, strlen($path)))];
        if ($translates) {
            $after = $value === null ? null : (object) ['value' => $value, 'source' => ''];
            $this->change($i, new FieldChange($page->id, $path, $lang, $page->translation($lang, $path), $after), $label, $locate);
            // From before each language had its own list, its items may have Translations, which it replaces.
            $byPath = $page->translations()[$lang] ?? null;
            foreach ($byPath instanceof \stdClass ? get_object_vars($byPath) : [] as $below => $translation) {
                if ($value !== null && str_starts_with((string) $below, "$path/")) {
                    $this->change($i, new FieldChange($page->id, (string) $below, $lang, $translation, null), $label, $locate);
                }
            }

            return;
        }
        [, $before] = $this->pages->value(new FieldChange($page->id, $path, null, null, $value), $this->source);
        $this->change($i, new FieldChange($page->id, $path, null, $before, $value), $label, $locate);
    }

    private function addSection(int $i, \stdClass $op): void
    {
        [$page, $template] = $this->page($i, $op);
        $order = $page === null || $template === null ? null : $this->order($i, $op, $page, $template, null);
        if ($order === null) {
            return;
        }
        $name = $order['field'];
        $sections = $template->field($name);
        $allowed = $sections?->toDump()['allow'];
        $type = $op->type ?? null;
        if (!is_array($allowed) || !in_array($type, $allowed, true) || !is_string($type)) {
            $this->problem("changes[$i].type", json_encode($type, JSON_UNESCAPED_UNICODE) . " is not allowed in $name; allowed: " . implode(', ', is_array($allowed) ? array_filter($allowed, is_string(...)) : []));

            return;
        }
        $sectionType = $this->schema->sectionType($type);
        if (($op->tone ?? null) !== null && !$sectionType->hasTones()) {
            $this->problem("changes[$i].tone", self::PAGE_TONE);

            return;
        }
        $dump = $sectionType->toDump()['fields'];
        $fields = $this->fields($i, $op->fields ?? null, is_array($dump) ? $dump : [], $sectionType->field(...));
        if ($fields === null) {
            return;
        }
        $id = Ids::new('se');
        $placed = $this->placed($i, $order, $id, $op->after ?? '$end');
        if ($placed === null) {
            return;
        }
        $this->orders["$page->id $name"] = ['after' => $placed, 'added' => [...$order['added'], $id]] + $order;
        $section = (object) ['id' => $id, 'type' => $type, 'variant' => $op->variant ?? null, 'tone' => $op->tone ?? null, 'fields' => $fields];
        $label = $sectionType->toDump()['label'];
        $at = "$name/$id";
        $this->change($i, new FieldChange($page->id, $at, null, null, $section), 'Neuer Abschnitt: ' . (is_string($label) ? $label : $type), static fn (string $path, ?string $lang, string $message): array => match (true) {
            $path === $at && str_contains($message, ' is not allowed in ') => ["changes[$i].type", null],
            $path === "$at/\$variant" => ["changes[$i].variant", null],
            $path === "$at/\$tone" => ["changes[$i].tone", null],
            str_starts_with($path, "$at/") => self::inFields("changes[$i]", substr($path, strlen("$at/")), $sectionType->field(...)),
            default => ["changes[$i]", null],
        });
    }

    private function moveSection(int $i, \stdClass $op, bool $remove): void
    {
        [$page, $template] = $this->page($i, $op);
        $id = $op->section ?? null;
        $order = $page === null || $template === null ? null : $this->order($i, $op, $page, $template, is_string($id) ? $id : null);
        if ($order === null) {
            return;
        }
        $name = $order['field'];
        if (!is_string($id) || !in_array($id, $order['after'], true)) {
            $this->problem("changes[$i].section", "$name holds no Section " . (is_string($id) ? $id : json_encode($id)));

            return;
        }
        $rest = array_values(array_diff($order['after'], [$id]));
        if (!$remove) {
            if (!property_exists($op, 'after')) {
                $this->problem("changes[$i].after", 'the id of the Section to place it after, $start or $end');

                return;
            }
            $placed = $this->placed($i, ['after' => $rest] + $order, $id, $op->after);
            if ($placed !== null) {
                $this->orders["$page->id $name"] = ['after' => $placed, 'op' => $i] + $order;
            }

            return;
        }
        $this->orders["$page->id $name"] = ['after' => $rest, 'removed' => [...$order['removed'], $id], 'op' => $i] + $order;
        [, $section] = $this->pages->value(new FieldChange($page->id, "$name/$id", null, null, null), $this->source);
        $type = $section instanceof \stdClass && is_string($section->type ?? null) && $this->schema->hasSectionType($section->type) ? $this->schema->sectionType($section->type)->toDump()['label'] : null;
        $this->change($i, new FieldChange($page->id, "$name/$id", null, $section, null), 'Abschnitt entfernt' . (is_string($type) ? ": $type" : ''), static fn (): array => ["changes[$i].section", null]);
    }

    private function createPage(int $i, \stdClass $op): void
    {
        $name = $op->template ?? null;
        $template = is_string($name) ? $this->schema->template($name) : null;
        $path = $op->path ?? null;
        $path = is_string($path) ? trim($path, '/') : $path;
        $parent = is_string($path) && str_contains($path, '/') ? dirname($path) : null;
        $problem = match (true) {
            !is_string($path) || !Pages::isPath($path) => 'lower-case words joined by hyphens, and folders by /, such as termine/osterbacken',
            $this->pages->occupied($path) || in_array($path, $this->creates, true) => "a page at $path exists already",
            $parent !== null && !in_array($parent, $this->pages->paths(), true) && !in_array($parent, $this->creates, true) => "no page at $parent to hold it",
            default => UrlTree::unreachable($path, $this->schema->reservedSlugs()),
        };
        if ($template === null) {
            $this->problem("changes[$i].template", 'one of ' . implode(', ', ProposeChange::names($this->schema->toDump()['templates'])));
        }
        if ($problem !== null) {
            $this->problem("changes[$i].path", $problem);
        }
        $fields = $template === null ? null : $this->fields($i, $op->fields ?? null, $template->toDump()['fields'], $template->field(...), $template->defaults($this->now));
        if ($template === null || $problem !== null || $fields === null || !is_string($path)) {
            return;
        }
        $id = Ids::new('pg');
        $page = (object) ['format' => $this->format, 'id' => $id, 'template' => $template->name, 'status' => UrlTree::newStatus($path), 'fields' => $fields];
        $translations = $this->newTranslations($i, $op->translations ?? null, Page::fromDecoded($page, "changes[$i]"), $template, basename($path));
        if ($translations === null) {
            return;
        }
        if (get_object_vars($translations) !== []) {
            $page->translations = $translations;
        }
        $this->creates[] = $path;
        $label = $template->toDump()['label'];
        $this->change($i, new FieldChange($id, '$page', null, null, $page), 'Neue Seite: ' . $label, fn (string $at, ?string $lang): array => $lang === null
            ? self::inFields("changes[$i]", $at, $template->field(...))
            : ["changes[$i].translations.$lang.$at", $this->walk($template, Page::fromDecoded($page, "changes[$i]"), $at)[0]]);
        $this->change($i, new FieldChange($id, '$path', null, null, $path), 'Adresse der neuen Seite', static fn (): array => ["changes[$i].path", null]);
    }

    /**
     * The Translations of a new Page, each with the hash of the Page's own source value.
     *
     * @return ?\stdClass by language, then path; null when one cannot be
     */
    private function newTranslations(int $i, mixed $translations, Page $page, Template $template, string $slug): ?\stdClass
    {
        $translations = $translations === [] || $translations === null ? new \stdClass() : $translations;
        if (!$translations instanceof \stdClass) {
            $this->problem("changes[$i].translations", 'an object of Field values by language, then by Field path, such as {"en": {"title": "…"}}');

            return null;
        }
        $stored = new \stdClass();
        $sound = true;
        foreach (get_object_vars($translations) as $lang => $values) {
            $lang = (string) $lang;
            if (!in_array($lang, $this->schema->translationLanguages(), true) || !($values instanceof \stdClass || $values === [])) {
                $this->problem("changes[$i].translations.$lang", 'an object of Field values by path, in a language the Site translates into: ' . implode(', ', $this->schema->translationLanguages()));
                $sound = false;
                continue;
            }
            $stored->{$lang} = new \stdClass();
            foreach ($values instanceof \stdClass ? get_object_vars($values) : [] as $path => $value) {
                $path = (string) $path;
                if ($path === UrlTree::SLUG) {
                    // A slug names the Page rather than saying something, so its source is the German slug it stands for.
                    if (is_string($value) && preg_match(UrlTree::SEGMENT, $value) === 1) {
                        $stored->{$lang}->{$path} = (object) ['value' => $value, 'source' => Translations::source($slug)];
                    } else {
                        $this->problem("changes[$i].translations.$lang.$path", 'a slug is lower-case letters and digits joined by single hyphens, such as easter-baking');
                        $sound = false;
                    }
                    continue;
                }
                [$field, $problem] = $this->translatable($page, $template, $path);
                try {
                    $value = $problem === null ? self::stored($field, $value) : null;
                } catch (ContentError $e) {
                    $problem = $e->getMessage();
                }
                if ($problem !== null) {
                    $this->problem("changes[$i].translations.$lang.$path", $problem, $field);
                    $sound = false;
                } elseif ($value !== null) {
                    $stored->{$lang}->{$path} = (object) ['value' => $value, 'source' => Translations::sourceOf($path, $page, $template, $this->schema) ?? Translations::source(null)];
                }
            }
        }

        return $sound ? $stored : null;
    }

    /**
     * The Field values an operation gives for a Template or a Section type: one key for each of its Fields
     * in Schema order, its default or `null` for each left out, then any it does not have, for validation to name.
     *
     * @param array<mixed> $dump the Fields as the Schema dump lists them
     * @param \Closure(string): ?Field $field
     * @param array<string, mixed> $defaults
     */
    private function fields(int $i, mixed $values, array $dump, \Closure $field, array $defaults = []): ?\stdClass
    {
        $values = $values === [] || $values === null ? new \stdClass() : $values;
        if (!$values instanceof \stdClass) {
            $this->problem("changes[$i].fields", 'an object of Field values by name, as get_schema describes them');

            return null;
        }
        $given = get_object_vars($values);
        $stored = new \stdClass();
        $sound = true;
        $names = [...array_filter(array_column(array_filter($dump, is_array(...)), 'name'), is_string(...)), ...array_map(strval(...), array_keys($given))];
        foreach (array_unique($names) as $name) {
            try {
                $stored->{$name} = self::stored($field($name), array_key_exists($name, $given) ? $given[$name] : $defaults[$name] ?? null);
            } catch (ContentError $e) {
                $this->problem("changes[$i].fields.$name", $e->getMessage(), $field($name));
                $sound = false;
            }
        }

        return $sound ? $stored : null;
    }

    /**
     * The live Page an operation names by ID or path, as its Assistant read it, and its Template.
     *
     * @return array{?Page, ?Template}
     */
    private function page(int $i, \stdClass $op): array
    {
        $ref = $op->page ?? null;
        $id = is_string($ref) ? $this->pages->idOf($ref) : null;
        if ($id === null) {
            $this->problem("changes[$i].page", 'no page has the id or path ' . (is_string($ref) ? $ref : json_encode($ref)) . '; get_site lists every page');

            return [null, null];
        }
        try {
            $page = $this->read[$id] ??= $this->pages->get($id);
        } catch (ContentError $e) {
            $this->problem("changes[$i].page", "the page {$this->pages->pathOf($id)} cannot be read: {$e->getMessage()}");

            return [null, null];
        }
        $version = $op->version ?? null;
        if (!is_string($version)) {
            $this->problem("changes[$i].version", 'the version get_page gave with the page');

            return [null, null];
        }
        if ($version !== $page->version()) {
            if (!isset($this->outdated[$id])) {
                $this->problem("changes[$i].version", "the page {$this->pages->pathOf($id)} changed since you read it; call get_page again and propose on what it says now");
            }
            $this->outdated[$id] = true;

            return [null, null];
        }
        $template = $this->schema->template($page->template);
        if ($template === null) {
            $this->problem("changes[$i].page", "the page {$this->pages->pathOf($id)} has the Template $page->template, which the Schema does not declare");
        }

        return [$page, $template];
    }

    /**
     * The order an operation works on: the sections Field it names, else the one that holds $section,
     * else the Template's only sections Field.
     *
     * @return ?Order
     */
    private function order(int $i, \stdClass $op, Page $page, Template $template, ?string $section): ?array
    {
        $names = array_values(array_filter(array_column($template->toDump()['fields'], 'name'), static fn (mixed $name): bool => is_string($name) && $template->field($name) instanceof Sections));
        $name = $op->field ?? null;
        if ($name === null) {
            $holding = array_filter($names, fn (string $name): bool => $section !== null && in_array($section, $this->sectionIds($page, $name), true));
            $name = reset($holding) ?: (count($names) === 1 ? $names[0] : null);
        }
        if (!is_string($name) || !in_array($name, $names, true)) {
            $this->problem("changes[$i].field", 'the sections Field to change: ' . ($names === [] ? 'the Template ' . $template->name . ' has none' : implode(', ', $names)));

            return null;
        }
        $label = $template->field($name)?->toDump()['label'];

        return $this->orders["$page->id $name"] ??= [
            'page' => $page->id, 'field' => $name, 'label' => is_string($label) ? $label : $name, 'op' => $i,
            'before' => $this->sectionIds($page, $name), 'after' => $this->sectionIds($page, $name), 'added' => [], 'removed' => [],
        ];
    }

    /**
     * The Sections of $order with $id placed after another Section, or first or last.
     *
     * @param Order $order
     * @return ?list<string>
     */
    private function placed(int $i, array $order, string $id, mixed $after): ?array
    {
        $ids = $order['after'];
        if ($after === '$end') {
            return [...$ids, $id];
        }
        if ($after === '$start') {
            return [$id, ...$ids];
        }
        $at = array_search($after, $ids, true);
        if ($at === false) {
            $this->problem("changes[$i].after", "{$order['field']} holds no Section " . (is_string($after) ? $after : json_encode($after)) . '; give a Section ID, $start or $end');

            return null;
        }
        array_splice($ids, $at + 1, 0, [$id]);

        return $ids;
    }

    /** @return list<string> */
    private function sectionIds(Page $page, string $field): array
    {
        [, $ids] = FieldPath::parse("$field/\$order")->read($page->field($field));

        return is_array($ids) ? array_values(array_filter($ids, is_string(...))) : [];
    }

    /**
     * The Field a source-language `set` may change at $path. A Section's Variant and Tone have no
     * Field; a sections Field and whole Sections change through their own operations.
     *
     * @return array{?Field, ?string} the Field, and why the path cannot be set
     */
    private function settable(Page $page, Template $template, string $path): array
    {
        if (str_starts_with($path, '$')) {
            return [null, 'a page is created with create_page, and is not moved or deleted by an Assistant'];
        }
        try {
            FieldPath::parse($path);
        } catch (ContentError $e) {
            return [null, $e->getMessage()];
        }
        $segments = explode('/', $path);
        if ($template->field($segments[0]) instanceof Sections && count($segments) < 3) {
            return [null, 'a sections Field changes through add_section, remove_section and move_section'];
        }
        if (count($segments) === 3 && in_array($segments[2], ['$variant', '$tone'], true)) {
            [, $section] = $this->pages->value(new FieldChange($page->id, "$segments[0]/$segments[1]", null, null, null), $this->source);
            $type = $section instanceof \stdClass && is_string($section->type ?? null) ? $section->type : '';
            if ($segments[2] === '$tone' && $this->schema->hasSectionType($type) && !$this->schema->sectionType($type)->hasTones()) {
                return [null, self::PAGE_TONE];
            }

            return in_array($segments[1], $this->sectionIds($page, $segments[0]), true) ? [null, null] : [null, "$segments[0] holds no Section $segments[1]"];
        }

        return $this->walk($template, $page, $path);
    }

    /**
     * The translatable Field a Translation path names.
     *
     * @return array{?Field, ?string} the Field, and why it cannot be translated
     */
    private function translatable(Page $page, Template $template, string $path): array
    {
        if (count(explode('/', $path)) % 2 === 0 || str_contains($path, '$')) {
            return [null, "$path is not a Translation path: it names a Field, and inside sections and lists a Section or list item by its ID"];
        }
        [$field, $problem] = $this->walk($template, $page, $path);
        $segments = explode('/', $path);
        for ($s = count($segments) - 2; $s > 0; $s -= 2) {
            $list = $this->walk($template, $page, implode('/', array_slice($segments, 0, $s)))[0];
            if ($list instanceof Items && $list->isTranslatable()) {
                return [null, "\"$path\" " . Translations::insideOwnList($list->name)];
            }
        }

        return $field !== null && !$field->isTranslatable() ? [$field, "\"$path\" is not translatable; it is the same in every language"] : [$field, $problem];
    }

    /**
     * The Field a path names on a Page, through Sections and list items by their IDs, or why it names none, and
     * whether another Field's value hides it.
     *
     * @return array{?Field, ?string, bool}
     */
    private function walk(Template $template, Page $page, string $path): array
    {
        $segments = explode('/', $path);
        $field = $template->field($segments[0]);
        if ($field === null) {
            return [null, "$segments[0] is not a Field of the Template $template->name", false];
        }
        $value = $page->field($segments[0]);
        $hidden = isset($template->hidden((object) $page->fields())[$segments[0]]);
        for ($s = 1; $s + 1 < count($segments); $s += 2) {
            [$id, $name] = [$segments[$s], $segments[$s + 1]];
            $at = implode('/', array_slice($segments, 0, $s));
            $item = null;
            foreach (is_array($value) ? $value : [] as $candidate) {
                $item = $candidate instanceof \stdClass && ($candidate->id ?? null) === $id ? $candidate : $item;
            }
            if (!$field instanceof Sections && !$field instanceof Items) {
                return [null, "$at holds no Sections or list items", false];
            }
            if ($item === null) {
                return [null, "$at holds no " . ($field instanceof Sections ? 'Section' : 'list item') . " $id", false];
            }
            try {
                $owner = $field instanceof Items ? $field : $this->schema->sectionType(is_string($item->type ?? null) ? $item->type : '');
            } catch (SchemaError) {
                return [null, "the Section $id has no Section type of the Kit", false];
            }
            $field = $owner->field($name);
            if ($field === null) {
                return [null, "$name is not a Field of " . ($owner instanceof Items ? "the list $owner->name" : "the Section type $owner->name"), false];
            }
            $fields = ($item->fields ?? null) instanceof \stdClass ? $item->fields : new \stdClass();
            $value = $fields->{$name} ?? null;
            $hidden = $hidden || isset($owner->hidden($fields)[$name]);
        }

        return [$field, null, $hidden];
    }

    /**
     * Adds a Field change, or records that an earlier operation changes the same value.
     *
     * @param Locator $locate
     */
    private function change(int $i, FieldChange $change, string $label, \Closure $locate): void
    {
        $address = static fn (FieldChange $change, string $source): string => "$change->page $change->field " . ($change->lang ?? $source);
        foreach ($this->changes as $k => $other) {
            if ($address($other, $this->source) === $address($change, $this->source)) {
                $this->problem("changes[$i]", "changes[{$this->origins[$k][0]}] changes the same value; a Proposal changes each value once");

                return;
            }
        }
        $this->changes[] = $change;
        $this->origins[] = [$i, $label, $locate];
    }

    /** Removes each Translation whose Section or list item the Proposal takes away, unless an operation sets it itself. */
    private function dropTranslationsOfWhatGoes(): void
    {
        foreach ($this->read as $id => $live) {
            $template = $this->schema->template($live->template);
            if ($template === null) {
                continue;
            }
            $after = $this->applied($live);
            foreach ($live->translations() as $lang => $byPath) {
                foreach ($byPath instanceof \stdClass ? get_object_vars($byPath) : [] as $path => $translation) {
                    $path = (string) $path;
                    if ($path === UrlTree::SLUG || Translations::sourceOf($path, $live, $template, $this->schema) === null || Translations::sourceOf($path, $after, $template, $this->schema) !== null) {
                        continue;
                    }
                    $cause = array_key_last(array_filter($this->changes, fn (FieldChange $change): bool => $change->page === $id && !$change->translates($this->source) && str_starts_with($path, "$change->field/")));
                    $set = array_filter($this->changes, static fn (FieldChange $change): bool => $change->page === $id && $change->field === $path && $change->lang === $lang);
                    if ($cause !== null && $set === []) {
                        $i = $this->origins[$cause][0];
                        $field = $this->walk($template, $live, $path)[0];
                        $label = $field?->toDump()['label'];
                        $this->change($i, new FieldChange($id, $path, $lang, $translation, null), is_string($label) ? $label : $path, static fn (): array => ["changes[$i]", $field]);
                    }
                }
            }
        }
    }

    /** Sets the `source` of each Translation an operation sets to the hash of the source value once the Proposal applies. */
    private function stampSources(): void
    {
        foreach ($this->changes as $k => $change) {
            $after = $change->after;
            if (!$change->translates($this->source) || !$after instanceof \stdClass || ($after->source ?? null) !== '') {
                continue;
            }
            $page = $this->applied($this->read[$change->page]);
            $template = $this->schema->template($page->template);
            $after->source = ($template === null ? null : Translations::sourceOf($change->field, $page, $template, $this->schema)) ?? Translations::source(null);
            $this->changes[$k] = $change->withAfter($after);
        }
    }

    /** A live Page with this Proposal's source-language changes to it applied, as far as they apply. */
    private function applied(Page $page): Page
    {
        $changes = array_values(array_filter($this->changes, static fn (FieldChange $change): bool => $change->page === $page->id));
        foreach (ChangeSet::inApplyOrder($changes, $this->source) as [$path, $change]) {
            try {
                $page = $page->withField($path->field, $path->write($page->field($path->field), $change->after));
            } catch (ContentError) {
                // Publish names it when it checks the changes.
            }
        }

        return $page;
    }

    /**
     * A value as it is stored: rich text read from Markdown, with an ID for each new Embed, an ID for each new
     * list item, and several options in the Schema's order. Rich text inside an Embed's own Fields stays as the document it is.
     *
     * @throws ContentError when Markdown is not rich text
     */
    private static function stored(?Field $field, mixed $value): mixed
    {
        if ($field instanceof RichText && is_string($value)) {
            $document = Markdown::toDocument($value);
            foreach (is_array($document->content) ? $document->content : [] as $node) {
                $attrs = $node instanceof \stdClass && ($node->type ?? null) === 'embed' ? $node->attrs ?? null : null;
                if ($attrs instanceof \stdClass && !property_exists($attrs, 'id')) {
                    $node->attrs = (object) ['id' => Ids::new('em'), ...get_object_vars($attrs)];
                }
            }

            return $document;
        }
        if ($field instanceof Select) {
            return $field->ordered($value);
        }
        if (!$field instanceof Items || !is_array($value)) {
            return $value;
        }

        return array_map(static function (mixed $item) use ($field): mixed {
            if (!$item instanceof \stdClass) {
                return $item;
            }
            $stored = (object) ['id' => property_exists($item, 'id') ? $item->id : Ids::new('it')];
            foreach (get_object_vars($item) as $key => $inner) {
                if ($key === 'fields' && $inner instanceof \stdClass) {
                    $inner = clone $inner;
                    foreach (get_object_vars($inner) as $name => $innerValue) {
                        $inner->{$name} = self::stored($field->field((string) $name), $innerValue);
                    }
                }
                if ($key !== 'id') {
                    $stored->{$key} = $inner;
                }
            }

            return $stored;
        }, $value);
    }

    /** A stored value as the result shows it: rich text as Markdown, also inside a Translation. */
    private static function markdown(?Field $field, mixed $value): mixed
    {
        if (!$field instanceof RichText) {
            return $value;
        }
        if ($value instanceof \stdClass && property_exists($value, 'source')) {
            return (object) ['value' => self::markdown($field, $value->value ?? null), 'source' => $value->source];
        }
        try {
            return $value === null ? null : Markdown::fromDocument($value);
        } catch (ContentError) {
            return $value;
        }
    }

    /**
     * Where a problem at $path below a Template's or Section type's Fields sits in an operation's `fields`.
     *
     * @param \Closure(string): ?Field $field
     * @return array{string, ?Field}
     */
    private static function inFields(string $op, string $path, \Closure $field): array
    {
        $parts = explode('/', $path, 2);
        $rest = isset($parts[1]) ? "/$parts[1]" : '';

        return ["$op.fields.$parts[0]$rest", self::below($field($parts[0]), $rest)];
    }

    /** The Field at $rest, such as `/it_…/tage`, below a list Field; else the Field itself. */
    private static function below(?Field $field, string $rest): ?Field
    {
        $segments = explode('/', $rest);
        if ($field instanceof Items && count($segments) >= 3) {
            return self::below($field->field($segments[2]), implode('/', array_slice($segments, 2))) ?? $field;
        }

        return $field;
    }

    /** A rich text problem in the words of the Markdown the Assistant wrote. */
    private static function inMarkdown(string $message): string
    {
        $message = (string) preg_replace_callback('/\Acontent\[(\d+)\][^:]*: /', static fn (array $m): string => 'block ' . ((int) $m[1] + 1) . ': ', $message);
        $message = (string) preg_replace_callback(
            '/heading level (\d+) is not allowed; allowed: ([\d, ]+)\z/',
            static fn (array $m): string => str_repeat('#', (int) $m[1]) . ' headings are not allowed; allowed: ' . implode(' ', array_map(static fn (string $level): string => str_repeat('#', (int) $level), explode(', ', $m[2]))),
            $message,
        );

        return (string) preg_replace_callback('/(\w+) is not allowed here; allowed: (.+)\z/', static function (array $m): string {
            $allowed = explode(', ', $m[2]);
            if (!isset(self::IN_MARKDOWN[$m[1]]) || array_diff($allowed, array_keys(self::IN_MARKDOWN)) !== []) {
                return $m[0];
            }
            $mark = in_array($m[1], ['bold', 'italic', 'link'], true);

            return self::IN_MARKDOWN[$m[1]] . ($mark ? ' is' : ' are') . ' not allowed here; allowed: ' . implode(', ', array_map(static fn (string $name): string => self::IN_MARKDOWN[$name], $allowed));
        }, $message);
    }

    /** @param list<string> $names */
    private static function listed(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names) . " and $last";
    }
}
