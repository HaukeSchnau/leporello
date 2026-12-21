<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\FieldPath;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Content\Translations;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Render\UrlState;
use Leporello\Render\UrlTree;
use Leporello\Schema\Field;
use Leporello\Schema\Site;
use Leporello\TestHooks;

/**
 * Each editor's one editing Change set per Page, which the panel autosaves. It lives in `pending/`
 * like any other Change set, and Publish takes it live.
 *
 * An autosave sends every Field change the editor holds for the Page, each with its value after.
 * The server stamps `before` from the live Page the first time a Field enters the set and keeps it
 * from then on, so a colleague's later Publish shows up as a conflict instead of being overwritten.
 * A Field whose value returns to its `before` drops out, and a set with no changes left is deleted.
 *
 * Besides Fields and Translations, a set moves its Page (`$path`), gives it a slug in another
 * language (`$slug` with that `lang`) or deletes it (`$page` and `$path` to null). A set that creates
 * a Page holds it as one `$page` change, as the spec requires, so the editor's Field changes on a new
 * Page fold into that change's `after`: from outside, every Field of a new Page changes from nothing.
 *
 * Every autosave carries the `rev` it builds on: 0 when it starts a set, and the set's `rev` after
 * that. Any other is stale, so a second tab never overwrites what the first saved since.
 *
 * @phpstan-type Edit array{field: string, lang: ?string, after: mixed}
 * @phpstan-type Problem array{field?: string, lang?: string, code?: string, message: string}
 * @phpstan-type Saved array{result: 'saved', changeSet: ?ChangeSet}
 *     |array{result: 'stale', changeSet: ?ChangeSet}
 *     |array{result: 'invalid', problems: list<Problem>}
 */
final readonly class EditingChangeSets
{
    /** The status a new Page gets: live and in menus once published, as the Template's other Pages. */
    private const string NEW_PAGE_STATUS = 'listed';

    private string $changes;
    private AtomicFiles $files;

    /** @param string $content the Site's `content/` folder */
    public function __construct(private string $content, private Site $schema, private Publish $publish)
    {
        $this->changes = "$content/.changes";
        $this->files = new AtomicFiles("$this->changes/tmp");
    }

    /** $author's editing Change set for the Page $page, if there is one. */
    public function of(string $author, string $page): ?ChangeSet
    {
        foreach ($this->sets() as $set) {
            if ($set->isEditingOf($author, $page)) {
                return $set;
            }
        }

        return null;
    }

    /**
     * The Pages $author's editing sets create, which are not live yet.
     *
     * @return array<string, array{string, Page}> page ID => its path and the Page as it would go live
     */
    public function created(string $author): array
    {
        $created = [];
        foreach ($this->sets() as $set) {
            foreach ($set->changes as $change) {
                $new = self::newPage($set, $change->page);
                if ($new !== null && $set->isEditingOf($author, $change->page)) {
                    $created[$change->page] = $new;
                }
            }
        }

        return $created;
    }

    /**
     * Starts $author's editing Change set that creates a Page from the Template $template at $path,
     * with every Field empty but those $edits set.
     *
     * @param list<Edit> $edits
     * @return Saved
     */
    public function create(string $author, string $template, string $path, array $edits): array
    {
        if ($this->schema->template($template) === null) {
            return ['result' => 'invalid', 'problems' => [['field' => 'template', 'code' => 'template', 'message' => "the Schema declares no Template $template"]]];
        }
        $page = Ids::new('pg');
        $start = new FieldChange($page, '$page', null, null, (object) [
            'format' => ChangeSet::siteFormat($this->changes),
            'id' => $page,
            'template' => $template,
            'status' => self::NEW_PAGE_STATUS,
            'fields' => new \stdClass(),
        ]);

        return $this->publish->hold(fn (): array => $this->saved($author, $page, null, [$start], [...$edits, ['field' => '$path', 'lang' => null, 'after' => $path]]));
    }

    /**
     * Replaces the changes of $author's editing Change set for $page with $edits, under the Site lock.
     *
     * @param int $rev the `rev` the autosave builds on, 0 for none
     * @param list<Edit> $edits every Field change the editor holds for the Page
     * @return Saved
     */
    public function save(string $author, string $page, int $rev, array $edits): array
    {
        return $this->publish->hold(function () use ($author, $page, $rev, $edits): array {
            $set = $this->of($author, $page);
            if (($set->rev ?? 0) !== $rev) {
                return ['result' => 'stale', 'changeSet' => $set];
            }

            return $this->saved($author, $page, $set, $set->changes ?? [], $edits);
        });
    }

    /**
     * The changes of $set as the editor sees them: a Page the set creates shows each of its Fields and
     * Translations set from nothing, and its `$path`; any other set shows its changes as they are.
     *
     * @return list<FieldChange>
     */
    public function shown(ChangeSet $set): array
    {
        $shown = [];
        foreach ($set->changes as $change) {
            if ($change->field !== '$page' || $change->before !== null) {
                $shown[] = $change;
                continue;
            }
            $page = Page::fromDecoded($change->after, "$change->page \$page");
            foreach ($page->fields() as $name => $value) {
                if ($value !== null) {
                    $shown[] = new FieldChange($change->page, $name, null, null, $value);
                }
            }
            foreach ($page->translations() as $lang => $byPath) {
                foreach ($byPath instanceof \stdClass ? get_object_vars($byPath) : [] as $path => $translation) {
                    $shown[] = new FieldChange($change->page, (string) $path, $lang, null, $translation);
                }
            }
        }

        return $shown;
    }

    /**
     * The Field changes of $set whose live value is no longer their `before`: the ones a Publish
     * would find conflicted, because the live Site moved under the set or someone edited it by hand.
     *
     * @return list<array{field: string, lang?: string, now: mixed}>
     */
    public function moved(ChangeSet $set): array
    {
        $pages = $this->pages();
        $moved = [];
        foreach ($set->changes as $change) {
            try {
                [$there, $now] = $pages->value($change, $this->schema->sourceLanguage());
            } catch (ContentError) {
                [$there, $now] = [false, null];
            }
            if (!$there || !Json::equal($now, $change->before)) {
                $moved[] = ['field' => $change->field] + ($change->lang === null ? [] : ['lang' => $change->lang]) + ['now' => $now];
            }
        }

        return $moved;
    }

    /** The newest seq in the Change log. */
    public function head(): int
    {
        return $this->log()->head();
    }

    /**
     * Writes $set with $edits in place of its changes, or deletes it when none are left, once they are
     * sound. Runs under the Site lock.
     *
     * @param list<FieldChange> $held the set's changes so far, or the start of a new Page's
     * @param list<Edit> $edits
     * @return Saved
     */
    private function saved(string $author, string $page, ?ChangeSet $set, array $held, array $edits): array
    {
        $new = self::newPageIn($held, $page);
        [$changes, $problems] = $new === null ? $this->stamped($page, $held, $edits) : $this->folded($page, $new, $edits);
        if ($problems === []) {
            $problems = $this->treeProblems($changes);
        }
        if ($problems === []) {
            foreach ($this->publish->problemsOf($changes) as $problem) {
                // A new Page fills up over many autosaves. Publish still refuses it while a required Field is empty.
                if ($new === null || $problem['message'] !== Field::REQUIRED) {
                    unset($problem['page']);
                    $problems[] = $problem;
                }
            }
        }
        if ($problems !== []) {
            return ['result' => 'invalid', 'problems' => $problems];
        }

        if ($changes === []) {
            if ($set !== null && !unlink("$this->changes/pending/$set->id.json")) {
                throw new \RuntimeException("Could not delete pending/$set->id.json.");
            }

            return ['result' => 'saved', 'changeSet' => null];
        }
        $next = $set?->edited($changes) ?? ChangeSet::editing(
            Ids::newChangeSet(),
            ChangeSet::siteFormat($this->changes),
            $author,
            TestHooks::now(),
            $this->log()->head(),
            $changes,
        );
        $this->files->replace("$this->changes/pending/$next->id.json", $next->toJson());

        return ['result' => 'saved', 'changeSet' => $next];
    }

    /**
     * $edits as Field changes on a live Page: a Field the set already holds keeps its `before`, and a
     * new one takes the live value. A change whose value is its `before` is no change.
     *
     * @param list<FieldChange> $held
     * @param list<Edit> $edits
     * @return array{list<FieldChange>, list<Problem>}
     */
    private function stamped(string $page, array $held, array $edits): array
    {
        $source = $this->schema->sourceLanguage();
        $byKey = [];
        foreach ($held as $change) {
            $byKey[self::key($change->field, $change->lang, $source)] = $change;
        }
        $deletes = array_filter($edits, static fn (array $edit) => $edit['field'] === '$page' && $edit['after'] === null) !== [];
        $pages = $this->pages();
        [$changes, $problems] = [[], self::twice($edits, $source)];
        foreach ($problems === [] ? $edits : [] as ['field' => $field, 'lang' => $lang, 'after' => $after]) {
            $at = ['field' => $field] + ($lang === null ? [] : ['lang' => $lang]);
            $refusal = match (true) {
                $field === '$page' && $after !== null => 'is set to null to delete the Page; a new Page is created with POST pages',
                $field === UrlTree::SLUG && ($lang === null || $lang === $source) => "is a slug in another language; the $source slug is the last segment of \$path",
                str_starts_with($field, '$') && !in_array($field, ['$page', '$path', UrlTree::SLUG], true) => 'is not a Field path',
                $deletes && !in_array($field, ['$page', '$path'], true) => 'changes on a Page that this Change set deletes',
                default => null,
            };
            if ($refusal !== null) {
                $problems[] = $at + ['message' => $refusal];
                continue;
            }
            $key = self::key($field, $lang, $source);
            $before = $byKey[$key]->before ?? null;
            if (!isset($byKey[$key])) {
                try {
                    [$there, $before] = $pages->value(new FieldChange($page, $field, $lang, null, $after), $source);
                } catch (ContentError $e) {
                    $problems[] = $at + ['message' => $e->getMessage()];
                    continue;
                }
                if (!$there) {
                    $problems[] = $at + ['message' => 'is not on the Page'];
                    continue;
                }
            }
            if ($field === UrlTree::SLUG) {
                $after = self::withSource($after, $before, $this->slugOf($page, $edits));
            }
            if (!Json::equal($before, $after)) {
                $changes[] = new FieldChange($page, $field, $lang, $before, $after);
            }
        }

        return [$changes, $problems];
    }

    /**
     * $edits on a Page the set creates, folded into its `$page` change: each Field and Translation is
     * set on the Page with every Field empty, and `$path` places it. No edits left discard the new Page.
     *
     * @param list<Edit> $edits
     * @return array{list<FieldChange>, list<Problem>}
     */
    private function folded(string $page, Page $new, array $edits): array
    {
        if ($edits === []) {
            return [[], []];
        }
        $source = $this->schema->sourceLanguage();
        $template = $this->schema->template($new->template) ?? throw new ContentError("$page uses the Template $new->template, which the Schema does not declare.");
        $fields = new \stdClass();
        foreach ($template->toDump()['fields'] as $field) {
            $fields->{$field['name']} = null;
        }
        $translations = new \stdClass();
        [$path, $problems] = [null, self::twice($edits, $source)];
        $translated = [];
        foreach ($problems === [] ? $edits : [] as ['field' => $field, 'lang' => $lang, 'after' => $after]) {
            $at = ['field' => $field] + ($lang === null ? [] : ['lang' => $lang]);
            if ($field === '$path' && $lang === null) {
                $path = $after;
                continue;
            }
            if ($lang !== null && $lang !== $source) {
                $translated[] = [$lang, $field, $after, $at];
                continue;
            }
            if (str_starts_with($field, '$')) {
                $problems[] = $at + ['message' => 'is not a Field path on a new Page, which its $page change holds whole'];
                continue;
            }
            try {
                $parsed = FieldPath::parse($field);
                if (!property_exists($fields, $parsed->field)) {
                    throw new ContentError("$parsed->field is not a Field of the Template $template->name");
                }
                $fields->{$parsed->field} = $parsed->write($fields->{$parsed->field}, $after);
            } catch (ContentError $e) {
                $problems[] = ['field' => $field, 'message' => $e->getMessage()];
            }
        }
        if ($path === null && $problems === []) {
            $problems[] = ['field' => '$path', 'message' => 'places the new Page; an autosave of a new Page always sends it'];
        }
        $slug = is_string($path) ? self::lastSegment($path) : null;
        foreach ($translated as [$lang, $field, $after, $at]) {
            if ($after === null) {
                continue;
            }
            $translations->{$lang} ??= new \stdClass();
            $translations->{$lang}->{$field} = $field === UrlTree::SLUG ? self::withSource($after, null, $slug) : $after;
        }
        if ($problems !== []) {
            return [[], $problems];
        }
        $after = (object) ['format' => $new->format, 'id' => $page, 'template' => $new->template, 'status' => $new->status, 'fields' => $fields];
        if (get_object_vars($translations) !== []) {
            $after->translations = $translations;
        }

        return [[new FieldChange($page, '$page', null, null, $after), new FieldChange($page, '$path', null, null, $path)], []];
    }

    /**
     * What keeps the set's `$path` and `$slug` changes from going live, each with a `code` the panel
     * words for the person: a slug that is no URL segment (`slug`), a path the webspace or a language
     * uses (`reservedPath`) or under the home Page (`underHome`), each reason a move cannot run (TreeChanges),
     * and a URL another Page has (`urlClash`).
     *
     * @param list<FieldChange> $changes
     * @return list<Problem>
     */
    private function treeProblems(array $changes): array
    {
        $problems = [];
        foreach ($changes as $change) {
            if ($change->field === '$path' && is_string($change->after)) {
                $unreachable = Pages::isPath($change->after) ? UrlTree::unreachable($change->after, $this->schema->translationLanguages()) : 'is not lower-case URL segments joined by /';
                if ($unreachable !== null) {
                    $code = match (true) {
                        !Pages::isPath($change->after) => 'slug',
                        str_starts_with($change->after, 'home/') => 'underHome',
                        default => 'reservedPath',
                    };
                    $problems[] = ['field' => '$path', 'code' => $code, 'message' => $unreachable];
                }
            }
            $slug = $change->field === UrlTree::SLUG && $change->after instanceof \stdClass ? $change->after->value ?? null : null;
            if ($change->field === UrlTree::SLUG && $change->after !== null && !(is_string($slug) && preg_match(UrlTree::SEGMENT, $slug) === 1)) {
                $problems[] = ['field' => UrlTree::SLUG, 'lang' => (string) $change->lang, 'code' => 'slug', 'message' => 'a slug is lower-case letters and digits joined by single hyphens'];
            }
        }
        if ($problems !== []) {
            return $problems;
        }
        try {
            $tree = TreeChanges::of($changes);
        } catch (ContentError $e) {
            return [['field' => '$page', 'message' => $e->getMessage()]];
        }
        foreach ($tree->conflicts($this->pages()) as $conflict) {
            $reason = $conflict['reason'] ?? 'taken';
            $problems[] = ['field' => $reason === 'hasChildren' ? '$page' : '$path', 'code' => $reason, 'message' => "cannot move: $reason"];
        }
        if ($problems !== []) {
            return $problems;
        }
        foreach (UrlState::of($this->content, $this->schema)->clashesAfter($changes) as $clash) {
            unset($clash['page']);
            $problems[] = ['code' => 'urlClash'] + $clash;
        }

        return $problems;
    }

    /**
     * A slug Translation with a `source`: the one it is sent with, else the one it had, else the hash
     * of the source-language slug. A slug names a Page, so its source is never compared.
     */
    private static function withSource(mixed $after, mixed $before, ?string $slug): mixed
    {
        if (!$after instanceof \stdClass || property_exists($after, 'source')) {
            return $after;
        }
        $source = $before instanceof \stdClass && is_string($before->source ?? null) ? $before->source : Translations::source($slug);

        return (object) ['value' => $after->value ?? null, 'source' => $source];
    }

    /**
     * The source-language slug the Page has once $edits apply: the last segment of its `$path`.
     *
     * @param list<Edit> $edits
     */
    private function slugOf(string $page, array $edits): ?string
    {
        foreach ($edits as ['field' => $field, 'after' => $after]) {
            if ($field === '$path' && is_string($after)) {
                return self::lastSegment($after);
            }
        }
        $path = $this->pages()->pathOf($page);

        return $path === null ? null : self::lastSegment($path);
    }

    private static function lastSegment(string $path): string
    {
        return substr($path, (int) strrpos("/$path", '/'));
    }

    /**
     * A Field sent twice in one autosave.
     *
     * @param list<Edit> $edits
     * @return list<Problem>
     */
    private static function twice(array $edits, string $source): array
    {
        [$seen, $problems] = [[], []];
        foreach ($edits as ['field' => $field, 'lang' => $lang]) {
            $key = self::key($field, $lang, $source);
            if (isset($seen[$key])) {
                $problems[] = ['field' => $field] + ($lang === null ? [] : ['lang' => $lang]) + ['message' => 'is changed twice; a Change set holds one change per Field'];
            }
            $seen[$key] = true;
        }

        return $problems;
    }

    /**
     * The path and Page that $set creates for $page, when it does.
     *
     * @return ?array{string, Page}
     */
    private static function newPage(ChangeSet $set, string $page): ?array
    {
        $new = self::newPageIn($set->changes, $page);
        if ($new === null) {
            return null;
        }
        foreach ($set->changes as $change) {
            if ($change->page === $page && $change->field === '$path' && is_string($change->after)) {
                return [$change->after, $new];
            }
        }

        return null;
    }

    /** @param list<FieldChange> $changes */
    private static function newPageIn(array $changes, string $page): ?Page
    {
        foreach ($changes as $change) {
            if ($change->page === $page && $change->field === '$page' && $change->before === null && $change->after !== null) {
                return Page::fromDecoded($change->after, "$page \$page");
            }
        }

        return null;
    }

    /** @return \Generator<ChangeSet> every pending Change set, as it reads now */
    private function sets(): \Generator
    {
        foreach (glob("$this->changes/pending/cs_*.json") ?: [] as $file) {
            $json = @file_get_contents($file);
            // Gone since the listing: published or emptied.
            if ($json !== false) {
                yield ChangeSet::fromJson($json, 'pending/' . basename($file), $this->schema->sourceLanguage());
            }
        }
    }

    /** One Field change per (field, lang), where the source language and no language are the same. */
    private static function key(string $field, ?string $lang, string $source): string
    {
        return ($lang ?? $source) . " $field";
    }

    private function pages(): Pages
    {
        return new Pages($this->content, $this->files);
    }

    private function log(): ChangeLog
    {
        return new ChangeLog("$this->changes/log", $this->files);
    }
}
