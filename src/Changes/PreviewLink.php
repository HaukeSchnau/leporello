<?php

declare(strict_types=1);

namespace Leporello\Changes;

/**
 * A link that shows the whole Site with one unpublished Change set applied, or with a person's whole draft of a Page.
 * Its record sits in a file named by the hash of its token.
 */
final readonly class PreviewLink
{
    /**
     * @param string $changeSet the ID of the Change set it shows, or of a part of the draft it shows
     * @param ?string $record the Page whose draft it shows, as its author has it at the moment someone looks: with
     *     what they wrote about the files it shows. Null for a link to a Proposal, or from a release before 2027
     * @param string $author who made it, as a Change set names its author (`user:<account ID>`)
     * @param int $expiresAt Unix seconds
     * @param ?string $token what the link ends with, or null for one from a release that kept it nowhere
     */
    public function __construct(
        public string $id,
        public string $changeSet,
        public string $author,
        public string $createdAt,
        public int $expiresAt,
        public ?string $token,
        public ?string $record = null,
    ) {}

    /** @return array{id: string, createdAt: string, expiresAt: string} what the panel lists, besides the link itself */
    public function toJson(): array
    {
        return ['id' => $this->id, 'createdAt' => $this->createdAt, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $this->expiresAt)];
    }
}
