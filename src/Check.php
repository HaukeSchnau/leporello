<?php

declare(strict_types=1);

namespace Leporello;

use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Schema\Site;

/**
 * The Content part of `leporello check`: every invalid value on every Page, each named by its file
 * and Field path, so an agent can fix them all in one pass.
 *
 * @phpstan-type Problem array{file: string, page?: string, field?: string, message: string}
 */
final readonly class Check
{
    public function __construct(
        private string $site,
        private Site $schema,
    ) {}

    /** @return list<Problem> */
    public function __invoke(): array
    {
        $problems = [];
        foreach (Pages::files("$this->site/content") as $path) {
            array_push($problems, ...$this->page(substr($path, strlen($this->site) + 1)));
        }

        return $problems;
    }

    /** @return list<Problem> */
    private function page(string $file): array
    {
        $json = file_get_contents("$this->site/$file");
        if ($json === false) {
            return [['file' => $file, 'message' => 'cannot be read']];
        }
        try {
            [$decoded, $invalidUtf8] = Json::decodeInvalidUtf8($json);
            $page = Page::fromDecoded($decoded, $file);
        } catch (\JsonException $e) {
            return [['file' => $file, 'message' => "is not valid JSON: {$e->getMessage()}"]];
        } catch (ContentError $e) {
            return [['file' => $file, 'message' => $e->getMessage()]];
        }

        $problems = [];
        $found = [];
        foreach ($invalidUtf8 as $at) {
            if (count($at) >= 2 && $at[0] === 'fields') {
                $found[(string) $at[1]] = ['is not valid UTF-8'];
            } else {
                $problems[] = ['file' => $file, 'page' => $page->id, 'message' => implode('.', $at) . ' is not valid UTF-8'];
            }
        }
        $template = $this->schema->template($page->template);
        if ($template === null) {
            return [...$problems, ['file' => $file, 'page' => $page->id, 'message' => "uses the Template $page->template, which the Schema does not declare"]];
        }
        foreach ($template->pageProblems($page->fields(), $found) as $problem) {
            $problems[] = ['file' => $file, 'page' => $page->id] + $problem;
        }

        return $problems;
    }
}
