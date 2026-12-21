<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: an Embed places a form inside rich text. The fixture Site gets a form with every Field
 * type a visitor fills in, and an Embed `anfrage` that places it in the text Section of the
 * Backstube Page.
 */
final class FormEmbedTest extends TestCase
{
    use FormVisitor;
    use FormClock;
    use Webspace;

    private const string EMBED = 'em_01JFQA0F0RM000000000000000';

    private static string $fixture;

    public static function setUpBeforeClass(): void
    {
        self::$fixture = sys_get_temp_dir() . '/leporello-form-embed-' . bin2hex(random_bytes(6));
        self::copyTree(__DIR__ . '/fixtures/site', self::$fixture);
        $schema = (string) file_get_contents(self::$fixture . '/site/schema.php');
        $schema = str_replace("->embeds('hinweis')", "->embeds('hinweis', 'anfrage')", $schema);
        $schema = str_replace("    ->embeds(\n", "    ->forms(\n        \\Leporello\\Schema\\Form::make('anfrage', 'Anfrage')->recipient('hallo@backstube-moewe.test')->fields(\n            Email::make('email', 'E-Mail')->required(),\n            Select::make('anlass', 'Anlass')->required()->options(torte: 'Torte bestellen', kurs: 'Backkurs'),\n            Toggle::make('rueckruf', 'Bitte ruft mich an'),\n            Toggle::make('einwilligung', 'Ich bin mit der Speicherung einverstanden')->required(),\n        ),\n    )\n    ->embeds(\n        Embed::make('anfrage', 'Anfrage')->form('anfrage'),\n", $schema);
        file_put_contents(self::$fixture . '/site/schema.php', $schema);
        file_put_contents(self::$fixture . '/site/embeds/anfrage.php', "<?php /** @var \\Site\\AnfrageEmbed \$embed */ ?>\n<aside class=\"anfrage\"><?= \$embed->form ?></aside>\n");

        $page = self::$fixture . '/content/backstube/page.json';
        $node = ['type' => 'embed', 'attrs' => ['id' => self::EMBED, 'type' => 'anfrage', 'fields' => new \stdClass()]];
        $json = (string) file_get_contents($page);
        $marker = '"type": "embed",';
        $at = strpos($json, $marker);
        self::assertNotFalse($at);
        $start = strrpos(substr($json, 0, $at), '{');
        self::assertNotFalse($start);
        file_put_contents($page, substr($json, 0, $start) . json_encode($node) . ",\n" . substr($json, $start));
    }

    public static function tearDownAfterClass(): void
    {
        self::removeTree(self::$fixture);
    }

    protected static function siteFixture(): string
    {
        return self::$fixture;
    }

    public function testAnEmbedPlacesAFormThatTakesEveryFieldTypeAVisitorFillsIn(): void
    {
        $this->clockAt(self::SHOWN_AT);
        $page = $this->get('/backstube/');
        self::assertSame(200, $page['status'], $page['body']);
        $form = self::formIn($page['body'], self::EMBED);
        self::assertStringContainsString('<aside class="anfrage"><form class="formular" id="formular-' . self::EMBED . '" data-form="anfrage" method="post" action="/backstube/#formular-' . self::EMBED . '">', $page['body']);
        self::assertStringContainsString('<select id="formular-' . self::EMBED . '-anlass" name="anlass" required><option value="">Bitte wählen</option><option value="torte">Torte bestellen</option><option value="kurs">Backkurs</option></select>', $form);
        self::assertStringContainsString('<input type="checkbox" value="1" id="formular-' . self::EMBED . '-rueckruf" name="rueckruf">', $form);
        self::assertFileDoesNotExist("$this->site/cache/backstube/index.html");
        $hidden = self::hiddenInputs($page['body'], self::EMBED);
        $this->clockAt(self::SHOWN_AT + 20);

        $invalid = $this->sendForm('/backstube/', $hidden + ['email' => 'kein Name', 'anlass' => 'brot', 'rueckruf' => '1']);
        self::assertSame(422, $invalid['status']);
        $form = self::formIn($invalid['body'], self::EMBED);
        self::assertStringContainsString('Bitte die markierten Felder prüfen.', $form);
        self::assertStringContainsString('value="kein Name"', $form);
        self::assertStringContainsString('name="rueckruf" checked>', $form, 'A ticked box stays ticked.');
        foreach (['email' => 'Bitte eine E-Mail-Adresse angeben, etwa name@beispiel.de.', 'anlass' => 'Bitte eine der Möglichkeiten wählen.', 'einwilligung' => 'Bitte bestätigen.'] as $field => $error) {
            self::assertStringContainsString('<p class="formular-fehler" id="formular-' . self::EMBED . "-$field-fehler\">$error</p>", $form);
        }
        self::assertSame([], $this->submissions('anfrage'));

        $sent = $this->sendForm('/backstube/', $hidden + ['email' => 'ben@example.org', 'anlass' => 'kurs', 'einwilligung' => '1']);
        self::assertSame(200, $sent['status'], $sent['body']);
        self::assertStringContainsString('Vielen Dank!', self::formIn($sent['body'], self::EMBED));
        [$submission] = $this->submissions('anfrage');
        self::assertSame(['email' => 'ben@example.org', 'anlass' => 'kurs', 'rueckruf' => null, 'einwilligung' => true], $submission['fields']);
        self::assertSame('/backstube/', $submission['path']);
        self::assertFalse($submission['notified'], 'Without a stored SMTP password nothing is sent, and the submission is kept.');
    }
}
