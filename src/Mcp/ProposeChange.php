<?php

declare(strict_types=1);

namespace Leporello\Mcp;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeSet;
use Leporello\Changes\Publish;
use Leporello\Content\Ids;
use Leporello\Content\Pages;
use Leporello\Render\UrlTree;
use Leporello\SiteFiles;
use Leporello\TestHooks;
use Leporello\Users\AssistantToken;
use Leporello\Users\NotYours;

/**
 * `propose_change`: one reviewable Proposal of up to 50 operations, written as a pending Change set
 * with the status `proposed`. Live Content stays as it is until a person accepts it. Every value is
 * checked against the Schema and the live Site the way Publish checks it, and every problem comes
 * back in one list, each at the argument it sits at; then nothing is written.
 */
final readonly class ProposeChange implements Tool
{
    public const int MAX_OPERATIONS = 50;

    /** The panel page where a person reviews a Proposal, which PanelBundle opens. */
    public const string REVIEW_PATH = '/panel/vorschlaege/';

    private const array ARGUMENTS = ['note', 'changes', 'publishAt', 'revertAt'];
    private const int NOTE_LENGTH = 200;

    public function __construct(private SiteFiles $site) {}

    public function definition(): array
    {
        $schema = $this->site->schema();
        $dump = $schema->toDump();
        $string = ['type' => 'string'];
        $page = ['type' => 'string', 'description' => 'The page\'s id (pg_…) or path, from get_site'];
        $version = ['type' => 'string', 'description' => 'The version get_page gave with the page'];
        $sections = ['type' => 'string', 'description' => 'The sections field, such as inhalt; leave it out when the page has one'];
        $after = ['type' => 'string', 'description' => 'The id of the section to place it after, $start for the top or $end for the bottom'];
        $fields = ['type' => 'object', 'description' => 'Field values by name, as get_schema describes them. Rich text is Markdown. Leave out ids of new list items and embeds'];
        $time = static fn (string $what): array => ['type' => 'string', 'description' => "$what, as a date and time with its offset, such as 2027-12-20T00:00:00+01:00"];

        return [
            'name' => 'propose_change',
            'title' => 'Propose a change',
            'description' => 'Proposes changes to the website as one Proposal, which a person reviews and accepts or rejects; nothing goes live before that. '
                . 'Hand the user the message from the result: it holds the reviewUrl. Make one Proposal per coherent edit, with a short German note for the reviewer. '
                . 'Read a page with get_page first and give its version with each change of it; when the page changed since, nothing is proposed. Each change is one operation. set changes a field by the path get_page shows; with lang it sets that translation. A list is set as one value: keep each item\'s id. '
                . 'add_section, remove_section and move_section change the sections of a page, and create_page adds a page. Rich text is Markdown, limited to what the field allows. '
                . 'Every problem comes back in one list; fix them all and call again.',
            'inputSchema' => JsonSchema::object([
                'note' => ['type' => 'string', 'maxLength' => self::NOTE_LENGTH, 'description' => 'One German sentence for the reviewer, such as "Osterbacken als neuer Termin"'],
                'changes' => ['type' => 'array', 'minItems' => 1, 'maxItems' => self::MAX_OPERATIONS, 'items' => ['anyOf' => [
                    self::operation('set', [
                        'page' => $page,
                        'version' => $version,
                        'field' => ['type' => 'string', 'description' => 'A field path from get_page, such as title, inhalt/se_…/titel or inhalt/se_…/$variant'],
                        'lang' => ['type' => 'string', 'enum' => [$schema->sourceLanguage(), ...$schema->translationLanguages()], 'description' => 'Leave it out for the source language'],
                        'value' => ['description' => 'The new value; null empties the field'] + JsonSchema::any(),
                    ], ['lang']),
                    self::operation('add_section', [
                        'page' => $page,
                        'version' => $version,
                        'field' => $sections,
                        'type' => ['type' => 'string', 'enum' => self::names($dump['sectionTypes'])],
                        'variant' => $string,
                        'tone' => ['type' => 'string', 'description' => 'Leave it out for a section type without tones, which takes the tone of its page'],
                        'fields' => $fields,
                        'after' => $after + ['default' => '$end'],
                    ], ['field', 'after', 'tone']),
                    self::operation('remove_section', ['page' => $page, 'version' => $version, 'field' => $sections, 'section' => $string], ['field']),
                    self::operation('move_section', ['page' => $page, 'version' => $version, 'field' => $sections, 'section' => $string, 'after' => $after], ['field']),
                    self::operation('create_page', [
                        'template' => ['type' => 'string', 'enum' => array_values(array_filter(self::names($dump['templates']), fn (string $template): bool => $this->site->access?->mayCreate($template) !== false))],
                        'path' => ['type' => 'string', 'description' => 'Where the page goes, such as termine/osterbacken'],
                        'fields' => $fields,
                        'translations' => ['type' => 'object', 'description' => 'Translations by language, then by field path, such as {"en": {"title": "Easter baking", "$slug": "easter-baking"}}; $slug is the page\'s URL segment in that language'],
                    ], ['translations']),
                ]]],
                'publishAt' => $time('Once accepted, go live at this time'),
                'revertAt' => $time('Undo the changes again at this time, such as after holiday opening hours'),
            ], ['publishAt', 'revertAt']),
            'outputSchema' => JsonSchema::object([
                'id' => $string,
                'status' => ['type' => 'string', 'enum' => ['proposed']],
                'note' => $string,
                'publishAt' => JsonSchema::nullable($string),
                'revertAt' => JsonSchema::nullable($string),
                'reviewUrl' => $string,
                'changes' => ['type' => 'array', 'items' => JsonSchema::object([
                    'page' => $string,
                    'field' => $string,
                    'lang' => $string,
                    'label' => $string,
                    'before' => JsonSchema::any(),
                    'after' => JsonSchema::any(),
                ], ['lang'])],
                'message' => $string,
            ]),
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
        ];
    }

    public function call(\stdClass $arguments, AssistantToken $caller): array
    {
        $schema = $this->site->schema();
        $content = $this->site->content;
        $files = new AtomicFiles("$content/.changes/tmp");
        $pages = new Pages($content, $files);
        $proposal = new Proposal($schema, $pages, ChangeSet::siteFormat("$content/.changes"), $this->site->now());

        $unknown = array_diff(array_keys(get_object_vars($arguments)), self::ARGUMENTS);
        if ($unknown !== []) {
            $proposal->problem('', 'propose_change takes note, changes, publishAt and revertAt, not ' . implode(', ', $unknown));
        }
        $note = $arguments->note ?? null;
        if (!is_string($note) || trim($note) === '' || mb_strlen($note) > self::NOTE_LENGTH) {
            $proposal->problem('note', 'one sentence for the person who reviews the Proposal, at most ' . self::NOTE_LENGTH . ' characters');
        }
        [$publishAt, $revertAt] = $this->schedule($arguments, $proposal);

        $operations = $arguments->changes ?? null;
        $count = is_array($operations) ? count($operations) : 0;
        if (!is_array($operations) || $count < 1 || $count > self::MAX_OPERATIONS) {
            $proposal->problem('changes', '1 to ' . self::MAX_OPERATIONS . " operations, got $count; split the work into several Proposals");
        } else {
            foreach (array_values($operations) as $i => $operation) {
                // Asked before anything is read of the Page, since a problem would tell what is on it.
                $id = $operation instanceof \stdClass && is_string($operation->page ?? null) ? $pages->idOf($operation->page) : null;
                if ($id !== null && $this->site->access?->mayChange($id) === false) {
                    throw new NotYours("The person may not change the Page $id.");
                }
                $proposal->add($i, $operation);
            }
        }
        $changes = $proposal->changes();
        if ($changes !== []) {
            $publish = Publish::of($this->site, $schema);
            // Before a problem tells something of a file that is not theirs to use.
            $publish->demand($changes);
            $proposal->locate([...$publish->problemsOf($changes), ...$publish->clashesAfter($changes)]);
        } elseif ($proposal->problems() === []) {
            $proposal->problem('changes', 'change nothing: every value is already as given');
        }
        if ($proposal->problems() !== [] || !is_string($note)) {
            $lines = array_map(static fn (array $problem): string => '- ' . ($problem['at'] === '' ? '' : $problem['at'] . (isset($problem['label']) ? " ({$problem['label']})" : '') . ': ') . $problem['message'], $proposal->problems());

            throw new ToolError("Nothing was proposed. Fix these and call propose_change again:\n" . implode("\n", $lines));
        }

        Publish::of($this->site, $schema)->demand($changes);
        $id = Ids::newChangeSet();
        $set = ChangeSet::proposed($id, ChangeSet::siteFormat("$content/.changes"), $caller->author(), TestHooks::now(), trim($note), $publishAt, $revertAt, $changes);
        // A fresh ID needs no lock: nobody else writes this file.
        if (!$files->create("$content/.changes/pending/$id.json", $set->toJson())) {
            throw new \RuntimeException("pending/$id.json exists already.");
        }
        $reviewUrl = UrlTree::of($this->site)->origin . self::REVIEW_PATH . $id;

        return [
            'id' => $id,
            'status' => 'proposed',
            'note' => trim($note),
            'publishAt' => $publishAt,
            'revertAt' => $revertAt,
            'reviewUrl' => $reviewUrl,
            'changes' => $proposal->shown(),
            'message' => "Ich habe deinen Vorschlag gespeichert. Auf der Website ändert sich erst etwas, wenn du ihn freigibst: $reviewUrl" . $this->when($publishAt, $revertAt),
        ];
    }

    /**
     * `publishAt` and `revertAt` in UTC, each in the future and the revert after the publish.
     *
     * @return array{?string, ?string}
     */
    private function schedule(\stdClass $arguments, Proposal $proposal): array
    {
        $times = [];
        foreach (['publishAt', 'revertAt'] as $key) {
            $given = $arguments->{$key} ?? null;
            if ($given === null) {
                $times[$key] = null;
                continue;
            }
            try {
                $time = is_string($given) && preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?(Z|[+-]\d\d:\d\d)\z/', $given) === 1 ? new \DateTimeImmutable($given) : null;
            } catch (\Exception) {
                $time = null;
            }
            // DateTime rolls 2027-02-30 over to March; a real time reads back as it was written.
            if ($time === null || !is_string($given) || $time->format('Y-m-d\TH:i') !== substr($given, 0, 16)) {
                $proposal->problem($key, 'a date and time with its offset, such as 2027-12-20T00:00:00+01:00');
                $times[$key] = null;
                continue;
            }
            if ($time->getTimestamp() <= TestHooks::time()) {
                $proposal->problem($key, 'must be in the future');
            }
            $times[$key] = $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        }
        [$publishAt, $revertAt] = [$times['publishAt'], $times['revertAt']];
        if ($publishAt !== null && $revertAt !== null && $revertAt <= $publishAt) {
            $proposal->problem('revertAt', 'must come after publishAt');
        }

        return [$publishAt, $revertAt];
    }

    /**
     * The input schema of one operation, told apart by `op`.
     *
     * @param array<string, mixed> $properties
     * @param list<string> $optional
     * @return array<string, mixed>
     */
    private static function operation(string $name, array $properties, array $optional = []): array
    {
        return JsonSchema::object(['op' => ['type' => 'string', 'const' => $name], ...$properties], $optional);
    }

    /** @return list<string> the names in one part of the Schema dump, such as its templates */
    public static function names(mixed $byName): array
    {
        return $byName instanceof \stdClass ? array_map(strval(...), array_keys(get_object_vars($byName))) : [];
    }

    /** When a scheduled Proposal goes live and is undone, in the Site's time zone. */
    private function when(?string $publishAt, ?string $revertAt): string
    {
        $zone = $this->site->config()->zone;
        $local = static fn (string $time): string => (new \DateTimeImmutable($time))->setTimezone($zone)->format('d.m.Y \u\m H:i \U\h\r');

        return match (true) {
            $publishAt !== null && $revertAt !== null => " Nimmt ihn jemand an, geht er am {$local($publishAt)} live und wird am {$local($revertAt)} wieder zurückgenommen.",
            $publishAt !== null => " Nimmt ihn jemand an, geht er am {$local($publishAt)} live.",
            $revertAt !== null => " Nimmt ihn jemand an, wird er am {$local($revertAt)} wieder zurückgenommen.",
            default => '',
        };
    }
}
