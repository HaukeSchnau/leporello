<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\Content\Ids;
use Leporello\ContentError;
use Leporello\Mail\Mailer;
use Leporello\Mail\Message;
use Leporello\Schema\Site;
use Leporello\SiteFiles;
use Leporello\Users\Account;
use Leporello\Users\Accounts;
use Leporello\Users\AssistantTokens;

/**
 * Publishes what is due, for the wake-up, the cron tick and `leporello due`, and mails the author of
 * each set that turned out conflicted. A set conflicts in one run only, since a conflicted set is no
 * longer scheduled, so its author gets one mail. The mails go out after the run and the answer: a slow
 * or broken mailbox holds up neither, and the panel shows the conflict whether a mail arrived or not.
 *
 * @phpstan-import-type Answer from Publish
 */
final readonly class DueRun
{
    private function __construct(private SiteFiles $site, private Site $schema, private Publish $publish) {}

    public static function of(SiteFiles $site): self
    {
        $schema = $site->schema();

        return new self($site, $schema, Publish::of($site, $schema));
    }

    /** @return array{applied: list<Answer>, nextWakeUp: ?string} as Publish::due() answers */
    public function __invoke(): array
    {
        $due = $this->publish->due();
        foreach ($due['applied'] as $answer) {
            if ($answer['result'] !== 'conflicted') {
                continue;
            }
            try {
                $message = $this->message($answer['id']);
                if ($message !== null) {
                    Mailer::of($this->site)->sendAfterTheAnswer($message);
                }
            } catch (\Throwable $e) {
                error_log("Leporello: no mail about the conflict of {$answer['id']}: {$e->getMessage()}");
            }
        }

        return $due;
    }

    /** The mail about the conflicted set $id, or null when its author has no active account. */
    private function message(string $id): ?Message
    {
        $sets = new EditingChangeSets($this->site->content, $this->schema, $this->publish);
        $config = $this->site->config();
        $clock = new WallClock($config->zone);
        $scheduled = new Scheduled($this->site->content, $this->schema, $clock, $this->publish, $sets);
        $set = array_column($scheduled->all(), null, 'id')[$id] ?? throw new ContentError('it is no longer scheduled');
        $account = $this->account($scheduled->authorOf($set));
        if ($account === null) {
            return null;
        }
        $title = $sets->titleOf($set);
        $on = $title === null ? '' : " an „{$title}“";
        $when = $clock->show((string) $set->publishAt(), 'd.m.Y \u\m H:i \U\h\r');
        [$subject, $what] = $set->isScheduledRevert()
            ? ['Eine geplante Änderung wurde nicht zurückgenommen', "deine geplante Änderung$on sollte am $when wieder zurückgenommen werden. Jemand hat dieselben Felder inzwischen geändert, deshalb ist alles online geblieben, wie es war."]
            : ['Eine geplante Änderung ist nicht online gegangen', "deine geplante Änderung$on sollte am $when online gehen. Jemand hat dieselben Felder inzwischen geändert, deshalb ist nichts davon online gegangen."];

        return new Message($account->email, $subject, <<<TEXT
            Hallo,

            $what

            Im Panel entscheidest du, welche Fassung gilt:

            {$config->origin()}/panel/#/geplant
            TEXT);
    }

    /** The person behind an author: the account itself, or the one an Assistant works for. */
    private function account(string $author): ?Account
    {
        [$kind, $id] = explode(':', $author, 2) + [1 => ''];
        if ($kind === 'mcp' && Ids::isToken($id)) {
            $id = AssistantTokens::of($this->site)->accountOf($id) ?? '';
        }

        return in_array($kind, ['user', 'mcp'], true) && Ids::isAccount($id) ? Accounts::of($this->site)->find($id) : null;
    }
}
