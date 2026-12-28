<?php

declare(strict_types=1);

namespace Leporello\Users;

use Leporello\SiteFiles;

/** Who a Change set's `author` or `approvedBy` is, by the name colleagues know them by. */
final class People
{
    /** What the CLI or `adopt` did, as whoever looks after the Site uses them: the panel says "wer eure Website betreut" of them elsewhere too. */
    public const string NOBODY = 'Website-Betreuung';

    /** @var array<string, array{id: ?string, name: string}> */
    private array $known = [];

    private function __construct(private readonly SiteFiles $site) {}

    public static function of(SiteFiles $site): self
    {
        return new self($site);
    }

    /**
     * The person behind $author, with their account's ID: the account itself, whatever its status, or the one an
     * Assistant works for. What the schedule or the CLI did has no person.
     *
     * @return array{id: ?string, name: string}
     */
    public function who(string $author): array
    {
        return $this->known[$author] ??= $this->look($author);
    }

    /** @return array{id: ?string, name: string} */
    private function look(string $author): array
    {
        [$kind, $id] = explode(':', $author, 2) + [1 => ''];
        if ($kind !== 'user' && $kind !== 'mcp') {
            return ['id' => null, 'name' => $kind === 'schedule' ? 'Zeitplan' : self::NOBODY];
        }
        $account = Accounts::of($this->site)->entryOf($kind === 'mcp' ? AssistantTokens::of($this->site)->accountOf($id) ?? '' : $id)?->account;

        return $account === null ? ['id' => null, 'name' => 'Unbekannt'] : ['id' => $account->id, 'name' => $account->displayName()];
    }
}
