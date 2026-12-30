<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the starter's kontakt form on a webspace. A visitor's message reaches the client's
 * mailbox as one notification they can answer, and the Site keeps it. Robots, floods and stale
 * forms are refused, and the HTML cache never holds a Page with a form.
 */
final class FormTest extends TestCase
{
    use SiteConfig;
    use SmtpSink;
    use FormVisitor;
    use FormClock;
    use SecondFactorLogin;
    use FirstAdmin;
    use PanelClient;
    use Webspace {
        setUp as private setUpWebspace;
        tearDown as private tearDownWebspace;
    }

    private const string KONTAKT = 'se_01MACDHR2T47RA0VJ0VT8G076K';
    private const string RECIPIENT = 'hallo@backstube-moewe.test';
    /** The starter's Brotbackkurs, which a draft changes for a preview. */
    private const string TERMIN = 'pg_01MAC74CGM9KQD1MBMR9VNNMZP';

    /** A message as a visitor writes it. */
    private const array MESSAGE = [
        'name' => 'Ben Krause',
        'email' => 'ben@example.org',
        'telefon' => '',
        'nachricht' => "Habt ihr am Samstag Dinkelbrot?\nIch würde zwei abholen.",
    ];

    protected static function siteFixture(): string
    {
        return dirname(__DIR__) . '/starter';
    }

    protected function setUp(): void
    {
        $this->setUpWebspace();
    }

    protected function tearDown(): void
    {
        $this->stopMailbox();
        $this->tearDownWebspace();
    }

    public function testTheThankYouAndTheButtonSayWhatTheSchemaSaysInThePagesLanguage(): void
    {
        $schema = $this->release() . '/site/schema.php';
        $file = (string) file_get_contents($schema);
        self::assertSame(1, substr_count($file, '->retention(30)'));
        file_put_contents($schema, str_replace('->retention(30)', "->retention(30)->thanks('Danke & bis bald!')->button('Anfrage senden', en: 'Send request')", $file));
        $this->startMailbox();
        $page = self::decode($this->read('content/home/page.json'));
        self::assertIsArray($page['fields']);
        $page['translations'] = ['en' => ['title' => ['value' => 'Home', 'source' => '0000000000000000']]];
        file_put_contents("$this->site/content/home/page.json", json_encode($page, JSON_THROW_ON_ERROR));

        $said = function (string $path, int $at): array {
            $this->clockAt($at);
            $form = $this->showForm($path, self::KONTAKT);
            preg_match('~<button type="submit">([^<]*)</button>~', self::formIn($this->get($path)['body'], self::KONTAKT), $button);
            $this->clockAt($at + 20);
            preg_match('~<p class="formular-gesendet" role="status">([^<]*)</p>~', $this->sendForm($path, $form + self::MESSAGE)['body'], $thanks);

            return [$button[1] ?? null, $thanks[1] ?? null];
        };

        self::assertSame(['Anfrage senden', 'Danke &amp; bis bald!'], $said('/', self::SHOWN_AT));
        self::assertSame(['Send request', 'Thank you! Your message has arrived.'], $said('/en/', self::SHOWN_AT + 100), 'What the Schema leaves out in English stays Leporello\'s own English.');
    }

    public function testASubmissionSendsOneNotificationWithTheSubmitterAsReplyToAndIsKept(): void
    {
        $this->startMailbox();
        $this->clockAt(self::SHOWN_AT);
        $form = $this->showForm('/', self::KONTAKT);
        $this->clockAt(self::SHOWN_AT + 20);

        $sent = $this->sendForm('/', $form + self::MESSAGE);

        self::assertSame(200, $sent['status'], $sent['body']);
        self::assertSame('no-store', $sent['headers']['cache-control']);
        self::assertStringContainsString('Vielen Dank! Die Nachricht ist angekommen.', self::formIn($sent['body'], self::KONTAKT));
        [$mail] = $this->mails(1);
        self::assertSame([self::RECIPIENT], $mail['to'], 'One mail, to the form\'s mailbox; the visitor gets none.');
        self::assertSame(self::MAILBOX_USER, $mail['from']);
        self::assertSame(self::MAILBOX_USER, $mail['headers']['from']);
        self::assertSame(self::RECIPIENT, $mail['headers']['to']);
        self::assertSame('ben@example.org', $mail['headers']['reply-to']);
        self::assertSame('Neue Nachricht: Kontaktformular', iconv_mime_decode($mail['headers']['subject'], 0, 'UTF-8'));
        self::assertStringContainsString("Name:\r\nBen Krause\r\n", $mail['body']);
        self::assertStringContainsString("Nachricht:\r\nHabt ihr am Samstag Dinkelbrot?\r\nIch würde zwei abholen.\r\n", $mail['body']);
        self::assertStringContainsString('https://backstube-moewe.test/', $mail['body']);

        $submissions = $this->submissions('kontakt');
        self::assertCount(1, $submissions);
        $id = $submissions[0]['id'];
        self::assertIsString($id);
        self::assertMatchesRegularExpression('/\Afs_[0-9A-HJKMNP-TV-Z]{26}\z/', $id);
        self::assertSame([
            'id' => $id,
            'form' => 'kontakt',
            'path' => '/',
            'receivedAt' => gmdate('Y-m-d\TH:i:s\Z', self::SHOWN_AT + 20),
            'fields' => ['name' => 'Ben Krause', 'email' => 'ben@example.org', 'telefon' => null, 'nachricht' => "Habt ihr am Samstag Dinkelbrot?\nIch würde zwei abholen."],
            'notified' => true,
        ], $submissions[0]);
        self::assertSame(404, $this->get("/storage/forms/kontakt/$id.json")['status']);
    }

    public function testNothingAVisitorTypesReachesAMailHeader(): void
    {
        $this->startMailbox();
        $this->clockAt(self::SHOWN_AT);
        $form = $this->showForm('/', self::KONTAKT);
        $this->clockAt(self::SHOWN_AT + 20);

        foreach ([
            'name' => "Ben\r\nBcc: alle@example.org",
            'email' => "ben@example.org\r\nBcc: alle@example.org",
        ] as $field => $injected) {
            $refused = $this->sendForm('/', [$field => $injected] + $form + self::MESSAGE);
            self::assertSame(422, $refused['status'], $field);
            self::assertStringContainsString('aria-invalid="true" aria-describedby="formular-' . self::KONTAKT . "-$field-fehler\"", $refused['body']);
        }
        self::assertSame(422, $this->sendForm('/', ['email' => 'ben@example.org, alle@example.org'] + $form + self::MESSAGE)['status']);
        $this->assertNoMail();

        $sent = $this->sendForm('/', ['nachricht' => "Hallo\r\nBcc: alle@example.org\r\n\r\n.\r\nRCPT TO:<alle@example.org>"] + $form + self::MESSAGE);
        self::assertSame(200, $sent['status'], $sent['body']);
        [$mail] = $this->mails(1);
        self::assertSame([self::RECIPIENT], $mail['to']);
        self::assertArrayNotHasKey('bcc', $mail['headers']);
        self::assertStringContainsString("Bcc: alle@example.org\r\n\r\n.\r\nRCPT TO:<alle@example.org>", $mail['body'], 'The text stays text.');
    }

    public function testAnAddressNoMailCanGoToIsReportedAllTheSame(): void
    {
        $this->startMailbox();
        $this->clockAt(self::SHOWN_AT);
        $form = $this->showForm('/', self::KONTAKT);
        $this->clockAt(self::SHOWN_AT + 20);

        self::assertSame(200, $this->sendForm('/', ['email' => '"ben"@example.org'] + $form + self::MESSAGE)['status']);

        [$mail] = $this->mails(1);
        self::assertArrayNotHasKey('reply-to', $mail['headers']);
        self::assertStringContainsString('"ben"@example.org', $mail['body']);
        self::assertStringNotContainsString('geht an den Absender', $mail['body']);
    }

    public function testAFilledHoneypotIsRejected(): void
    {
        $this->startMailbox();
        $this->clockAt(self::SHOWN_AT);
        $page = $this->get('/');
        self::assertMatchesRegularExpression('~<div aria-hidden="true" style="[^"]*left:-10000px[^"]*"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></div>~', $page['body']);
        $form = self::hiddenInputs($page['body'], self::KONTAKT);
        $this->clockAt(self::SHOWN_AT + 20);

        $robot = $this->sendForm('/', ['website' => 'https://example.org'] + $form + self::MESSAGE);

        self::assertSame(400, $robot['status']);
        self::assertStringContainsString('Die Nachricht wurde nicht gesendet.', $robot['body']);
        self::assertStringNotContainsString('Ben Krause', $robot['body'], 'Nothing a robot sent comes back.');
        self::assertSame([], $this->submissions('kontakt'));
        $this->assertNoMail();
    }

    public function testASubmissionUnderTheMinimumFillTimeIsRejectedAndTheVisitorCanSendItAgain(): void
    {
        $this->startMailbox();
        $this->clockAt(self::SHOWN_AT);
        $form = $this->showForm('/', self::KONTAKT);
        $this->clockAt(self::SHOWN_AT + 2);

        $tooFast = $this->sendForm('/', $form + self::MESSAGE);

        self::assertSame(400, $tooFast['status']);
        self::assertStringContainsString('Bitte einen Moment warten und noch einmal senden.', $tooFast['body']);
        self::assertStringContainsString('value="Ben Krause"', $tooFast['body'], 'What the visitor typed is still there.');
        self::assertSame([], $this->submissions('kontakt'));
        $this->assertNoMail();

        $this->clockAt(self::SHOWN_AT + 3);
        self::assertSame(200, $this->sendForm('/', $form + self::MESSAGE)['status']);
        $this->mails(1);
    }

    public function testAForgedOrDayOldTokenIsRejected(): void
    {
        $this->clockAt(self::SHOWN_AT);
        $form = $this->showForm('/', self::KONTAKT);
        if (preg_match('/\A(\d+)\.([0-9a-f]{64})\z/', $form['_lep_t'], $token) !== 1) {
            self::fail("The token is no time and signature: {$form['_lep_t']}");
        }
        [, $shownAt, $signature] = $token;
        $this->clockAt(self::SHOWN_AT + 20);

        foreach ([
            'an earlier time under the same signature' => ['_lep_t' => ((int) $shownAt - 60) . ".$signature"] + $form,
            'another Section' => ['_lep_id' => 'se_01MAC74CGMYGMCGGXXPRSWMTQF'] + $form,
            'no token' => ['_lep_t' => ''] + $form,
        ] as $case => $forged) {
            $refused = $this->sendForm('/', $forged + self::MESSAGE);
            self::assertSame(400, $refused['status'], $case);
        }
        self::assertSame(404, $this->sendForm('/gibt-es-nicht/', $form + self::MESSAGE)['status'], 'Only a Page takes posts.');

        $this->clockAt(self::SHOWN_AT + 86401);
        $stale = $this->sendForm('/', $form + self::MESSAGE);
        self::assertSame(400, $stale['status']);
        self::assertStringContainsString('Das Formular war zu lange geöffnet. Bitte noch einmal senden.', $stale['body']);
        self::assertSame([], $this->submissions('kontakt'));
    }

    public function testOneAddressSendsFiveFormsAMinute(): void
    {
        $this->clockAt(self::SHOWN_AT);
        $form = $this->showForm('/', self::KONTAKT);
        $this->clockAt(self::SHOWN_AT + 20);

        for ($i = 1; $i <= 5; $i++) {
            self::assertSame(422, $this->sendForm('/', ['name' => ''] + $form + self::MESSAGE)['status'], "Every post counts, post $i too.");
        }
        $limited = $this->sendForm('/', $form + self::MESSAGE);

        self::assertSame(429, $limited['status']);
        self::assertStringContainsString('Gerade kommen zu viele Nachrichten an.', $limited['body']);
        self::assertStringContainsString('value="Ben Krause"', $limited['body']);
        self::assertSame([], $this->submissions('kontakt'));
        self::assertSame(200, $this->sendForm('/', $form + self::MESSAGE, from: '127.0.0.2')['status'], 'Another address has its own count.');

        $this->clockAt(self::SHOWN_AT + 20 + 60);
        self::assertSame(200, $this->sendForm('/', $form + self::MESSAGE)['status'], 'A minute later the address sends again.');
        self::assertCount(2, $this->submissions('kontakt'));
    }

    public function testAForwardedAddressCountsOnlyFromATrustedProxy(): void
    {
        $this->clockAt(self::SHOWN_AT);
        $form = $this->showForm('/', self::KONTAKT);
        $this->clockAt(self::SHOWN_AT + 20);
        $from = static fn (int $client): array => ['X-Forwarded-For' => "203.0.113.$client"];

        for ($client = 1; $client <= 5; $client++) {
            self::assertSame(200, $this->sendForm('/', $form + self::MESSAGE, $from($client))['status']);
        }
        self::assertSame(429, $this->sendForm('/', $form + self::MESSAGE, $from(6))['status'], 'Without trusted proxies, the forwarded address is the client\'s to forge.');

        $this->configure(['trustedProxies' => ['127.0.0.1']]);
        $this->clockAt(self::SHOWN_AT + 20);
        for ($client = 6; $client <= 11; $client++) {
            self::assertSame(200, $this->sendForm('/', $form + self::MESSAGE, $from($client))['status'], 'Behind a trusted proxy each client counts alone.');
        }
        for ($post = 1; $post <= 4; $post++) {
            self::assertSame(200, $this->sendForm('/', $form + self::MESSAGE, $from(6))['status']);
        }
        self::assertSame(429, $this->sendForm('/', $form + self::MESSAGE, $from(6))['status']);
        self::assertSame(429, $this->sendForm('/', $form + self::MESSAGE, ['X-Forwarded-For' => '198.51.100.1, 203.0.113.6'])['status'], 'An address the client put in front changes nothing.');
    }

    public function testOneAddressSendsTenMessagesADay(): void
    {
        $this->clockAt(self::SHOWN_AT);
        $form = $this->showForm('/', self::KONTAKT);
        for ($i = 0; $i < 10; $i++) {
            $this->clockAt(self::SHOWN_AT + 20 + 60 * intdiv($i, 5));
            self::assertSame(200, $this->sendForm('/', $form + self::MESSAGE)['status'], "Message $i");
        }

        $this->clockAt(self::SHOWN_AT + 20 + 120);
        self::assertSame(422, $this->sendForm('/', ['name' => ''] + $form + self::MESSAGE)['status'], 'What is not stored does not count.');
        self::assertSame(429, $this->sendForm('/', $form + self::MESSAGE)['status']);
        self::assertSame(200, $this->sendForm('/', $form + self::MESSAGE, from: '127.0.0.2')['status'], 'The form stays open for everyone else.');
        self::assertCount(11, $this->submissions('kontakt'));

        $this->clockAt(self::SHOWN_AT + 86400);
        $form = $this->showForm('/', self::KONTAKT);
        $this->clockAt(self::SHOWN_AT + 86400 + 20);
        self::assertSame(200, $this->sendForm('/', $form + self::MESSAGE)['status'], 'A day later the address sends again.');
    }

    public function testTheSiteTakes100SubmissionsADay(): void
    {
        $this->clockAt(self::SHOWN_AT);
        $form = $this->showForm('/', self::KONTAKT);
        $this->clockAt(self::SHOWN_AT + 20);

        for ($i = 0; $i < 100; $i++) {
            $sent = $this->sendForm('/', $form + self::MESSAGE, from: '127.0.1.' . intdiv($i, 5));
            self::assertSame(200, $sent['status'], "Submission $i: " . $sent['body']);
        }
        self::assertSame(429, $this->sendForm('/', $form + self::MESSAGE, from: '127.0.2.1')['status']);
        self::assertCount(100, $this->submissions('kontakt'));

        $this->clockAt(self::SHOWN_AT + 20 + 86400);
        $form = $this->showForm('/', self::KONTAKT);
        $this->clockAt(self::SHOWN_AT + 20 + 86400 + 20);
        self::assertSame(200, $this->sendForm('/', $form + self::MESSAGE, from: '127.0.2.1')['status'], 'A day later the Site takes submissions again.');
    }

    public function testTheHourlyMailCapHoldsAndASubmissionPastItIsKept(): void
    {
        $this->configure(['limits' => ['mailsPerHour' => 2]]);
        $this->startMailbox();
        $this->clockAt(self::SHOWN_AT);
        $form = $this->showForm('/', self::KONTAKT);
        $this->clockAt(self::SHOWN_AT + 20);

        for ($i = 1; $i <= 3; $i++) {
            self::assertSame(200, $this->sendForm('/', ['name' => "Gast $i"] + $form + self::MESSAGE)['status']);
        }

        self::assertCount(2, $this->mails(2));
        self::assertSame([true, true, false], array_column($this->submissions('kontakt'), 'notified'));

        $this->clockAt(self::SHOWN_AT + 20 + 3600);
        self::assertSame(200, $this->sendForm('/', ['name' => 'Gast 4'] + $form + self::MESSAGE, from: '127.0.0.2')['status']);
        self::assertStringContainsString('Gast 4', $this->mails(3)[2]['body'], 'An hour later the Site mails again.');
    }

    public function testAPageWithAFormIsNeverCachedAndAPageWithoutOneStillIs(): void
    {
        $first = $this->get('/');
        $second = $this->get('/');

        self::assertSame('no-store', $first['headers']['cache-control']);
        self::assertNotSame(self::hiddenInputs($first['body'], self::KONTAKT), [], 'Each visitor gets the form from PHP.');
        self::assertFileDoesNotExist("$this->site/cache/index.html");
        self::assertSame('no-store', $second['headers']['cache-control']);

        $termine = $this->get('/termine/');
        self::assertSame('no-cache', $termine['headers']['cache-control']);
        self::assertFileExists("$this->site/cache/termine/index.html");
        self::assertStringNotContainsString('class="formular"', $termine['body']);
    }

    public function testFormsAreOffInAPreview(): void
    {
        $this->startMailbox();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
        $draft = $this->api('PUT', 'pages/' . self::TERMIN . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Brotbackkurs am Hafen']]]);
        self::assertSame(200, $draft['status'], $draft['body']);
        $created = $this->api('POST', 'pages/' . self::TERMIN . '/preview-links');
        self::assertSame(201, $created['status'], $created['body']);
        $link = self::body($created)['link'];
        self::assertIsArray($link);
        self::assertIsString($link['url']);
        $landing = $this->get((string) parse_url($link['url'], PHP_URL_PATH));
        if (preg_match('/\A(leporello_preview=[^;]+);/', $landing['headers']['set-cookie'] ?? '', $match) !== 1) {
            self::fail('The landing sets no preview cookie.');
        }
        $cookie = $match[1];

        $preview = $this->get('/', ['Cookie' => $cookie]);

        self::assertSame(200, $preview['status'], $preview['body']);
        $form = self::formIn($preview['body'], self::KONTAKT);
        self::assertStringContainsString('<fieldset disabled>', $form);
        self::assertStringContainsString('Hier lässt sich das Formular nicht abschicken.', $form);
        self::assertStringNotContainsString('_lep_t', $form, 'A preview hands out no token to send with.');

        $live = self::hiddenInputs($this->get('/')['body'], self::KONTAKT);
        $this->clockAt(time() + 20);
        $post = $this->sendForm('/', $live + self::MESSAGE, ['Cookie' => $cookie]);
        self::assertSame(405, $post['status']);
        self::assertSame([], $this->submissions('kontakt'));
        $this->assertNoMail();
    }
}
