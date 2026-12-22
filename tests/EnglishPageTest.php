<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the starter Site's English home Page. What its templates and its form say themselves is in
 * the Page's language, so an English visitor meets German only where a Translation is missing.
 */
final class EnglishPageTest extends TestCase
{
    use FormVisitor;
    use FormClock;
    use SmtpSink;
    use SiteConfig;
    use Webspace {
        tearDown as private tearDownWebspace;
    }

    private const string HOME = 'pg_01MAC74CGMC8CQ4X2HYD3WR07T';
    private const string KONTAKT = 'se_01MACDHR2T47RA0VJ0VT8G076K';

    protected static function siteFixture(): string
    {
        return dirname(__DIR__) . '/starter';
    }

    protected function tearDown(): void
    {
        $this->stopMailbox();
        $this->tearDownWebspace();
    }

    public function testTheSectionsAndTheFormSpeakThePagesLanguage(): void
    {
        $this->clockAt(self::SHOWN_AT);
        $this->publishTheTitleInEnglish();

        $english = $this->get('/en/');
        $german = $this->get('/');

        self::assertSame(200, $english['status'], $english['body']);
        foreach (['closed' => 'geschlossen', 'Read more' => 'Mehr dazu', 'Write to us' => 'Schreib uns'] as $en => $de) {
            self::assertStringContainsString(">$en<", $english['body']);
            self::assertStringNotContainsString(">$de<", $english['body']);
            self::assertStringContainsString(">$de<", $german['body']);
        }
        self::assertSame(['Name', 'Email', 'Phone', 'Message'], self::labels($english['body']));
        self::assertSame(['Name', 'E-Mail', 'Telefon', 'Nachricht'], self::labels($german['body']));
        $form = self::formIn($english['body'], self::KONTAKT);
        self::assertStringContainsString('<button type="submit">Send</button>', $form);
        self::assertStringContainsString('We reply to this address.', $form);
    }

    public function testAFormSentFromAnEnglishPageAnswersInEnglishAndItsMailStaysGerman(): void
    {
        $this->startMailbox();
        $this->clockAt(self::SHOWN_AT);
        $this->publishTheTitleInEnglish();
        $form = $this->showForm('/en/', self::KONTAKT);
        $this->clockAt(self::SHOWN_AT + 20);

        $refused = $this->sendForm('/en/', $form + ['name' => '', 'email' => 'ben', 'telefon' => '', 'nachricht' => 'Hello']);

        self::assertSame(422, $refused['status'], $refused['body']);
        $shown = self::formIn($refused['body'], self::KONTAKT);
        self::assertStringContainsString('Please check the marked fields.', $shown);
        self::assertStringContainsString('Please fill this in.', $shown);
        self::assertStringContainsString('Please enter an email address, such as name@example.com.', $shown);

        $sent = $this->sendForm('/en/', $form + ['name' => 'Ben', 'email' => 'ben@example.org', 'telefon' => '', 'nachricht' => 'Hello']);

        self::assertSame(200, $sent['status'], $sent['body']);
        self::assertStringContainsString('Thank you! Your message has arrived.', self::formIn($sent['body'], self::KONTAKT));
        [$mail] = $this->mails(1);
        self::assertMatchesRegularExpression('~Nachricht:\R+Hello~', $mail['body'], 'The client reads the notification, and the client reads German.');
    }

    /** @return list<string> the form's labels, without the mark of a required Field */
    private static function labels(string $html): array
    {
        preg_match_all('~<label for="formular-[^"]*">([^<]+)~', self::formIn($html, self::KONTAKT), $labels);

        return $labels[1];
    }

    private function publishTheTitleInEnglish(): void
    {
        $id = 'cs_01JFQC011EGE00000000000001';
        $pending = "$this->site/content/.changes/pending";
        if (!is_dir($pending)) {
            mkdir($pending, recursive: true);
        }
        $change = ['page' => self::HOME, 'field' => 'title', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Backstube Möwe', 'source' => substr(hash('sha256', '"Backstube Möwe"'), 0, 16)]];
        file_put_contents("$pending/$id.json", (string) json_encode(['id' => $id, 'status' => 'approved', 'format' => 1, 'author' => 'user:ben', 'changes' => [$change]], JSON_UNESCAPED_UNICODE));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
    }
}
