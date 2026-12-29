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
 * A link lives for 7 days, until it is revoked, and only while its Change set is still a draft or an open Proposal:
 * publishing the set, discarding or rejecting it ends every link to it without touching the links' files. A link to a
 * Page (`record`) is the Page's and its `author`'s, who is whoever has the draft now: it shows all they have open on
 * the Page, while they have something open there and the draft it was made of is still one, wherever that lies by
 * now. Listing, ending and opening a link ask the same question (isTo(), living()).
 */
final readonly class PreviewLinks
{
    public const int DAYS = 7;

    /** `lpv_` and 128 random bits in URL-safe base64. */
    private const string FORMAT = '/\Alpv_[A-Za-z0-9_-]{22}\z/';

    /** @param ?\Closure(string, string): ?ChangeSet $draftOf an author's draft of a Page as the panel shows it, for whoever opens or lists links */
    private function __construct(
        private string $folder,
        private Pending $pending,
        private AtomicFiles $files,
        private ?\Closure $draftOf = null,
    ) {}

    public static function of(SiteFiles $site): self
    {
        $schema = $site->schema();
        $sets = static fn (): EditingChangeSets => new EditingChangeSets($site->content, $schema, Publish::reading($site, $schema));

        return new self($site->storage('preview-links'), Pending::in($site->content, $schema->sourceLanguage()), new AtomicFiles($site->storage('tmp')), static fn (string $author, string $page): ?ChangeSet => $sets()->of($author, $page));
    }

    /** Those of the Site whose `content/` folder is $content, which are none when it has no folder for them. */
    public static function beside(string $content, Pending $pending): self
    {
        $storage = dirname($content) . '/storage';

        return new self("$storage/preview-links", $pending, new AtomicFiles("$storage/tmp"));
    }

    /** @param ?string $record the Page, for a link to $author's draft of it, of which $set is a part: the one a release before this shows */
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
     * @param string $to a Change set, or a Page
     * @param ?string $author whose draft of the Page
     * @return list<PreviewLink> the living links to it, oldest first
     */
    public function to(string $to, ?string $author = null): array
    {
        $links = array_values(array_filter($this->all(), fn (PreviewLink $link): bool => $this->isTo($link, $to, $author) && $this->living($link) !== null));
        usort($links, static fn (PreviewLink $a, PreviewLink $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);

        return $links;
    }

    /** Revokes the link $id to what to() takes. False when there is no such link. */
    public function revoke(string $id, string $to, ?string $author = null): bool
    {
        foreach ($this->all() as $file => $link) {
            if ($link->id === $id && $this->isTo($link, $to, $author)) {
                return unlink($file);
            }
        }

        return false;
    }

    /**
     * Whether $link is one to the Change set $to, or to $author's draft of the Page $to. One from before links knew
     * their Page shows the draft of the Page alone, by its ID.
     */
    private function isTo(PreviewLink $link, string $to, ?string $author): bool
    {
        return match (true) {
            $author === null => $link->changeSet === $to,
            $link->record === null => $this->pending->get($link->changeSet)?->isEditingOf($author, $to) === true,
            default => $link->record === $to && $link->author === $author,
        };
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

    /**
     * Has the links to the draft $from show the draft $to, into which someone took it over. A link to a Page is theirs
     * from then on: it shows what they have open on that Page.
     */
    public function follow(string $from, string $to): void
    {
        [$was, $now] = [$this->pending->get($from), $this->pending->get($to)];
        foreach ($this->all() as $file => $link) {
            $isOfThePage = $link->record !== null && $link->record === $now?->record() && $link->author === $was?->author;
            if ($link->changeSet === $from || $isOfThePage) {
                $this->write($file, new PreviewLink($link->id, $to, $link->record === null || $now === null ? $link->author : $now->author, $link->createdAt, $link->expiresAt, $link->token, $link->record));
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

    /** What a link shows, while the link lives: its Change set, or all that its author has open on its Page. */
    private function living(PreviewLink $link): ?ChangeSet
    {
        if (TestHooks::time() >= $link->expiresAt) {
            return null;
        }
        try {
            $set = $this->pending->get($link->changeSet);
            if ($set === null || !($set->isDraft() || $set->isOpenProposal())) {
                return null;
            }

            return $link->record === null || $this->draftOf === null ? $set : ($this->draftOf)($link->author, $link->record);
        } catch (ContentError) {
            return null;
        }
    }

    /** Deletes the files of links that no longer live, so the folder holds only living ones and none comes back with a later draft. */
    public function prune(): void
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
