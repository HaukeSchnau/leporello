<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Json;

/**
 * The `$page` and `$path` changes of one Change set: the Pages it creates, moves and deletes in the URL tree.
 *
 * A Page exists exactly when its `$page` and its `$path` are both set. Creating one sets both from `null`,
 * deleting one sets both to `null`, and a move changes `$path` alone. A move carries the Page's child Pages
 * with it, as one `rename` of its folder, so their `$path` changes by the same prefix without a change of
 * their own.
 *
 * The apply order comes from the changes alone, so recovery replays a log entry exactly as Publish ran it:
 * creates and moves first, shallowest target first, then deletes, deepest first. Each step is one `rename`.
 * A step whose Page is already where it should be is skipped, and so is one whose Page is not as the Change
 * set found it: someone edited it by hand between a crash and its recovery, and that edit stays.
 *
 * @phpstan-type Conflict array{page: string, field: string, now: mixed, reason?: string}
 */
final readonly class TreeChanges
{
    /**
     * @param list<array{string, string}> $placements page ID and `$path` after, in apply order
     * @param list<string> $deletions page IDs, in apply order
     * @param array<string, Page> $created page ID => the Page its `$page` creates
     * @param array<string, ?string> $from page ID => `$path` before
     * @param array<string, mixed> $deleted page ID => the Page its `$page` deletes, as `page.json` decodes
     */
    private function __construct(
        private array $placements,
        private array $deletions,
        private array $created,
        private array $from,
        private array $deleted,
    ) {}

    /** @param list<FieldChange> $changes */
    public static function of(array $changes): self
    {
        $pages = $paths = [];
        foreach ($changes as $change) {
            if ($change->field !== '$page' && $change->field !== '$path') {
                continue;
            }
            if ($change->lang !== null) {
                throw new ContentError("$change->page $change->field carries no lang.");
            }
            if ($change->field === '$page') {
                $pages[$change->page] = isset($pages[$change->page]) ? throw new ContentError("$change->page has two \$page changes.") : $change;
            } else {
                $paths[$change->page] = isset($paths[$change->page]) ? throw new ContentError("$change->page has two \$path changes.") : $change;
            }
        }

        $created = $deleted = [];
        foreach ($pages as $id => $change) {
            if (($change->before === null) === ($change->after === null)) {
                throw new ContentError("$id \$page: a \$page change creates a Page (before null) or deletes one (after null).");
            }
            $page = Page::fromJson(Json::encode($change->before ?? $change->after), "$id \$page");
            if ($page->id !== $id) {
                throw new ContentError("$id \$page holds the Page $page->id.");
            }
            if (!isset($paths[$id])) {
                throw new ContentError("$id: a Change set that creates or deletes a Page changes its \$page and its \$path together.");
            }
            if ($change->before === null) {
                $created[$id] = $page;
            } else {
                $deleted[$id] = $change->before;
            }
        }

        $placements = $deletions = $from = [];
        foreach ($paths as $id => $change) {
            foreach ([$change->before, $change->after] as $path) {
                if (!($path === null || (is_string($path) && Pages::isPath($path)))) {
                    throw new ContentError("$id \$path: a path is null or lower-case URL segments joined by /.");
                }
            }
            if ($change->before === null && $change->after === null) {
                throw new ContentError("$id \$path: before and after are both null.");
            }
            $page = $pages[$id] ?? null;
            $paired = $change->before !== null && $change->after !== null
                ? $page === null
                : $page !== null && ($page->before === null) === ($change->before === null) && ($page->after === null) === ($change->after === null);
            if (!$paired) {
                throw new ContentError("$id: a Change set that creates or deletes a Page changes its \$page and its \$path together.");
            }
            $from[$id] = is_string($change->before) ? $change->before : null;
            if (is_string($change->after)) {
                $placements[] = [$id, $change->after];
            } elseif (is_string($change->before)) {
                $deletions[] = [$id, $change->before];
            }
        }

        usort($placements, static fn (array $a, array $b) => [self::depth($a[1]), $a[1]] <=> [self::depth($b[1]), $b[1]]);
        usort($deletions, static fn (array $a, array $b) => [self::depth($b[1]), $a[1]] <=> [self::depth($a[1]), $b[1]]);

        return new self($placements, array_column($deletions, 0), $created, $from, $deleted);
    }

    /** Whether this Change set creates or deletes the Page, which leaves no place for a Field change on it. */
    public function createsOrDeletes(string $page): bool
    {
        return isset($this->created[$page]) || in_array($page, $this->deletions, true);
    }

    /**
     * Runs the steps against the URL tree as it is, once every `before` matched, and lists each step that
     * cannot run. Nothing is written.
     *
     * - `taken`: something already sits at the target path, even a Page this Change set moves away.
     * - `insideItself`: the target lies inside the Page's own folder.
     * - `noParent`: the target's parent is neither `content/`, nor a Page, nor a folder that holds one when the step runs.
     * - `hasChildren`: a deleted Page still has child Pages when the step runs.
     * - `displaced`: a later move carries the Page away from its target.
     *
     * @return list<Conflict>
     */
    public function conflicts(Pages $pages): array
    {
        $tree = $pages->paths();
        $conflicts = [];
        $conflict = static fn (string $id, string $reason) => ['page' => $id, 'field' => '$path', 'now' => $pages->pathOf($id), 'reason' => $reason];

        foreach ($this->placements as [$id, $after]) {
            $now = $tree[$id] ?? null;
            if ($now === $after) {
                // A colleague moved it there since, which its `before` says.
                continue;
            }
            $parent = self::parent($after);
            $reason = match (true) {
                $pages->occupied($after) || in_array($after, $tree, true) => 'taken',
                $now !== null && str_starts_with($after, "$now/") => 'insideItself',
                $parent !== null && array_filter($tree, static fn (string $path): bool => str_starts_with("$path/", "$parent/")) === [] => 'noParent',
                default => null,
            };
            if ($reason !== null) {
                $conflicts[] = $conflict($id, $reason);
                continue;
            }
            foreach ($tree as $child => $path) {
                if ($now !== null && str_starts_with($path, "$now/")) {
                    $tree[$child] = $after . substr($path, strlen($now));
                }
            }
            $tree[$id] = $after;
        }

        foreach ($this->deletions as $id) {
            $now = $tree[$id] ?? '';
            if (array_filter($tree, static fn (string $path) => str_starts_with($path, "$now/")) !== []) {
                $conflicts[] = $conflict($id, 'hasChildren');
                continue;
            }
            unset($tree[$id]);
        }

        if ($conflicts === []) {
            foreach ($this->placements as [$id, $after]) {
                if ($tree[$id] !== $after) {
                    $conflicts[] = $conflict($id, 'displaced');
                }
            }
        }

        return $conflicts;
    }

    /**
     * The Pages as the steps would leave them, worked out in memory for a preview. A move carries the
     * Page's child Pages along, as apply() does; nothing checks for conflicts, which Publish still does.
     *
     * @param array<int|string, Page> $pages by path in `content/`
     * @return array<int|string, Page> by path in `content/`, in path order
     */
    public function after(array $pages): array
    {
        $byId = $tree = [];
        foreach ($pages as $path => $page) {
            $byId[$page->id] = $page;
            $tree[$page->id] = (string) $path;
        }
        foreach ($this->placements as [$id, $after]) {
            $now = $tree[$id] ?? null;
            foreach ($now === null ? [] : $tree as $child => $path) {
                if (str_starts_with($path, "$now/")) {
                    $tree[$child] = $after . substr($path, strlen((string) $now));
                }
            }
            $byId[$id] ??= $this->created[$id] ?? null;
            $tree[$id] = $after;
        }
        foreach ($this->deletions as $id) {
            unset($tree[$id]);
        }

        $after = [];
        foreach ($tree as $id => $path) {
            $page = $byId[$id] ?? null;
            if ($page !== null) {
                $after[$path] ??= $page;
            }
        }
        ksort($after, SORT_STRING);

        return $after;
    }

    /**
     * Idempotent per step: a Page already at its target, or already gone, is done. A step runs only on
     * what conflicts() let through: a Page where the set found it, or where an earlier step carried it,
     * onto a free place, and to delete, one that is unchanged and has no child Pages.
     */
    public function apply(Pages $pages): void
    {
        $from = $this->from;
        foreach ($this->placements as [$id, $after]) {
            $now = $pages->pathOf($id);
            if ($now !== $after) {
                $parent = self::parent($after);
                if ($now !== $from[$id] || $pages->occupied($after) || ($parent !== null && !$pages->occupied($parent))) {
                    continue;
                }
                $now === null ? $pages->create($after, $this->created[$id]) : $pages->move($now, $after);
            }
            foreach ($from as $child => $path) {
                if ($path !== null && $from[$id] !== null && str_starts_with($path, "$from[$id]/")) {
                    $from[$child] = $after . substr($path, strlen($from[$id]));
                }
            }
        }
        foreach ($this->deletions as $id) {
            $now = $pages->pathOf($id);
            $hasChildren = array_filter($pages->paths(), static fn (string $path): bool => str_starts_with($path, "$now/")) !== [];
            if ($now !== null && $now === $from[$id] && !$hasChildren && Json::equal($pages->decoded($id), $this->deleted[$id])) {
                $pages->delete($now);
            }
        }
    }

    private static function depth(string $path): int
    {
        return substr_count($path, '/');
    }

    private static function parent(string $path): ?string
    {
        $slash = strrpos($path, '/');

        return $slash === false ? null : substr($path, 0, $slash);
    }
}
