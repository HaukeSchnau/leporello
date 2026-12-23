<?php

declare(strict_types=1);

// Writes a phone photo for the panel's browser tests, made as tests/TestImages.php makes them: four
// coloured quadrants that a viewer applying the EXIF orientation sees in TestImages::CORNERS order at
// <width> × <height>, with the camera's Make and a GPS latitude beside the tag.
//
// Arguments: the file to write, the width, the height and the orientation tag, 1 to 8.

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $file, $width, $height, $orientation] = $argv + [5 => null];

$camera = new class {
    use Leporello\Tests\TestImages;

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    public function photo(int $width, int $height, int $orientation): string
    {
        return self::quadrants($width, $height, $orientation);
    }
};

file_put_contents((string) $file, $camera->photo(max(1, (int) $width), max(1, (int) $height), (int) $orientation));
