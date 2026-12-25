<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: an address from before the Site ran on Leporello leads where `site/redirects.php` says. */
final class OldAddressTest extends TestCase
{
    use Webspace;
    use RedirectChanges;
    use OldAddresses;

    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string FILE = 'md_01JFQB00000000000000000000';

    public function testAnOldAddressLeadsToItsPageFileOrUrlInOneHop(): void
    {
        $this->redirectOldAddresses([
            '/impressum-2' => self::KONTAKT,
            '/kurse/Brot%20backen/' => self::KURS . '#anmeldung',
            '/2019/11' => self::TERMINE . '?jahr=2019#liste',
            '/Über-uns.html' => '/backstube/',
            '/wp-content/uploads/2019/flyer.pdf' => self::FILE,
            '/laden' => 'https://laden.example/start?von=alt',
            '/en/contact' => self::KONTAKT,
            '/?p=1003' => self::KURS,
            '/?page_id=7&lang=en' => self::TERMINE,
            '/index.php?id=12' => self::KONTAKT,
        ]);

        self::assertAnswer(301, '/kontakt/', $this->get('/impressum-2/'));
        self::assertAnswer(301, '/kontakt/', $this->get('/impressum-2'), 'Without its slash, still one hop.');
        self::assertAnswer(301, '/kontakt/?von=brief', $this->get('/impressum-2?von=brief'));
        self::assertAnswer(301, '/termine/brotbackkurs/#anmeldung', $this->get('/kurse/Brot%20backen'));
        self::assertAnswer(301, '/termine/brotbackkurs/?von=brief#anmeldung', $this->get('/kurse/Brot%20backen?von=brief'));
        self::assertAnswer(301, '/termine/?jahr=2019&von=brief#liste', $this->get('/2019/11?von=brief'));
        self::assertAnswer(301, '/backstube/', $this->get('/%C3%9Cber-uns.html'));
        self::assertAnswer(302, '/media/' . self::FILE . '/06d0819da0373ed5.jpg', $this->get('/wp-content/uploads/2019/flyer.pdf'), 'A file\'s URL changes with its version, so no browser may keep it.');
        self::assertAnswer(301, 'https://laden.example/start?von=alt', $this->get('/laden'));
        self::assertAnswer(301, 'https://laden.example/start?von=alt&x=1', $this->get('/laden?x=1'));
        self::assertAnswer(302, '/kontakt/', $this->get('/en/contact/'), 'Kontakt has no English, which may still come.');

        self::assertAnswer(301, '/termine/brotbackkurs/', $this->get('/?p=1003'), 'It goes before the home Page, which would ignore the query.');
        self::assertAnswer(301, '/termine/brotbackkurs/?utm_source=x', $this->get('/?utm_source=x&p=1003'));
        self::assertAnswer(301, '/termine/', $this->get('/?lang=en&page_id=7'));
        self::assertAnswer(301, '/kontakt/', $this->get('/index.php?id=12'));
        foreach (['/?p=1004', '/?page_id=7', '/?p[]=1003', '/'] as $home) {
            self::assertSame(200, $this->get($home)['status'], $home);
        }
        self::assertSame(404, $this->get('/IMPRESSUM-2')['status']);
    }

    public function testAQueryIsComparedAsItWasWrittenAndKeepsTheRest(): void
    {
        $this->redirectOldAddresses(['/?foo.bar=1' => self::KURS, '/?print' => self::KONTAKT, '/?a%20b=c+d' => self::TERMINE]);

        self::assertAnswer(301, '/termine/brotbackkurs/', $this->get('/?foo.bar=1'));
        self::assertAnswer(301, '/kontakt/', $this->get('/?print'));
        self::assertAnswer(301, '/kontakt/', $this->get('/?print='));
        self::assertAnswer(301, '/termine/', $this->get('/?a+b=c%20d'));
        self::assertAnswer(301, '/kontakt/?x.y=1&tag[]=a&tag[]=b&leer', $this->get('/?x.y=1&tag[]=a&print&tag[]=b&leer'), 'Other parameters stay as the visitor sent them.');
        foreach (['/?foo_bar=1', '/?print=1', '/?foo.bar'] as $home) {
            self::assertSame(200, $this->get($home)['status'], $home);
        }
    }

    public function testAnAddressWithAQueryThatLeadsToADraftIsA404(): void
    {
        $this->redirectOldAddresses(['/?p=1003' => self::KURS, '/alt' => self::KURS]);
        $this->publish([[self::KURS, '$status', null, 'listed', 'draft']]);

        foreach (['/?p=1003', '/?p=1003&utm_source=x', '/alt/'] as $old) {
            self::assertAnswer(404, null, $this->get($old), "$old must not show the home Page, nor give away the draft.");
        }
    }

    public function testWhatClientsDoInThePanelWinsOverAnOldAddressExceptADeletedPage(): void
    {
        $this->redirectOldAddresses(['/termine' => self::KONTAKT, '/termine/brotbackkurs' => '/backstube/', '/alt' => self::KONTAKT]);
        self::assertSame(200, $this->get('/termine/')['status'], 'A Page has this URL.');

        $this->publish(self::move(self::TERMINE, 'termine', 'kurse'));

        self::assertAnswer(301, '/kurse/', $this->get('/termine/'), 'The Page that was here is somewhere else now.');
        self::assertAnswer(301, '/kontakt/', $this->get('/alt/'));

        $kontakt = json_decode($this->read('content/kontakt/page.json'));
        $this->publish([[self::KONTAKT, '$page', null, $kontakt, null], [self::KONTAKT, '$path', null, 'kontakt', null]]);

        self::assertSame(410, $this->get('/alt/')['status'], 'Its Page is deleted.');
        self::assertSame(410, $this->get('/kontakt/')['status']);
        $this->redirectOldAddresses(['/kontakt' => '/backstube/']);
        self::assertAnswer(301, '/backstube/', $this->get('/kontakt/'), 'A deleted Page\'s URL gets a new place.');
    }

    public function testOneAddressWithAProblemLeavesTheOthersWorking(): void
    {
        $this->redirectOldAddresses(['ohne-schraegstrich' => self::KONTAKT, '/alt' => self::KONTAKT, '/panel/alt' => self::KONTAKT]);

        self::assertAnswer(301, '/kontakt/', $this->get('/alt/'));
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $response */
    private static function assertAnswer(int $status, ?string $location, array $response, string $message = ''): void
    {
        self::assertSame([$status, $location], [$response['status'], $response['headers']['location'] ?? null], $message);
    }
}
