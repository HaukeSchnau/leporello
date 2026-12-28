<?php

declare(strict_types=1);

use Leporello\Schema\RichText;
use Leporello\Schema\Sections;
use Leporello\Schema\SectionType;
use Leporello\Schema\Site;
use Leporello\Schema\Template;
use Leporello\Schema\Text;
use Leporello\Schema\Tone;

return Site::make()
    ->languages('de')
    ->tones(
        Tone::make('hell', 'Hell')
            ->tokens(bg: '#ffffff', fg: '#1f2328', muted: '#59636e', accent: '#0b5cad', onAccent: '#ffffff', line: '#d1d9e0'),
    )
    ->kit(
        SectionType::make('text', 'Text')
            ->variants(normal: 'Normal')
            ->tones('hell')
            ->fields(
                RichText::make('text', 'Text')->required()
                    ->marks('bold', 'italic', 'link')->nodes('paragraph', 'heading', 'bulletList', 'orderedList')->headingLevels(2, 3),
            ),
    )
    ->templates(
        Template::make('seite', 'Seite')->fields(
            Text::make('title', 'Titel')->required()->maxLength(70),
            Sections::make('inhalt', 'Inhalt')->allow('text')->startsWith('text'),
        ),
    );
