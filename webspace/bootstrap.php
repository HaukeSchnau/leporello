<?php

declare(strict_types=1);

// The root of a release, required by the webspace's index.php. The release sits in releases/<ID>/.
require __DIR__ . '/vendor/autoload.php';

Leporello\Http\Front::serve(webspace: dirname(__DIR__, 2), release: __DIR__);
