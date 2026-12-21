<?php

declare(strict_types=1);

namespace Leporello\Changes;

/**
 * A link that shows the whole Site with one unpublished Change set applied. Its token is never
 * stored; the record sits in a file named by the token's hash.
 */
final readonly class PreviewLink
{
    /**
     * @param string $changeSet the ID of the Change set it shows
     * @param string $author who made it, as a Change set names its author (`user:<account ID>`)
     * @param int $expiresAt Unix seconds
     */
    public function __construct(
        public string $id,
        public string $changeSet,
        public string $author,
        public string $createdAt,
        public int $expiresAt,
    ) {}

    /** @return array{id: string, createdAt: string, expiresAt: string} what the panel lists; never the token or its hash */
    public function toJson(): array
    {
        return ['id' => $this->id, 'createdAt' => $this->createdAt, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $this->expiresAt)];
    }
}
