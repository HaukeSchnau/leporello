<?php

declare(strict_types=1);

namespace Leporello\Content;

use Leporello\Media\Library;
use Leporello\Media\MediaFile;
use Leporello\Render\UrlTree;
use Leporello\Schema\Site;

/**
 * Gives each Translation that is written as `{value}` alone its `source`, for whoever writes `page.json` or
 * `media.json` without Leporello, such as an import: leaving `source` out says that the Translation is made
 * from the source text beside it.
 *
 * It never touches a Translation that has a `source`, even a wrong one, so a stale one stays stale. One that
 * translates nothing gets none and is answered with the reason, so `check` keeps naming it.
 *
 * @phpstan-type Left array{file: string, lang: string, field: string, message: string}
 * @phpstan-type Answer array{stamped: array<string, int>, left: list<Left>}
 */
final class StampTranslations
{
    /** @var array<string, int> how many Translations got a source, by file */
    private array $stamped = [];

    /** @var list<Left> */
    private array $left = [];

    public function __construct(private readonly Pages $pages, private readonly Library $library, private readonly Site $schema) {}

    /**
     * Its caller holds the Site lock.
     *
     * @return Answer
     */
    public function __invoke(): array
    {
        foreach ($this->pages->paths() as $id => $path) {
            $page = $before = $this->pages->get($id);
            $template = $this->schema->template($before->template);
            $sources = $this->sources($before->translations(), "content/$path/page.json", fn (string $field): array => match (true) {
                $field === UrlTree::SLUG => [Translations::source(basename($path)), ''],
                $template === null => [null, "the Schema does not declare the Template $before->template"],
                default => Translations::sourceOrProblem($field, $before, $template, $this->schema),
            });
            foreach ($sources as [$lang, $field, $translation]) {
                $page = $page->withTranslation($lang, $field, $translation);
            }
            if ($page !== $before) {
                $this->pages->write($page);
            }
        }
        foreach ($this->library->ids() as $id) {
            $before = $this->library->get($id);
            if ($before === null) {
                continue;
            }
            $file = $before;
            $sources = $this->sources($before->translations(), "media/$id/media.json", static fn (string $field): array => match (true) {
                !isset(MediaFile::fields()[$field]) => [null, Library::notAField($field)],
                $before->field($field) === null => [null, Translations::NOTHING],
                default => [Translations::source($before->field($field)), ''],
            });
            foreach ($sources as [$lang, $field, $translation]) {
                $file = $file->withTranslation($lang, $field, $translation);
            }
            if ($file !== $before) {
                $this->library->write($file);
            }
        }

        return ['stamped' => $this->stamped, 'left' => $this->left];
    }

    /**
     * The Translations of one file that lack a source, each with the one it gets. What gets none is noted.
     *
     * @param array<string, mixed> $translations each language's, as stored
     * @param \Closure(string): array{?string, string} $source the hash of the source value at a path, or null and why there is none
     * @return list<array{string, string, \stdClass}> language, path and Translation
     */
    private function sources(array $translations, string $file, \Closure $source): array
    {
        $stamped = [];
        foreach ($translations as $lang => $byPath) {
            foreach ($byPath instanceof \stdClass ? get_object_vars($byPath) : [] as $field => $translation) {
                $field = (string) $field;
                if (!$translation instanceof \stdClass || !Translations::lacksSource($translation)) {
                    continue;
                }
                [$hash, $problem] = match (true) {
                    !in_array($lang, $this->schema->translationLanguages(), true) => [null, "the Site does not translate into $lang"],
                    $translation->value === null => [null, Translations::EMPTY],
                    default => $source($field),
                };
                if ($hash === null) {
                    $this->left[] = ['file' => $file, 'lang' => $lang, 'field' => $field, 'message' => $problem];
                } else {
                    $stamped[] = [$lang, $field, (object) ['value' => $translation->value, 'source' => $hash]];
                }
            }
        }
        if ($stamped !== []) {
            $this->stamped[$file] = count($stamped);
        }

        return $stamped;
    }
}
