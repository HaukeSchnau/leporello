<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/** Changes the fixture Site's `site/config.php`, in the Site's repository or in the live release. Needs FixtureSite or Webspace. */
trait SiteConfig
{
    /**
     * Merges $settings into the config's top-level keys, and drops a key set to null. A test server
     * that should see the change starts after it.
     *
     * @param array<string, mixed> $settings
     */
    private function configure(array $settings): void
    {
        $file = is_dir("$this->site/releases") ? "$this->site/releases/test/site/config.php" : "$this->site/site/config.php";
        $config = require $file;
        Assert::assertIsArray($config);
        $config = array_filter([...$config, ...$settings], static fn (mixed $value): bool => $value !== null);
        file_put_contents($file, "<?php\n\nreturn " . var_export($config, true) . ";\n");
    }
}
