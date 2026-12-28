<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: what is deleted lies in the trash, and comes back where it was, or says why not and what works. */
final class TrashApiTest extends TestCase
{
    use FirstAdmin;
    use PanelClient;
    use PublishedSets;
    use SecondFactorLogin;
    use TestImages;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string TERMINE = 'pg_01JFQ9TERM0000000000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testADeletedPageComesBackAtItsOldAddress(): void
    {
        $file = $this->read(self::KURS_FILE);
        $this->delete(self::KURS, 'termine/brotbackkurs');
        self::assertSame(410, $this->get('/termine/brotbackkurs/')['status']);

        [$item] = $this->trash();
        self::assertSame([self::KURS, 'page', 'Brotbackkurs', 'termine/brotbackkurs', 0], [$item['record'], $item['kind'], $item['title'], $item['path'], $item['below']]);
        $back = $this->bringBack(self::KURS);

        self::assertSame([200, 'live', 'termine/brotbackkurs'], [$back['status'], $back['body']['result'], $back['body']['path']]);
        self::assertSame($file, $this->read(self::KURS_FILE), 'Byte for byte.');
        self::assertSame(200, $this->get('/termine/brotbackkurs/')['status']);
        self::assertSame([], $this->trash());
        self::assertSame(404, $this->bringBack(self::KURS)['status'], 'A second click brings nothing back twice.');
        self::assertSame([], $this->pendingFiles());
    }

    public function testAPageBringsThePhotoItShowedAlong(): void
    {
        $photo = $this->photoOnKurs();
        $this->publishSet('user:x', [...$this->deletion(self::KURS, 'termine/brotbackkurs'), [$photo, '$media', $this->pageAsJson("media/$photo/media.json"), null]]);
        self::assertEqualsCanonicalizing([self::KURS, $photo], array_column($this->trash(), 'record'));

        self::assertSame('live', $this->bringBack(self::KURS)['body']['result']);

        self::assertFileExists("$this->site/media/$photo/media.json");
        self::assertSame([], $this->trash());
    }

    public function testAFileComesBackByItselfAndIsGoneFromTheTrashOnceItsBytesAre(): void
    {
        $photo = $this->import('sommerfest');
        self::assertSame(0, $this->leporello(['media:delete', $photo])[0]);
        self::assertSame(['image', 'sommerfest'], [$this->trash()[0]['kind'], $this->trash()[0]['title']]);
        $thumbnail = $this->trash()[0]['thumbnail'];
        self::assertIsString($thumbnail);
        self::assertStringStartsWith("/panel/api/media/$photo/file?name=", $thumbnail, 'No visitor gets it, so it has the address that needs a session.');
        self::assertSame('live', $this->bringBack($photo)['body']['result']);
        self::assertFileExists("$this->site/media/$photo/media.json");

        self::assertSame(0, $this->leporello(['media:delete', $photo])[0]);
        self::assertSame(0, $this->leporello(['redact', $photo, '$file', 'Anfrage'])[0]);

        self::assertSame([], $this->trash());
    }

    public function testWhatLayBelowComesBackWithThePageWhenAskedFor(): void
    {
        $this->delete(self::KURS, 'termine/brotbackkurs');
        $this->delete(self::TERMINE, 'termine');
        self::assertSame([self::TERMINE => 1, self::KURS => 0], array_column($this->trash(), 'below', 'record'));

        $back = $this->bringBack(self::TERMINE, ['below' => true]);

        self::assertSame(2, $back['body']['count']);
        self::assertSame([200, 200], [$this->get('/termine/')['status'], $this->get('/termine/brotbackkurs/')['status']]);
    }

    public function testAPageWhosePageAboveIsDeletedTooOffersBothOrTheTop(): void
    {
        $this->delete(self::KURS, 'termine/brotbackkurs');
        $this->delete(self::TERMINE, 'termine');

        $refused = $this->bringBack(self::KURS);

        self::assertSame([409, 'noParent', [['way' => 'above', 'name' => 'Termine'], ['way' => 'top', 'path' => 'brotbackkurs']]], [$refused['status'], $refused['body']['code'], $refused['body']['offers']]);
        self::assertSame([], $this->pendingFiles(), 'A refusal leaves nothing behind.');
        self::assertSame(2, $this->bringBack(self::KURS, ['way' => 'above'])['body']['count']);
        self::assertSame([200, 200], [$this->get('/termine/')['status'], $this->get('/termine/brotbackkurs/')['status']]);
    }

    public function testAPageWhosePageAboveMovedComesBackBelowItsNewPlace(): void
    {
        $this->delete(self::KURS, 'termine/brotbackkurs');
        $this->publishSet('user:x', [[self::TERMINE, '$path', 'termine', 'kurse']]);

        self::assertSame(['way' => 'moved', 'name' => 'Termine', 'path' => 'kurse/brotbackkurs'], ((array) $this->bringBack(self::KURS)['body']['offers'])[0] ?? null);

        self::assertSame('kurse/brotbackkurs', $this->bringBack(self::KURS, ['way' => 'moved'])['body']['path']);
        self::assertSame(200, $this->get('/kurse/brotbackkurs/')['status']);
        self::assertSame(301, $this->get('/termine/brotbackkurs/')['status'], 'Its old address leads there.');
    }

    public function testAPageWhoseAddressIsTakenOffersAnother(): void
    {
        $this->delete(self::KURS, 'termine/brotbackkurs');
        $this->publishSet('user:x', [[self::KONTAKT, '$path', 'kontakt', 'termine/brotbackkurs']]);

        $refused = $this->bringBack(self::KURS)['body'];

        self::assertSame(['taken', [['way' => 'address', 'path' => 'termine/brotbackkurs-2']]], [$refused['code'], $refused['offers']]);
        self::assertSame('termine/brotbackkurs-2', $this->bringBack(self::KURS, ['way' => 'address'])['body']['path']);
        self::assertSame(200, $this->get('/termine/brotbackkurs-2/')['status']);
    }

    public function testAPageThatLacksSomethingByNowComesBackAsADraft(): void
    {
        $photo = $this->photoOnKurs();
        $this->publishSet('user:x', [...$this->deletion(self::KURS, 'termine/brotbackkurs'), [$photo, '$media', $this->pageAsJson("media/$photo/media.json"), null]]);
        self::assertSame(0, $this->leporello(['redact', $photo, '$file', 'Anfrage'])[0]);

        $refused = $this->bringBack(self::KURS)['body'];
        self::assertSame(['incomplete', [['way' => 'draft']]], [$refused['code'], $refused['offers']]);
        $back = $this->bringBack(self::KURS, ['way' => 'draft']);

        self::assertSame([200, 'draft', 1], [$back['status'], $back['body']['result'], $back['body']['gone']]);
        self::assertSame(410, $this->get('/termine/brotbackkurs/')['status'], 'A draft is not online.');
        $open = self::body($this->api('GET', 'pages/' . self::KURS));
        self::assertTrue($open['created'] ?? null);
        self::assertSame('draftExists', $this->bringBack(self::KURS, ['way' => 'draft'])['body']['code']);
    }

    public function testADraftBringsTheDeletedFilesItStillHasAlong(): void
    {
        $photo = $this->photoOnKurs();
        $plan = $this->import('lageplan', 50);
        $this->publishSet('user:x', [[self::KURS, 'anmeldung', $this->live('anmeldung'), $plan]]);
        $files = array_map(fn (string $id): array => [$id, '$media', $this->pageAsJson("media/$id/media.json"), null], [$photo, $plan]);
        $this->publishSet('user:x', [...$this->deletion(self::KURS, 'termine/brotbackkurs'), ...$files]);
        self::assertSame(0, $this->leporello(['redact', $photo, '$file', 'Anfrage'])[0]);

        $back = $this->bringBack(self::KURS, ['way' => 'draft']);

        self::assertSame([200, 'draft'], [$back['status'], $back['body']['result']]);
        self::assertFileExists("$this->site/media/$plan/media.json");
        $page = self::body($this->api('GET', 'pages/' . self::KURS))['page'] ?? null;
        self::assertIsArray($page);
        self::assertIsArray($page['fields']);
        self::assertSame([null, $plan], [$page['fields']['bild'], $page['fields']['anmeldung']]);
    }

    private function delete(string $page, string $path): void
    {
        $this->publishSet('user:x', $this->deletion($page, $path));
    }

    /** @return list<array{0: string, 1: string, 2: mixed, 3: mixed}> */
    private function deletion(string $page, string $path): array
    {
        return [[$page, '$page', $this->pageAsJson("content/$path/page.json"), null], [$page, '$path', $path, null]];
    }

    private function photoOnKurs(): string
    {
        $photo = $this->import('sommerfest');
        $this->publishSet('user:x', [[self::KURS, 'bild', $this->live('bild'), $photo]]);

        return $photo;
    }

    /** @param int<1, max> $width */
    private function import(string $name, int $width = 40): string
    {
        file_put_contents("$this->site/$name.jpg", self::photo($width, 30));
        [$exitCode, $stdout] = $this->leporello(['media:import', "$name.jpg"]);
        self::assertSame(0, $exitCode, $stdout);
        $media = self::decode($stdout)['media'];
        self::assertIsString($media);

        return $media;
    }

    /** @return list<array<mixed>> */
    private function trash(): array
    {
        $answer = $this->api('GET', 'trash');
        self::assertSame(200, $answer['status'], $answer['body']);
        $trash = self::body($answer)['trash'];
        self::assertIsArray($trash);

        return array_values(array_map(static function (mixed $item): array {
            self::assertIsArray($item);

            return $item;
        }, $trash));
    }

    /**
     * @param array<string, mixed> $how
     * @return array{status: int, body: array<mixed>}
     */
    private function bringBack(string $record, array $how = []): array
    {
        $answer = $this->api('POST', "trash/$record", $how === [] ? new \stdClass() : $how);

        return ['status' => $answer['status'], 'body' => self::body($answer)];
    }
}
