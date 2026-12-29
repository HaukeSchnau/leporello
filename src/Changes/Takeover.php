<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\Content\Ids;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Schema\Site;
use Leporello\TestHooks;

/**
 * A colleague's draft becomes someone else's own, to finish or publish. Whoever may change everything in it may do it, as they may publish it.
 *
 * An editor has one draft per record, so a draft that meets one takes in what the other changes elsewhere. Where both
 * changed the same, neither is overwritten: that part stays the colleague's draft. A colleague who loses a draft keeps
 * the record of it under its old ID for 30 days, which tells them, and tells a tab they still have open.
 *
 * A draft is of one record, so what a colleague wrote about a photo is taken over at the photo, and stays theirs when
 * someone takes their draft of a Page that shows it.
 */
final readonly class Takeover
{
    public function __construct(private Publish $publish, private EditingChangeSets $sets, private Site $schema) {}

    /**
     * Makes the draft $id the draft of $author, with the preview links to it. Asked again after a lost answer, it says
     * that it is, and what the colleague has left of it now.
     *
     * @return array{result: 'taken', record: string, from: string, left: ?ChangeSet}|array{result: 'gone'|'same'|'unfit'}
     *     `left` is what stays with the colleague, under an ID made of $id; `same` when that is all of it, `unfit` when the two make no sound draft together
     */
    public function __invoke(string $author, string $id): array
    {
        return $this->publish->hold(function () use ($author, $id): array {
            $draft = $this->sets->draft($id);
            $record = $draft?->record();
            if ($draft === null || $record === null) {
                $taken = $this->sets->taken($id, $author);
                $left = $taken === null ? null : $this->sets->draft(Ids::from($id, 'left'));

                return $taken === null ? ['result' => 'gone'] : ['result' => 'taken', 'record' => (string) $taken->record(), 'from' => $taken->author, 'left' => $left?->author === $taken->author ? $left : null];
            }
            $this->publish->demand($draft->changes);
            if ($draft->author === $author) {
                return ['result' => 'taken', 'record' => $record, 'from' => $author, 'left' => null];
            }
            $own = $this->sets->own($author, $record);
            if ($own === null) {
                $next = $draft->handedTo(Ids::newChangeSet(), $author, TestHooks::now());
                $left = [];
            } else {
                [$changes, $left] = $this->joined($own, $draft);
                if (Json::equal(self::json($changes), self::json($own->changes)) && $left !== []) {
                    return ['result' => 'same'];
                }
                if (!$this->isSound($changes, $own, $draft)) {
                    return ['result' => 'unfit'];
                }
                $next = $own->edited($changes, TestHooks::now())->with($draft);
            }
            $rest = $left === [] ? null : $draft->leftWith(Ids::from($id, 'left'), $left);
            $this->publish->pending()->together([$next, ...($rest === null ? [] : [$rest]), $draft->takenBy($author, TestHooks::now())], follow: [$id, $next->id]);

            return ['result' => 'taken', 'record' => $record, 'from' => $draft->author, 'left' => $rest];
        });
    }

    /**
     * The changes of $own with those of $draft that touch nothing in it, and those that do.
     *
     * @return array{list<FieldChange>, list<FieldChange>}
     */
    private function joined(ChangeSet $own, ChangeSet $draft): array
    {
        [$changes, $left] = [$own->changes, []];
        $deletes = $this->deletesItsRecord($own) || $this->deletesItsRecord($draft);
        foreach ($draft->changes as $change) {
            $touching = array_values(array_filter($own->changes, fn (FieldChange $other): bool => $deletes || $this->touch($change, $other)));
            if ($touching === []) {
                $changes[] = $change;
            } elseif (count($touching) === 1 && self::isAt($change, $touching[0]) && Json::equal($change->after, $touching[0]->after)) {
                // Both want the same.
                continue;
            } elseif (str_ends_with($change->field, '/$order') && $touching[0]->field === $change->field && self::addsOrRemoves($draft, $change)) {
                // Its Sections come along, each behind the one it follows there. Where only one of the two moved others
                // as well, that row holds. Two rows are nothing to choose from here, so the colleague keeps theirs.
                $order = (int) array_search($touching[0], $changes, true);
                [$row, $beside] = self::moves($touching[0]) || !self::moves($change) ? [$touching[0], $change] : [$change, $touching[0]];
                $changes[$order] = $touching[0]->withAfter(ChangeSet::orderedOnto($row, $beside->after, [...$own->changes, ...$draft->changes])->after);
                if (self::moves($touching[0]) && self::moves($change) && self::row($touching[0]->after, $change->after) !== self::row($change->after, $touching[0]->after)) {
                    $left[] = $change;
                }
            } else {
                $left[] = $change;
            }
        }
        usort($changes, static fn (FieldChange $a, FieldChange $b): int => ($a->page !== $own->record()) <=> ($b->page !== $own->record()));


        return [self::ordered($changes), self::ordered($left)];
    }

    /**
     * The changes of one draft, whose rows name the Sections there are with it.
     *
     * @param list<FieldChange> $changes
     * @return list<FieldChange>
     */
    private static function ordered(array $changes): array
    {
        $rows = array_map(static fn (FieldChange $change): FieldChange => str_ends_with($change->field, '/$order') ? ChangeSet::orderedOnto($change, $change->before, $changes) : $change, $changes);

        return array_values(array_filter($rows, static fn (FieldChange $change): bool => !Json::equal($change->before, $change->after)));
    }

    /** Whether an order puts Sections that were there before into another row, besides those that come and go. */
    private static function moves(FieldChange $order): bool
    {
        return self::row($order->before, $order->after) !== self::row($order->after, $order->before);
    }

    /** @return list<string> the Sections of the row $of that are in $in as well */
    private static function row(mixed $of, mixed $in): array
    {
        $ids = static fn (mixed $row): array => array_filter(is_array($row) ? $row : [], is_string(...));

        return array_values(array_intersect($ids($of), $ids($in)));
    }

    /** Whether two changes are of one value, or one is of what the other lies in. */
    private function touch(FieldChange $a, FieldChange $b): bool
    {
        return $a->page === $b->page && (
            self::isAt($a, $b)
            || ($a->field === $b->field && ($a->lang ?? $this->schema->sourceLanguage()) === ($b->lang ?? $this->schema->sourceLanguage()))
            || str_starts_with($a->field, "$b->field/")
            || str_starts_with($b->field, "$a->field/")
            || $a->field === '$media' || $b->field === '$media'
        );
    }

    private static function isAt(FieldChange $a, FieldChange $b): bool
    {
        return [$a->page, $a->field, $a->lang] === [$b->page, $b->field, $b->lang];
    }

    /** Whether $set deletes the Page or file it is on, which is one thing with everything else in it. */
    private function deletesItsRecord(ChangeSet $set): bool
    {
        return array_filter($set->changes, static fn (FieldChange $change): bool => $change->page === $set->record() && $change->after === null && in_array($change->field, ['$page', '$path', '$media'], true)) !== [];
    }

    private static function addsOrRemoves(ChangeSet $set, FieldChange $order): bool
    {
        $stack = preg_quote(substr($order->field, 0, -strlen('$order')), '~');

        return array_filter($set->changes, static fn (FieldChange $change): bool => $change->page === $order->page && preg_match("~\A{$stack}se_[^/]+\z~", $change->field) === 1) !== [];
    }

    /**
     * Whether the two together break no rule that neither breaks alone, such as an end before its start.
     *
     * @param list<FieldChange> $changes
     */
    private function isSound(array $changes, ChangeSet $own, ChangeSet $draft): bool
    {
        return array_diff($this->problems($changes), $this->problems($own->changes), $this->problems($draft->changes)) === [];
    }

    /**
     * @param list<FieldChange> $changes
     * @return list<string>
     */
    private function problems(array $changes): array
    {
        try {
            return array_map(static fn (array $problem): string => Json::encode($problem), $this->publish->problemsOf($changes));
        } catch (ContentError $e) {
            return [$e->getMessage()];
        }
    }

    /**
     * @param list<FieldChange> $changes
     * @return list<array<string, mixed>>
     */
    private static function json(array $changes): array
    {
        return array_map(static fn (FieldChange $change): array => $change->toJson(), $changes);
    }
}
