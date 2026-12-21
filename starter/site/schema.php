<?php

declare(strict_types=1);

use Leporello\Schema\Date;
use Leporello\Schema\Image;
use Leporello\Schema\Items;
use Leporello\Schema\Link;
use Leporello\Schema\RichText;
use Leporello\Schema\Sections;
use Leporello\Schema\SectionType;
use Leporello\Schema\Select;
use Leporello\Schema\Site;
use Leporello\Schema\Template;
use Leporello\Schema\Text;
use Leporello\Schema\Toggle;
use Leporello\Schema\Tone;

// Presets: a configured Field under a name, reused across the Schema.
$titel = static fn () => Text::make('title', 'Titel')->required()->maxLength(70);
$ueberschrift = static fn () => Text::make('titel', 'Überschrift')->maxLength(70);

return Site::make()
    ->languages('de', 'en')
    ->tones(
        Tone::make('hell', 'Hell')
            ->tokens(bg: '#fffaf1', fg: '#1e3a4c', muted: '#76665a', accent: '#b46029', onAccent: '#ffffff', line: '#e5d8c4'),
        Tone::make('dunkel', 'Dunkel')
            ->tokens(bg: '#1e3a4c', fg: '#f4ead9', muted: '#b9c8d2', accent: '#e2a46b', onAccent: '#1e3a4c', line: '#3b566a'),
    )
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
                Items::make('fragen', 'Fragen')->required()->fields(
                    Text::make('frage', 'Frage')->required()->maxLength(120),
                    RichText::make('antwort', 'Antwort')->required()
                        ->marks('bold', 'italic', 'link')->nodes('paragraph', 'bulletList'),
                ),
            ),
    )
    ->templates(
        Template::make('home', 'Startseite')->fields(
            $titel(),
            Sections::make('inhalt', 'Inhalt')->required()->allow('hero', 'text', 'bild', 'faq'),
        ),
        Template::make('termin', 'Termin')->fields(
            $titel(),
            Date::make('start', 'Beginn')->required()->withTime(),
            Select::make('kategorie', 'Kategorie')->options(kurs: 'Kurs', fest: 'Fest', markt: 'Markt'),
            Toggle::make('ausgebucht', 'Ausgebucht'),
            Sections::make('inhalt', 'Inhalt')->allow('text', 'bild', 'faq'),
        ),
    );
