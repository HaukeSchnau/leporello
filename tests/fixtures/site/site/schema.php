<?php

declare(strict_types=1);

use Leporello\Schema\Custom;
use Leporello\Schema\Date;
use Leporello\Schema\Email;
use Leporello\Schema\Embed;
use Leporello\Schema\FieldType;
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
use Leporello\Schema\Time;
use Leporello\Schema\Toggle;
use Leporello\Schema\Tone;

// A preset: a configured Field under a name, reused across the Schema.
$titel = static fn () => Text::make('title', 'Titel')->required()->maxLength(70);

return Site::make()
    ->languages('de', 'en')
    ->hosts('backstube-moewe.test')
    ->zone('Europe/Berlin')
    ->tones(
        Tone::make('hell', 'Hell')
            ->tokens(bg: '#fffaf1', fg: '#1e3a4c', muted: '#76665a', accent: '#b46029', onAccent: '#ffffff', line: '#e5d8c4'),
        Tone::make('dunkel', 'Dunkel')
            ->tokens(bg: '#1e3a4c', fg: '#f4ead9', muted: '#b9c8d2', accent: '#e2a46b', onAccent: '#1e3a4c', line: '#3b566a'),
    )
    ->kit(
        SectionType::make('hero', 'Titelbild')->description('Begrüßung mit Bild')
            ->variants(geteilt: 'Bild daneben', schlicht: 'Nur Text')
            ->tones('hell', 'dunkel')
            ->fields(
                Text::make('titel', 'Überschrift')->required()->maxLength(70),
                Image::make('bild', 'Bild'),
            ),
        SectionType::make('oeffnungszeiten', 'Öffnungszeiten')
            ->variants(tabelle: 'Tabelle')
            ->tones('hell', 'dunkel')
            ->fields(
                Text::make('titel', 'Überschrift'),
                Items::make('zeiten', 'Zeiten')->fields(
                    Text::make('tage', 'Tage')->required(),
                    Text::make('zeit', 'Uhrzeit')->help('Leer heißt geschlossen.'),
                ),
            ),
        SectionType::make('text', 'Text')
            ->variants(normal: 'Normal', zentriert: 'Zentriert')
            ->tones('hell')
            ->fields(
                RichText::make('text', 'Text')->required()
                    ->marks('bold', 'link')->nodes('paragraph', 'heading')->headingLevels(2, 3)->embeds('hinweis'),
            ),
        // In the Kit, but not allowed in any sections Field.
        SectionType::make('zitat', 'Zitat')
            ->variants(gross: 'Groß')
            ->tones('hell')
            ->fields(Text::make('text', 'Zitat')->required()->multiline()),
    )
    ->embeds(
        Embed::make('hinweis', 'Hinweis')->fields(
            Text::make('text', 'Text')->required(),
            Link::make('ziel', 'Mehr dazu'),
        ),
        Embed::make('bild', 'Bild')->fields(
            Image::make('bild', 'Bild')->required(),
            Text::make('alt', 'Alternativtext')->required(),
        ),
        Embed::make('knopf', 'Knopf')->fields(
            Text::make('text', 'Beschriftung')->required(),
            Link::make('ziel', 'Führt zu')->required(),
        ),
        Embed::make('download', 'Download')->fields(
            Text::make('text', 'Beschriftung')->required(),
            Link::make('datei', 'Datei')->required(),
        ),
    )
    // A custom Field type: the shape says what a value looks like, the closure what a shape cannot say.
    ->fieldTypes(
        FieldType::make('zeitraum', 'Zeitraum')
            ->shape([
                'type' => 'object',
                'properties' => [
                    'von' => ['type' => 'string', 'title' => 'Von', 'pattern' => '^\d{4}-\d{2}-\d{2}$'],
                    'bis' => ['type' => 'string', 'title' => 'Bis', 'pattern' => '^\d{4}-\d{2}-\d{2}$'],
                ],
                'required' => ['von', 'bis'],
                'additionalProperties' => false,
            ])
            ->validate(static fn (\stdClass $zeitraum): array => $zeitraum->bis < $zeitraum->von ? ['ends before it starts'] : []),
    )
    ->templates(
        Template::make('seite', 'Seite')->fields(
            $titel(),
        ),
        // One Field of each core type.
        Template::make('termin', 'Termin')->fields(
            $titel(),
            Text::make('untertitel', 'Untertitel')->help('Steht unter dem Titel.')->multiline()->maxLength(200),
            Text::make('raum', 'Raum')->translatable(false),
            RichText::make('teaser', 'Kurztext')
                ->marks('bold', 'italic', 'link')->nodes('paragraph', 'heading', 'bulletList')->headingLevels(2, 3)->maxLength(280),
            Image::make('bild', 'Bild')->required(),
            Link::make('anmeldung', 'Anmeldung'),
            Date::make('start', 'Beginn')->required()->withTime(),
            Date::make('ende', 'Ende'),
            Time::make('einlass', 'Einlass'),
            Number::make('preis', 'Preis')->unit('€')->decimals(2),
            Number::make('plaetze', 'Plätze'),
            Select::make('kategorie', 'Kategorie')->options(kurs: 'Kurs', fest: 'Fest', markt: 'Markt'),
            Toggle::make('ausgebucht', 'Ausgebucht'),
            Tel::make('telefon', 'Telefon'),
            Email::make('email', 'E-Mail'),
        ),
        Template::make('abschnitte', 'Seite mit Abschnitten')->fields(
            $titel(),
            Sections::make('inhalt', 'Inhalt')->required()->allow('hero', 'oeffnungszeiten', 'text'),
        ),
        Template::make('angebot', 'Angebot')->fields(
            $titel(),
            Custom::make('gilt', 'Gilt')->of('zeitraum')->required(),
        ),
        // Rich text with every node, mark and Embed.
        Template::make('artikel', 'Artikel')->fields(
            $titel(),
            RichText::make('text', 'Text')->required()
                ->marks('bold', 'italic', 'link')->nodes('paragraph', 'heading', 'bulletList', 'orderedList')->headingLevels(2, 3)
                ->embeds('hinweis', 'bild', 'knopf', 'download'),
        ),
    );
