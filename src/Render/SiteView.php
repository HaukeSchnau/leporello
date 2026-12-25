<?php

declare(strict_types=1);

namespace Leporello\Render;

/** `$site` in every template of a Site whose Schema declares Site Fields: what belongs to the Site and to no Page. */
abstract readonly class SiteView extends View {}
