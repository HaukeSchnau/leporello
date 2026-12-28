<?php

declare(strict_types=1);

use Leporello\Schema\Custom;
use Leporello\Schema\Date;
use Leporello\Schema\Email;
use Leporello\Schema\FieldType;
use Leporello\Schema\Form;
use Leporello\Schema\Image;
use Leporello\Schema\Items;
use Leporello\Schema\Link;
use Leporello\Schema\Number;
use Leporello\Schema\RichText;
use Leporello\Schema\Sections;
use Leporello\Schema\SectionType;
use Leporello\Schema\Select;
use Leporello\Schema\Site;
use Leporello\Schema\Tel;
use Leporello\Schema\Template;
use Leporello\Schema\Text;
use Leporello\Schema\Toggle;
use Leporello\Schema\Tone;

// Presets: a configured Field under a name, reused across the Schema.
$titel = static fn () => Text::make('title', 'Titel')->required()->maxLength(70);
$ueberschrift = static fn () => Text::make('titel', 'Überschrift')->maxLength(70);
$kurztext = static fn () => Text::make('kurztext', 'Kurztext')->multiline()->maxLength(200)->help('Steht in der Liste unter dem Titel.');
$hoechstens = static fn () => Number::make('anzahl', 'Höchstens so viele')->help('Leer heißt alle.');
$leer = static fn () => Text::make('leer', 'Wenn nichts ansteht')->maxLength(120);
$inhalt = static fn () => Sections::make('inhalt', 'Inhalt')->required()
    ->allow('oeffnungszeiten', 'aktuelles', 'termine', 'karte', 'kontakt', 'zitat', 'bildreihe', 'text', 'bild', 'faq')->startsWith('text');
$zeit = static fn () => Text::make('zeit', 'Uhrzeit')->maxLength(40)->help('Leer heißt geschlossen.');

// The custom Field type: a range of whole days, both ends included, such as a holiday closure.
$monate = [
    'de' => ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
    'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
];
$tag = static function (string $datum, string $lang, bool $monat, bool $jahr) use ($monate): string {
    [$y, $m, $d] = array_map(intval(...), explode('-', $datum));
    $text = $lang === 'de' ? "$d." : (string) $d;

    return $text . ($monat ? ' ' . $monate[$lang === 'de' ? 'de' : 'en'][$m - 1] : '') . ($jahr ? " $y" : '');
};
$zeitraum = FieldType::make('zeitraum', 'Zeitraum')
    ->shape([
        'type' => 'object',
        'properties' => [
            'von' => ['type' => 'string', 'title' => 'Von', 'pattern' => '^\d{4}-\d{2}-\d{2}$'],
            'bis' => ['type' => 'string', 'title' => 'Bis', 'pattern' => '^\d{4}-\d{2}-\d{2}$'],
        ],
        'required' => ['von', 'bis'],
        'additionalProperties' => false,
    ])
    ->validate(static function (\stdClass $zeitraum): array {
        /** @var array{von: string, bis: string} $enden the shape requires both, as dates */
        $enden = (array) $zeitraum;
        $problems = [];
        foreach ($enden as $ende => $datum) {
            [$y, $m, $d] = array_map(intval(...), explode('-', $datum));
            if (!checkdate($m, $d, $y)) {
                $problems[] = "$ende: $datum is not a day of the calendar";
            }
        }

        return $problems === [] && $enden['bis'] < $enden['von'] ? ['ends before it starts'] : $problems;
    })
    // "24.–26. Dezember 2026", "30. April – 2. Mai 2027", in English "24–26 December 2026".
    ->render(static function (\stdClass $zeitraum, string $lang) use ($tag): string {
        /** @var array{von: string, bis: string} $enden */
        $enden = (array) $zeitraum;
        [$von, $bis] = [$enden['von'], $enden['bis']];
        if ($von === $bis) {
            return $tag($von, $lang, true, true);
        }
        $jahr = substr($von, 0, 4) !== substr($bis, 0, 4);
        $monat = $jahr || substr($von, 5, 2) !== substr($bis, 5, 2);

        return $tag($von, $lang, $monat, $jahr) . ($monat ? ' – ' : '–') . $tag($bis, $lang, true, true);
    });

return Site::make()
    ->languages('de', 'en')
    ->tones(
        Tone::make('hell', 'Hell')
            ->tokens(bg: '#fffaf1', fg: '#1e3a4c', muted: '#76665a', accent: '#b46029', onAccent: '#ffffff', line: '#e5d8c4'),
        Tone::make('dunkel', 'Dunkel')
            ->tokens(bg: '#1e3a4c', fg: '#f4ead9', muted: '#b9c8d2', accent: '#e2a46b', onAccent: '#1e3a4c', line: '#3b566a'),
    )
    ->fieldTypes($zeitraum)
    ->kit(
        SectionType::make('hero', 'Titelbild')->description('Begrüßung mit Bild und Knopf')
            ->variants(geteilt: 'Bild daneben', gross: 'Großes Bild', schlicht: 'Nur Text')
            ->tones('hell', 'dunkel')
            ->fields(
                Text::make('titel', 'Überschrift')->required()->maxLength(70),
                Text::make('text', 'Untertitel')->multiline()->maxLength(200),
                Image::make('bild', 'Bild')->help('Nur Text zeigt kein Bild.')->requireAlt(),
                Text::make('knopf', 'Knopf')->maxLength(30),
                Link::make('ziel', 'Knopf führt zu'),
            ),
        SectionType::make('oeffnungszeiten', 'Öffnungszeiten')->description('Zeiten, Hinweis und Sonderzeiten')
            ->variants(tabelle: 'Tabelle', kompakt: 'Kompakt')
            ->tones('hell', 'dunkel')
            ->fields(
                $ueberschrift(),
                Items::make('zeiten', 'Zeiten')->entry('Zeit')->required()->fields(
                    Text::make('tage', 'Tage')->required()->maxLength(40),
                    $zeit(),
                ),
                Text::make('hinweis', 'Hinweis')->multiline()->maxLength(200),
                Items::make('sonderzeiten', 'Sonderzeiten')->entry('Sonderzeit')->help('Eine Sonderzeit verschwindet nach ihrem letzten Tag von selbst.')->fields(
                    Text::make('anlass', 'Anlass')->required()->maxLength(60),
                    Custom::make('zeitraum', 'Zeitraum')->of('zeitraum')->required(),
                    $zeit(),
                ),
            ),
        // Each lists the Pages of its Template, so their Content lives there and not in the Section.
        SectionType::make('aktuelles', 'Aktuelles')->description('Deine Neuigkeiten, die neueste zuerst')
            ->variants(karten: 'Karten', liste: 'Liste')
            ->tones('hell', 'dunkel')
            ->fields($ueberschrift(), $hoechstens(), $leer()),
        SectionType::make('termine', 'Termine')->description('Kommende Termine, die nach ihrem letzten Tag von selbst verschwinden')
            ->variants(liste: 'Liste', karten: 'Karten')
            ->tones('hell', 'dunkel')
            ->fields($ueberschrift(), $hoechstens(), $leer()),
        SectionType::make('karte', 'Sortiment')->description('Brote und Kuchen mit Preisen')
            ->variants(liste: 'Liste', kacheln: 'Kacheln')
            ->tones('hell', 'dunkel')
            ->fields(
                $ueberschrift(),
                Items::make('sorten', 'Sorten')->entry('Sorte')->required()->fields(
                    Text::make('name', 'Name')->required()->maxLength(60),
                    Number::make('preis', 'Preis')->required()->decimals(2)->unit('€'),
                    Text::make('info', 'Beschreibung')->maxLength(120),
                ),
            ),
        SectionType::make('kontakt', 'Kontakt')->description('Adresse, Telefon, E-Mail und das Kontaktformular')
            ->variants(spalten: 'Zwei Spalten', schlicht: 'Schlicht')
            ->tones('hell', 'dunkel')
            ->form('kontakt')
            ->fields(
                $ueberschrift(),
                Text::make('adresse', 'Adresse')->required()->multiline()->maxLength(200),
                Tel::make('telefon', 'Telefon'),
                Email::make('email', 'E-Mail'),
                Text::make('hinweis', 'Hinweis')->multiline()->maxLength(200),
            ),
        SectionType::make('zitat', 'Zitat')->description('Die Stimme eines Gastes')
            ->variants(gross: 'Groß', seitlich: 'Seitlich')
            ->tones('hell', 'dunkel')
            ->fields(
                Text::make('text', 'Zitat')->required()->multiline()->maxLength(300),
                Text::make('autor', 'Von')->maxLength(80),
            ),
        SectionType::make('bildreihe', 'Bildreihe')->description('Drei Fotos nebeneinander')
            ->variants(drei: 'Drei gleich', gross: 'Eins groß')
            ->tones('hell', 'dunkel')
            ->fields(
                $ueberschrift(),
                Items::make('bilder', 'Bilder')->required()->help('Drei Fotos passen in eine Reihe.')->fields(
                    Image::make('bild', 'Bild')->required()->requireAlt(),
                ),
            ),
        SectionType::make('text', 'Text')->description('Fließtext mit Zwischenüberschriften')
            ->variants(normal: 'Normal', zentriert: 'Zentriert')
            ->tones('hell', 'dunkel')
            ->fields(
                $ueberschrift(),
                RichText::make('text', 'Text')->required()
                    ->marks('bold', 'italic', 'link')->nodes('paragraph', 'heading', 'bulletList')->headingLevels(2, 3),
            ),
        SectionType::make('bild', 'Bild')->description('Ein Foto mit Bildunterschrift')
            ->variants(breit: 'Volle Breite', schmal: 'Textbreite')
            ->tones('hell', 'dunkel')
            ->fields(
                Image::make('bild', 'Bild')->required()->requireAlt(),
                Text::make('unterschrift', 'Bildunterschrift')->maxLength(200),
            ),
        SectionType::make('faq', 'Fragen und Antworten')->description('Häufige Fragen zum Aufklappen')
            ->variants(liste: 'Liste', spalten: 'Zwei Spalten')
            ->tones('hell', 'dunkel')
            ->fields(
                $ueberschrift(),
                Items::make('fragen', 'Fragen')->entry('Frage')->required()->fields(
                    Text::make('frage', 'Frage')->required()->maxLength(120),
                    RichText::make('antwort', 'Antwort')->required()
                        ->marks('bold', 'italic', 'link')->nodes('paragraph', 'bulletList'),
                ),
            ),
    )
    ->forms(
        // Each submission goes to the bakery's mailbox; put the client's address here.
        Form::make('kontakt', 'Kontaktformular')
            ->recipient('hallo@backstube-moewe.test')
            ->retention(30)
            ->fields(
                Text::make('name', 'Name')->required()->maxLength(80),
                Email::make('email', 'E-Mail')->required()->help('Dorthin geht unsere Antwort.'),
                Tel::make('telefon', 'Telefon'),
                Text::make('nachricht', 'Nachricht')->required()->multiline()->maxLength(2000),
            )
            ->translate('en', labels: ['name' => 'Name', 'email' => 'Email', 'telefon' => 'Phone', 'nachricht' => 'Message'], help: ['email' => 'We reply to this address.']),
    )
    // What every Page shows and none owns. A template reads it as $site->telefon.
    ->siteLabel('Name und Kontakt')
    ->site(
        Text::make('name', 'Name')->required()->maxLength(60)->translatable(false)->help('Steht oben neben dem Menü und unten beim ©.'),
        Tel::make('telefon', 'Telefon'),
        Text::make('adresse', 'Adresse')->multiline()->maxLength(200),
    )
    ->templates(
        Template::make('home', 'Startseite')->once()->fields(
            $titel(),
            Sections::make('inhalt', 'Inhalt')->required()
                ->allow('hero', 'oeffnungszeiten', 'aktuelles', 'termine', 'karte', 'kontakt', 'zitat', 'bildreihe', 'text', 'bild', 'faq'),
        ),
        // The news shows 10 at a time, and the rest at /aktuelles/seite-2/ and so on.
        Template::make('seite', 'Seite')->description('Text, Bilder und andere Abschnitte')->paged(10)->fields($titel(), $inhalt()),
        // The Page of the events, which visitors subscribe to at /termine.ics (termine.ics.php).
        Template::make('termine', 'Terminkalender')->once()->fields($titel(), $inhalt()),
        Template::make('termin', 'Termin')->area('Termine', new: 'Neuer Termin', icon: 'calendar')->under('termine')->newestFirst('start')->fields(
            $titel(),
            Date::make('start', 'Beginn')->required()->withTime(),
            Date::make('ende', 'Letzter Tag')->after('start')->help('Nur wenn der Termin mehrere Tage dauert. Danach verschwindet er aus der Liste.'),
            $kurztext(),
            Select::make('kategorie', 'Kategorie')->options(kurs: 'Kurs', fest: 'Fest', markt: 'Markt'),
            Toggle::make('ausgebucht', 'Ausgebucht'),
            Sections::make('inhalt', 'Inhalt')->allow('text', 'bild', 'bildreihe', 'zitat', 'faq')->startsWith('text'),
        ),
        Template::make('neuigkeit', 'Neuigkeit')->area('Aktuelles', new: 'Neuigkeit schreiben', icon: 'news')->under('aktuelles')->newestFirst('datum')->fields(
            $titel(),
            Date::make('datum', 'Datum')->required()->default('today'),
            Date::make('bis', 'Zeigen bis')->help('Nach diesem Tag verschwindet die Neuigkeit aus der Liste. Leer heißt, sie bleibt.'),
            $kurztext(),
            Sections::make('inhalt', 'Inhalt')->allow('text', 'bild', 'bildreihe', 'zitat', 'faq')->startsWith('text'),
        ),
    );
