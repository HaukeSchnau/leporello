<?php

declare(strict_types=1);

// Stems one word per line from stdin with the PHP stemmer for the language in argv[1]. Test harness for
// StemmerTest; tests/stemwords.mjs does the same with the JS stemmer.

use Leporello\Search\Snowball\SnowballEnglishStemmer;
use Leporello\Search\Snowball\SnowballGermanStemmer;

require dirname(__DIR__) . '/vendor/autoload.php';

$stemmer = match ($argv[1] ?? '') {
    'de' => new SnowballGermanStemmer(),
    'en' => new SnowballEnglishStemmer(),
    default => null,
};
if ($stemmer === null) {
    fwrite(STDERR, "usage: stemwords.php de|en\n");
    exit(2);
}

while (($line = fgets(STDIN)) !== false) {
    echo $stemmer->stemWord(rtrim($line, "\n")), "\n";
}
