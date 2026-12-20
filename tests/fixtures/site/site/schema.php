<?php

declare(strict_types=1);

use Leporello\Schema\Date;
use Leporello\Schema\Email;
use Leporello\Schema\Image;
use Leporello\Schema\Link;
use Leporello\Schema\Number;
use Leporello\Schema\RichText;
use Leporello\Schema\Select;
use Leporello\Schema\Site;
use Leporello\Schema\Tel;
use Leporello\Schema\Template;
use Leporello\Schema\Text;
use Leporello\Schema\Time;
use Leporello\Schema\Toggle;

// A preset: a configured Field under a name, reused across the Schema.
$titel = static fn () => Text::make('title', 'Titel')->required()->maxLength(70);

return Site::make()
    ->languages('de', 'en')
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
    );
