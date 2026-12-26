<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/** A second release on a Webspace, whose Schema keeps the course's subtitle out of the search, and Publishes that a Deploy's switch overtakes. */
trait NextRelease
{
    use PausedPublish;

    /** Copies the live release to $name, changes its Schema and points the webspace at it, as a Deploy does. */
    private function switchTo(string $name): void
    {
        self::copyTree($this->release(), "$this->site/releases/$name");
        $schema = "$this->site/releases/$name/site/schema.php";
        $php = str_replace("Text::make('untertitel', 'Untertitel')", "Text::make('untertitel', 'Untertitel')->search(false)", (string) file_get_contents($schema), $count);
        Assert::assertSame(1, $count);
        file_put_contents($schema, $php);
        touch("$this->site/pointers/00000002-$name");
    }

    private function publishTitle(string $page, string $before, string $after): int
    {
        return $this->leporello(['publish', $this->pending($page, 'title', $before, $after)])[0];
    }

    /** @return list<string> the URLs a German search finds */
    private function found(string $query): array
    {
        return array_column($this->search($query)['hits'], 'url');
    }
}
