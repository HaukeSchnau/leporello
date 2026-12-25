<?php

declare(strict_types=1);

namespace Leporello\Content;

/** The host fails to read a file or folder of `content/` that is there, so nobody can say which Pages the Site has. */
final class Unreadable extends \RuntimeException
{
    public function __construct(public readonly string $path)
    {
        parent::__construct("The host cannot read $path.");
    }

    /** Whether $path is still listed in its folder. Without access to the folder, `file_exists` would deny it. */
    public static function isThere(string $path): bool
    {
        return in_array(basename($path), @scandir(dirname($path)) ?: [], true);
    }
}
