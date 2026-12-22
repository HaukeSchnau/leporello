<?php

declare(strict_types=1);

namespace Leporello\Mcp;

use Leporello\Changes\Publish;
use Leporello\ContentError;
use Leporello\SiteFiles;
use Leporello\Users\AssistantToken;

/**
 * `publish_proposal`, for tokens with the publish switch on: the token accepts its own Proposal, and
 * it goes live through the same Publish as the panel's accept. The log names the token as approving it.
 * Publishing it again answers what the first call did.
 */
final readonly class PublishProposal implements Tool
{
    public function __construct(private SiteFiles $site, private GetProposal $proposals) {}

    public function definition(): array
    {
        return [
            'name' => 'publish_proposal',
            'title' => 'Publish a proposal',
            'description' => 'Publishes one of your own proposals without a person reviewing it: it goes live at once, or at its publishAt. '
                . 'Only publish when the user asked for it to go live. Calling it again changes nothing and answers the same. '
                . 'A proposal that conflicts with a newer change, or that a person rejected, does not go live; get_proposal shows why.',
            'inputSchema' => JsonSchema::object(['id' => ['type' => 'string', 'description' => 'The id (cs_…) propose_change returned']]),
            'outputSchema' => GetProposal::outputSchema(),
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
        ];
    }

    public function call(\stdClass $arguments, AssistantToken $caller): array
    {
        [$set, $seq] = $this->proposals->find($arguments->id ?? null, $caller);
        $id = $set->id;
        if ($set->author !== $caller->author()) {
            throw new ToolError("$id was proposed by another of your Assistants, so only it may publish it. A person can accept it in the panel.");
        }
        if ($seq !== null) {
            return $this->proposals->shown($set, $seq);
        }
        try {
            $answer = Publish::of($this->site, $this->site->schema())->accept($id, $caller->author());
        } catch (ContentError $e) {
            throw new ToolError("Nothing was published: {$e->getMessage()}");
        }
        $problem = match ($answer['result']) {
            'live', 'already', 'approved' => null,
            'not-proposed' => match ($answer['status']) {
                'rejected' => 'a person rejected it' . ($set->reason() === null ? '.' : ': ' . $set->reason()),
                'conflicted' => 'it is in conflict with a newer change to the same fields. A person resolves the conflict in the panel.',
                'approved' => 'a person approved it already; it goes live at ' . $set->publishAt() . '.',
                default => "it is {$answer['status']}, not proposed.",
            },
            'conflicted' => 'someone changed the same fields since it was proposed, so it is now in conflict. A person resolves the conflict in the panel; get_proposal lists the fields.',
            'invalid' => "it no longer fits the site:\n" . implode("\n", array_map(static fn (array $problem): string => "- {$problem['page']} " . ($problem['field'] ?? '') . ": {$problem['message']}", $answer['problems'])),
            'format-mismatch' => 'Leporello was updated since it was proposed. Propose it again.',
            'missing', 'stale', 'revised' => 'it is gone.',
        };
        if ($problem !== null) {
            throw new ToolError("Nothing was published: $problem");
        }

        return $this->proposals->shown(...$this->proposals->find($id, $caller));
    }
}
