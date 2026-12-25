<?php

declare(strict_types=1);

// PHP's built-in server runs this for every request of `leporello serve`. A Deploy never uploads it.
require (string) getenv('LEPORELLO_AUTOLOAD');

Leporello\Serve::answer((string) getcwd(), (string) getenv('LEPORELLO_SERVE'));
