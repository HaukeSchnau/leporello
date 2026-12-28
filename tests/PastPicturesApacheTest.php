<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 on Apache: pictures of files that are gone show in the panel, and to nobody else. */
#[Group('apache')]
final class PastPicturesApacheTest extends TestCase
{
    use FirstAdmin;
    use PastPictures;
    use PublishedSets;
    use SecondFactorLogin;
    use TestImages;
    use ApacheWebspace {
        setUp as private setUpWebspace;
    }

    private const bool SERVES_MEDIA = true;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->logAnnaIn();
    }
}
