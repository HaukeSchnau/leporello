<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * The fixture Site with one Area, its news, and the three people a Site can have: Anna looks after the accounts, Ben
 * may change everything, and Rita writes news. Uses Webspace, FirstAdmin, PanelClient and SecondFactorLogin.
 */
trait NewsRoom
{
    private const string BEN = 'ben@backstube-moewe.test';
    private const string RITA = 'rita@backstube-moewe.test';
    private const string THEIR_PASSWORD = 'Roggen und Dinkel 42';

    /** A piece of news, with a photo of its own. */
    private const string OFEN = 'pg_01JFQ9FEN00000000000000000';
    private const string OFEN_PHOTO = 'md_01JFQB0FEN0000000000000000';
    /** A Page that is not online. */
    private const string HIDDEN = 'pg_01JFQ9GEHE1M00000000000000';
    /** The photo on the Brotbackkurs. */
    private const string KURS_PHOTO = 'md_01JFQB00000000000000000000';

    /** @var array<string, array{cookie: string, csrf: string}> the session of each role */
    private array $as = [];

    /** @var array<string, string> the account of each role */
    private array $ids = [];

    private function startServer(): void
    {
        $schema = $this->release() . '/site/schema.php';
        file_put_contents($schema, str_replace("    ->templates(\n", <<<'PHP'
                ->templates(
                    Template::make('neuigkeit', 'Neuigkeit')->area('Neues', new: 'Neue Nachricht', icon: 'news')->newestFirst('datum')->fields(
                        $titel(),
                        Date::make('datum', 'Datum')->required()->default('today'),
                        Link::make('merkblatt', 'Merkblatt'),
                        Image::make('foto', 'Foto'),
                    ),

            PHP, (string) file_get_contents($schema)));
        file_put_contents($this->release() . '/site/templates/neuigkeit.php', "<?php /** @var \Site\NeuigkeitPage \$page */ ?>\n<!doctype html><html lang=\"de\"><head><title>x</title></head><body><h1><?= \$page->title ?></h1></body></html>\n");
        [$exitCode, $stdout] = $this->leporello(['build']);
        Assert::assertSame(0, $exitCode, $stdout);
        $this->writePage('ofen', self::OFEN, 'neuigkeit', 'listed', ['title' => 'Neuer Ofen', 'datum' => '2027-01-20', 'foto' => self::OFEN_PHOTO]);
        $this->writePage('entwurf', self::HIDDEN, 'seite', 'draft', ['title' => 'Geheime Pläne']);
        $this->copyPhoto(self::KURS_PHOTO, self::OFEN_PHOTO, 'Der Ofen');
        $this->startWebspace();
    }

    /** Everyone logs in. */
    private function openNewsRoom(): void
    {
        $this->ids['admin'] = $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->as['admin'] = $this->logIn();
        foreach (['editor' => self::BEN, 'areas' => self::RITA] as $role => $email) {
            $made = self::body($this->api('POST', 'accounts', ['email' => $email, 'role' => $role]));
            $this->ids[$role] = self::text($made, 'account', 'id');
            Assert::assertSame($role, self::text($made, 'account', 'role'));
            $set = $this->request('POST', '/panel/api/password', ['Content-Type' => 'application/json'], (string) json_encode(['token' => self::text($made, 'link', 'token'), 'password' => self::THEIR_PASSWORD]));
            Assert::assertSame(200, $set['status'], $set['body']);
            $this->as[$role] = self::sessionOf($set);
        }
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $login
     * @return array{cookie: string, csrf: string}
     */
    private static function sessionOf(array $login): array
    {
        return ['cookie' => explode(';', $login['headers']['set-cookie'])[0], 'csrf' => self::text(self::decode($login['body']), 'csrf')];
    }

    /**
     * @template T
     * @param 'admin'|'editor'|'areas' $role
     * @param \Closure(): T $do
     * @return T
     */
    private function being(string $role, \Closure $do): mixed
    {
        [$was, $this->anna] = [$this->anna, $this->as[$role]];
        try {
            return $do();
        } finally {
            $this->anna = $was;
        }
    }

    /**
     * A draft of whoever is logged in.
     *
     * @param array<string, mixed> $after
     * @return string its ID
     */
    private function draftOn(string $record, array $after, int $rev = 0): string
    {
        $saved = $this->api('PUT', $this->at($record) . '/change-set', ['rev' => $rev, 'changes' => array_map(static fn (string $field, mixed $value): array => ['field' => $field, 'after' => $value], array_keys($after), $after)]);
        Assert::assertSame(200, $saved['status'], $saved['body']);

        return self::text(self::body($saved), 'changeSet', 'id');
    }

    private function publishDraftOn(string $record, int $rev = 1): string
    {
        // An upload may have made the draft, so the tab reads it first.
        $this->api('GET', $this->at($record) . '/change-set');
        $live = $this->api('POST', $this->at($record) . '/change-set/publish', ['rev' => $rev]);
        Assert::assertSame(200, $live['status'], $live['body']);

        return self::text(self::body($live), 'id');
    }

    private function at(string $record): string
    {
        return (str_starts_with($record, 'md_') ? 'media/' : 'pages/') . $record;
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $answer */
    private static function assertNotTheirs(array $answer, string $message = ''): void
    {
        Assert::assertSame([403, 'notYours'], [$answer['status'], self::decode($answer['body'])['code'] ?? null], "$message {$answer['body']}");
    }

    /** @param array<string, mixed> $fields */
    private function writePage(string $path, string $id, string $template, string $status, array $fields): void
    {
        mkdir("$this->site/content/$path", recursive: true);
        file_put_contents("$this->site/content/$path/page.json", json_encode(['format' => 2, 'id' => $id, 'template' => $template, 'status' => $status, 'fields' => $fields], JSON_THROW_ON_ERROR));
    }

    private function copyPhoto(string $from, string $to, string $title): void
    {
        mkdir("$this->site/media/$to");
        foreach (glob("$this->site/media/$from/*") ?: [] as $file) {
            copy($file, "$this->site/media/$to/" . basename($file));
        }
        $record = self::decode((string) file_get_contents("$this->site/media/$to/media.json"));
        $fields = is_array($record['fields'] ?? null) ? $record['fields'] : [];
        file_put_contents("$this->site/media/$to/media.json", json_encode(['id' => $to, 'fields' => ['title' => $title] + $fields] + $record, JSON_THROW_ON_ERROR));
    }

    /** @param array<mixed> $in */
    private static function text(array $in, string ...$keys): string
    {
        $value = $in;
        foreach ($keys as $key) {
            Assert::assertIsArray($value);
            $value = $value[$key] ?? null;
        }
        Assert::assertIsString($value, (string) json_encode($in));

        return $value;
    }

    /** @return list<array<mixed>> */
    private static function rows(mixed $rows): array
    {
        Assert::assertIsArray($rows);

        return array_values(array_filter($rows, is_array(...)));
    }
}
