<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * Preview links, one file each in `storage/preview-links/`, named by the SHA-256 of the token. The file holds the
 * token as well, so the panel can show the link while it lives: whoever can read the file reads the draft beside it anyway.
 *
 * A link lives for 7 days, until it is revoked, and only while its Change set is still a draft or an
 * open Proposal: publishing the set, discarding or rejecting it ends every link to it without touching the links' files.
 * A link to a person's draft of a Page names the Page too, and one of the drafts that made it up when the link was made.
 */
final readonly class PreviewLinks
{
    public const int DAYS = 7;

    /** `lpv_` and 128 random bits in URL-safe base64. */
    private const string FORMAT = '/\Alpv_[A-Za-z0-9_-]{22}\z/';

    private function __construct(
        private string $folder,
        private Pending $pending,
        private AtomicFiles $files,
    ) {}

    public static function of(SiteFiles $site): self
    {
        return new self($site->storage('preview-links'), Pending::in($site->content, $site->schema()->sourceLanguage()), new AtomicFiles($site->storage('tmp')));
    }

    /** Those of the Site whose `content/` folder is $content, which are none when it has no folder for them. */
    public static function beside(string $content, Pending $pending): self
    {
        $storage = dirname($content) . '/storage';

        return new self("$storage/preview-links", $pending, new AtomicFiles("$storage/tmp"));
    }

    /** @param ?string $record the Page, for a link to $author's draft of it, of which $set is a part */
    public function create(ChangeSet $set, string $author, ?string $record = null): PreviewLink
    {
        $this->prune();
        $secret = 'lpv_' . rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        $now = TestHooks::time();
        $link = new PreviewLink(Ids::new('pv'), $set->id, $author, gmdate('Y-m-d\TH:i:s\Z', $now), $now + self::DAYS * 86400, $secret, $record);
        $this->write("$this->folder/" . hash('sha256', $secret) . '.json', $link);

        return $link;
    }

    /**
     * The link a token opens and the Change set it shows, unless the token is unknown, revoked or
     * expired, or its set went live or was discarded.
     *
     * @return ?array{PreviewLink, ChangeSet}
     */
    public function open(string $secret): ?array
    {
        if (preg_match(self::FORMAT, $secret) !== 1) {
            return null;
        }
        $link = self::read("$this->folder/" . hash('sha256', $secret) . '.json');
        $set = $link === null ? null : $this->living($link);

        return $link === null || $set === null ? null : [$link, $set];
    }

    /**
     * @param string ...$changeSets a Change set, or the parts of a draft of the Page $record
     * @return list<PreviewLink> the living links to it, oldest first
     */
    public function to(?string $record, string ...$changeSets): array
    {
        $links = array_values(array_filter($this->all(), fn (PreviewLink $link): bool => self::isTo($link, $record, $changeSets) && $this->living($link) !== null));
        usort($links, static fn (PreviewLink $a, PreviewLink $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);

        return $links;
    }

    /** Revokes the link $id to what to() takes. False when there is no such link. */
    public function revoke(string $id, ?string $record, string ...$changeSets): bool
    {
        foreach ($this->all() as $file => $link) {
            if ($link->id === $id && self::isTo($link, $record, $changeSets)) {
                return unlink($file);
            }
        }

        return false;
    }

    /**
     * Whether $link shows one of $changeSets, for the Page $record if it names a Page: what a person wrote about a photo
     * is part of their draft of every Page that shows it, and a link shows one of those Pages.
     *
     * @param array<string> $changeSets
     */
    private static function isTo(PreviewLink $link, ?string $record, array $changeSets): bool
    {
        return in_array($link->changeSet, $changeSets, true) && ($link->record === null || $link->record === $record);
    }

    /**
     * Ends the links that $author made to a Change set that $isOver says they may no longer show, one that is discarded and could come back too.
     *
     * @param \Closure(string): bool $isOver by the Change set's ID
     */
    public function endOf(string $author, \Closure $isOver): void
    {
        foreach ($this->all() as $file => $link) {
            if ($link->author === $author && $isOver($link->changeSet)) {
                @unlink($file);
            }
        }
    }

    /** Has the links to the draft $from show the draft $to, into which someone took it over. */
    public function follow(string $from, string $to): void
    {
        foreach ($this->all() as $file => $link) {
            if ($link->changeSet === $from) {
                $this->write($file, new PreviewLink($link->id, $to, $link->author, $link->createdAt, $link->expiresAt, $link->token, $link->record));
            }
        }
    }

    private function write(string $file, PreviewLink $link): void
    {
        $this->files->replace($file, Json::encode([
            'id' => $link->id,
            'changeSet' => $link->changeSet,
            'author' => $link->author,
            'createdAt' => $link->createdAt,
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $link->expiresAt),
        ] + ($link->token === null ? [] : ['token' => $link->token]) + ($link->record === null ? [] : ['record' => $link->record])));
    }

    /** The Change set a link shows, while the link lives. */
    private function living(PreviewLink $link): ?ChangeSet
    {
        if (TestHooks::time() >= $link->expiresAt) {
            return null;
        }
        try {
            $set = $this->pending->get($link->changeSet);
        } catch (ContentError) {
            return null;
        }

        return $set !== null && ($set->isDraft() || $set->isOpenProposal()) ? $set : null;
    }

    /** Deletes the files of links that no longer live, so the folder holds only living ones. */
    private function prune(): void
    {
        foreach ($this->all() as $file => $link) {
            if ($this->living($link) === null) {
                @unlink($file);
            }
        }
    }

    /** @return array<string, PreviewLink> every link by its file */
    private function all(): array
    {
        $links = [];
        foreach (glob("$this->folder/*.json") ?: [] as $file) {
            $link = self::read($file);
            if ($link !== null) {
                $links[$file] = $link;
            }
        }

        return $links;
    }

    private static function read(string $file): ?PreviewLink
    {
        $bytes = @file_get_contents($file);
        $record = is_string($bytes) ? json_decode($bytes) : null;
        if (!$record instanceof \stdClass) {
            return null;
        }
        $fields = [$record->id ?? null, $record->changeSet ?? null, $record->author ?? null, $record->createdAt ?? null, $record->expiresAt ?? null];
        if (array_filter($fields, is_string(...)) !== $fields || !Ids::isChangeSet((string) $fields[1])) {
            return null;
        }
        /** @var array{string, string, string, string, string} $fields */
        $expiresAt = strtotime($fields[4]);

        return $expiresAt === false ? null : new PreviewLink($fields[0], $fields[1], $fields[2], $fields[3], $expiresAt, is_string($record->token ?? null) ? $record->token : null, is_string($record->record ?? null) ? $record->record : null);
    }
}
