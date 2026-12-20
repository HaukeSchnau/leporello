<?php

declare(strict_types=1);

use Leporello\Schema\Site;
use Leporello\Schema\Template;
use Leporello\Schema\Text;

return Site::make()
    ->languages('de', 'en')
    ->hosts('backstube-moewe.test')
    ->templates(
        Template::make('seite', 'Seite')->fields(
            Text::make('title', 'Titel')->required()->maxLength(70),
        ),
    );
