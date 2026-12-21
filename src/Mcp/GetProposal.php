<?php

declare(strict_types=1);

namespace Leporello\Mcp;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
use Leporello\Changes\ChangeSet;
use Leporello\Content\Ids;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Render\UrlTree;
use Leporello\SiteFiles;
use Leporello\Users\AssistantToken;
use Leporello\Users\AssistantTokens;

/**
 * `get_proposal`: where one Proposal stands, so the Assistant can answer "ist das durch?". It shows
 * the Proposals of every token of the caller's account, as get_site does, and no one else's.
 */
final readonly class GetProposal implements Tool
{
    public function __construct(private SiteFiles $site) {}

    public function definition(): array
    {
        return [
            'name' => 'get_proposal',
            'title' => 'Get a proposal',
            'description' => 'Shows where one of your proposals stands: proposed (waiting for review), approved (accepted, goes live at publishAt), '
                . 'conflicted (someone changed the same fields since; a person resolves it), rejected (with the reviewer\'s reason, if they gave one) or live (with its seq in the change log). '
                . 'Call it when the user asks whether a proposal went through.',
            'inputSchema' => JsonSchema::object(['id' => ['type' => 'string', 'description' => 'The proposal\'s id (cs_…), from propose_change or get_site']]),
            'outputSchema' => self::outputSchema(),
            'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
        ];
    }

    public function call(\stdClass $arguments, AssistantToken $caller): array
    {
        [$set, $seq] = $this->find($arguments->id ?? null, $caller);

        return $this->shown($set, $seq);
    }

    /** @return array<string, mixed> */
    public static function outputSchema(): array
    {
        $string = ['type' => 'string'];

        return JsonSchema::object([
            'id' => $string,
            'status' => ['type' => 'string', 'enum' => ['proposed', 'approved', 'conflicted', 'rejected', 'live']],
            'note' => JsonSchema::nullable($string),
            'publishAt' => JsonSchema::nullable($string),
            'revertAt' => JsonSchema::nullable($string),
            'reviewUrl' => $string,
            'seq' => JsonSchema::nullable(['type' => 'integer']),
            'conflicts' => ['type' => 'array', 'items' => JsonSchema::object(['page' => $string, 'field' => $string, 'now' => JsonSchema::any(), 'reason' => $string], ['reason'])],
            'reason' => JsonSchema::nullable($string),
            'changes' => ['type' => 'array', 'items' => JsonSchema::object([
                'page' => $string,
                'field' => $string,
                'lang' => $string,
                'label' => $string,
                'before' => JsonSchema::any(),
                'after' => JsonSchema::any(),
            ], ['lang'])],
        ]);
    }

    /**
     * The caller's Proposal $id as it stands: pending, or live with its seq. Another person's reads as
     * if it did not exist.
     *
     * @return array{ChangeSet, ?int}
     * @throws ToolError
     */
    public function find(mixed $id, AssistantToken $caller): array
    {
        if (!is_string($id) || !Ids::isChangeSet($id)) {
            throw new ToolError('id is the id of a proposal, cs_ and 26 characters, as propose_change returned it.');
        }
        $changes = "{$this->site->content}/.changes";
        $json = @file_get_contents("$changes/pending/$id.json");
        $log = new ChangeLog("$changes/log", new AtomicFiles("$changes/tmp"));
        $seq = $json === false ? $log->seqOf($id) : null;
        try {
            $set = match (true) {
                $json !== false => ChangeSet::fromJson($json, "pending/$id.json", $this->site->schema()->sourceLanguage()),
                $seq !== null => $log->changeSet($seq),
                default => null,
            };
        } catch (ContentError) {
            $set = null;
        }
        $authors = array_map(static fn (AssistantToken $token): string => $token->author(), AssistantTokens::of($this->site)->ofAccount($caller->accountId));
        if ($set === null || !in_array($set->author, $authors, true)) {
            throw new ToolError("No Proposal $id of yours.");
        }

        return [$set, $seq];
    }

    /** @return array<string, mixed> what get_proposal and publish_proposal answer */
    public function shown(ChangeSet $set, ?int $seq): array
    {
        $schema = $this->site->schema();
        $content = $this->site->content;
        $proposal = Proposal::ofChangeSet($schema, new Pages($content, new AtomicFiles("$content/.changes/tmp")), $set);
        $conflicts = $set->conflicts();

        return [
            'id' => $set->id,
            'status' => $set->status,
            'note' => $set->note(),
            'publishAt' => $set->publishAt(),
            'revertAt' => $set->revertAt(),
            'reviewUrl' => UrlTree::of($this->site)->origin . ProposeChange::REVIEW_PATH . $set->id,
            'seq' => $seq,
            'conflicts' => $set->status === 'conflicted' && is_array($conflicts) ? $conflicts : [],
            'reason' => $set->reason(),
            'changes' => $proposal->shown(),
        ];
    }
}
