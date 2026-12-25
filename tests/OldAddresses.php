<?php

declare(strict_types=1);

namespace Leporello\Tests;

/** Writes the fixture Site's `site/redirects.php`, in the Site's repository or in the live release. Needs FixtureSite or Webspace. */
trait OldAddresses
{
    /** @param array<string, mixed> $rules */
    private function redirectOldAddresses(array $rules): void
    {
        $code = is_dir("$this->site/releases") ? "$this->site/releases/test" : $this->site;
        file_put_contents("$code/site/redirects.php", "<?php\n\nreturn " . var_export($rules, true) . ";\n");
    }
}
