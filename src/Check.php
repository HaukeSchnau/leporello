<?php

declare(strict_types=1);

namespace Leporello;

use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Content\Translations;
use Leporello\Media\Library;
use Leporello\Media\Uses;
use Leporello\Render\Kit;
use Leporello\Render\OldAddresses;
use Leporello\Render\Parts;
use Leporello\Render\Renderer;
use Leporello\Render\Sample;
use Leporello\Render\SectionError;
use Leporello\Render\UrlState;
use Leporello\Render\UrlTree;
use Leporello\Schema\Site;
use Leporello\Schema\Template;

/**
 * The Content part of `leporello check`: every invalid value on every Page and in the Kit's sample
 * Content, each named by its file and Field path, so an agent can fix them all in one pass, every
 * reference to a media file that is not in the library, every URL two Pages share or that hides a filter, and every Stale
 * translation.
 *
 * @phpstan-type Problem array{file: string, page?: string, field?: string, lang?: string, message: string}
 * @phpstan-type Stale array{file: string, page: string, lang: string, field: string}
 */
final readonly class Check
{
    /** @param string $content the Site's `content/` folder */
    public function __construct(
        private string $content,
        private Site $schema,
        private Library $library,
    ) {}

    /** @return array{list<Problem>, list<Stale>} */
    public function __invoke(): array
    {
        $problems = [];
        $stale = [];
        foreach (Pages::files($this->content) as $path) {
            [$found, $staleHere] = $this->page($path, 'content' . substr($path, strlen($this->content)));
            array_push($problems, ...$found);
            array_push($stale, ...$staleHere);
        }
        $urls = UrlState::of($this->content, $this->schema);
        foreach ($urls->clashes() as $url => [$lang, $paths]) {
            $ids = array_map(static fn (string $path) => (string) $urls->id($path), $paths);
            foreach ($paths as $i => $path) {
                $problems[] = ['file' => "content/$path/page.json"] + $urls->clash($ids[$i], $lang, $url, $ids);
            }
        }

        array_push($problems, ...$this->hiddenFilters($urls));

        return [$problems, $stale];
    }

    /**
     * Each public Page whose URL is where another Page's list would show the entries of one option: the
     * Page wins, so nobody could reach that filter.
     *
     * @return list<Problem>
     */
    private function hiddenFilters(UrlState $state): array
    {
        $pages = UrlState::pagesIn($this->content, $this->schema->translationLanguages());
        $urls = $state->urls();
        $at = [];
        foreach ($urls as $path => $byLang) {
            foreach (($pages[$path] ?? null)?->status === 'draft' ? [] : $byLang as $lang => $url) {
                $at[$url] = [$path, $lang];
            }
        }
        $problems = [];
        foreach ($urls as $path => $byLang) {
            $page = $pages[$path] ?? null;
            foreach ($page === null ? [] : $this->schema->template($page->template)?->filters($this->schema) ?? [] as $option) {
                foreach ($byLang as $lang => $url) {
                    [$by, $its] = $at["$url$option/"] ?? [null, $lang];
                    if ($by !== null) {
                        $problems[] = ['file' => "content/$by/page.json", 'page' => (string) $state->id((string) $by)]
                            + ($its === $this->schema->sourceLanguage() ? ['field' => '$path'] : ['field' => UrlTree::SLUG, 'lang' => $its])
                            + ['message' => "its URL $url$option/ hides the filter $option of the list at $url"];
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * Every problem of the Kit preview's sample Content: a Section type without its sample file, each
     * value in one that its Field does not accept, and each reference to a media file that is not in the library.
     *
     * @return list<Problem>
     */
    public static function samples(SiteFiles $site, Site $schema): array
    {
        $problems = [];
        $library = Library::of($site);
        foreach ($schema->sectionTypes() as $type) {
            $file = "site/sections/$type->name.sample.json";
            $sample = Sample::of($site->code, $type->name);
            if (is_string($sample)) {
                $problems[] = ['file' => $file, 'message' => $sample];
                continue;
            }
            foreach ($sample->problems($type, $schema) as $problem) {
                $problems[] = ['file' => $file] + $problem;
            }
            $references = Uses::inFields($sample->fields);
            foreach ($sample->pages as $page) {
                foreach (Uses::inFields((object) $page->fields()) as [$media, $field]) {
                    $references[] = [$media, "\$pages/$page->id/$field"];
                }
            }
            foreach ($references as [$media, $field]) {
                if (!$library->holds($media)) {
                    $problems[] = ['file' => $file, 'field' => $field, 'message' => "references $media, which is not in the media library"];
                }
            }
        }

        return $problems;
    }

    /**
     * `check`'s smoke test: every Page, drafts included, rendered in every language it exists in, with
     * each part of its list and its Feeds, and the Kit preview. Each one that throws is named with its language when that is not the source
     * language, and with the Section's path when a Section threw, and the message starts at the
     * Site's file and line that failed. When the parts don't load, no template can run, so that is all it says.
     *
     * @return list<Problem>
     */
    public static function render(SiteFiles $site): array
    {
        $broken = Parts::problem($site->code);
        if ($broken !== null) {
            return [$broken];
        }
        $source = $site->schema()->sourceLanguage();
        $problems = [];
        foreach ((new Renderer($site))->all(drafts: true) as ['at' => $at, 'address' => $address, 'rendered' => $e]) {
            if (!$e instanceof \Throwable) {
                continue;
            }
            [$page, $lang] = [$address->page, $address->lang];
            $thrown = $e instanceof SectionError ? $e->getPrevious() ?? $e : $e;
            $problems[] = ['file' => "content/$at/page.json", 'page' => $page->id]
                + ($e instanceof SectionError ? ['field' => $e->field] : [])
                + ($lang === $source ? [] : ['lang' => $lang])
                + ['message' => self::where($thrown, $site->code) . $thrown->getMessage()];
        }
        foreach ((new Kit($site))->failures() as [$type, $label, $e]) {
            $thrown = $e instanceof SectionError ? $e->getPrevious() ?? $e : $e;
            $problems[] = ['file' => "site/sections/$type.sample.json", 'message' => "in the Kit preview as $label: " . self::where($thrown, $site->code) . $thrown->getMessage()];
        }

        return $problems;
    }

    /**
     * Why the Page can't sit at $path in `content/`, or null when it can. A Page that was at the Site Fields'
     * place before the Schema declared them stays online, and they stay empty until it moves.
     */
    private function misplaced(Page $page, string $path): ?string
    {
        $declared = $this->schema->siteFields() !== null;

        return match (true) {
            $page->id === Page::SITE => $path === Template::SITE && $page->template === Template::SITE ? null : 'has the ID of the Site Fields, which sit at content/site/ with the Template site',
            $declared && $page->template === Template::SITE => 'has the Template of the Site Fields, which only the Page ' . Page::SITE . ' at content/site/ holds',
            $declared && $path === Template::SITE => 'sits where the Site Fields go, so they stay empty and nobody can edit them; give this Page another address',
            default => UrlTree::unreachable($path, $this->schema->reservedSlugs()),
        };
    }

    /**
     * The problems of `site/redirects.php`, each at its address: those of the file, a target that is not
     * there or that visitors can't reach, and an address where a Page sits, which wins.
     *
     * @return list<array{path: string, message: string}>
     */
    public static function oldAddresses(SiteFiles $site): array
    {
        [$addresses, $problems] = $site->oldAddresses();
        $tree = UrlTree::of($site);
        $library = Library::of($site);
        $renderer = new Renderer($site, $tree);
        foreach ($addresses->all() as ['path' => $path, 'query' => $query, 'to' => $to]) {
            $id = substr($to, 0, strcspn($to, '?#'));
            $message = match (true) {
                $query === [] && ($renderer->has($path) || $renderer->has(rtrim($path, '/'))) => 'never redirects, because a Page has this URL',
                Ids::isMedia($id) => $library->url($id) === null ? "leads to $id, which the media library does not have" : null,
                str_starts_with($to, '/') => self::deadEnd($to, $addresses, $renderer),
                !str_starts_with($id, 'pg_') => null,
                $tree->byId($id) === null => "leads to $id, which is no Page",
                $tree->byId($id)[0]->status === 'draft' => "leads to $id, which is a draft, so visitors get a 404",
                default => null,
            };
            if ($message !== null) {
                $problems[] = ['path' => rtrim($path, '/') . ($query === [] ? '' : '/?' . http_build_query($query)), 'message' => $message];
            }
        }

        return $problems;
    }

    /** What is wrong with the path $to that an old address leads to, or null. What only a request can tell, such as a file's URL, passes. */
    private static function deadEnd(string $to, OldAddresses $addresses, Renderer $renderer): ?string
    {
        [$path, $query] = explode('?', explode('#', $to)[0], 2) + [1 => ''];
        parse_str($query, $parameters);
        $page = rtrim($path, '/') . '/';
        $served = $renderer->has($page) || $renderer->has($path);

        return match (true) {
            $parameters !== [] && $addresses->at($path, $parameters) !== null,
            !$served && $addresses->at($path) !== null => "leads to $to, which is an old address itself: name where that one leads",
            $served, str_contains(basename($path), '.'), OldAddresses::isTaken($page) => null,
            $renderer->redirect($page) === null => "leads to $to, where no Page is",
            default => null,
        };
    }

    /** `site/…/x.php:12: `, the first file and line in the Site's own code that the throw passed, or ''. */
    private static function where(\Throwable $e, string $code): string
    {
        foreach ([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()] as $frame) {
            $file = $frame['file'] ?? '';
            if (str_starts_with($file, "$code/site/")) {
                return substr($file, strlen($code) + 1) . ':' . ($frame['line'] ?? 0) . ': ';
            }
        }

        return '';
    }

    /**
     * @param string $file the path as the Site's people know it, from `content/` on
     * @return array{list<Problem>, list<Stale>}
     */
    private function page(string $path, string $file): array
    {
        $json = file_get_contents($path);
        if ($json === false) {
            return [[['file' => $file, 'message' => 'cannot be read']], []];
        }
        try {
            [$decoded, $invalidUtf8] = Json::decodeInvalidUtf8($json);
            $page = Page::fromDecoded($decoded, $file);
        } catch (\JsonException $e) {
            return [[['file' => $file, 'message' => "is not valid JSON: {$e->getMessage()}"]], []];
        } catch (ContentError $e) {
            return [[['file' => $file, 'message' => $e->getMessage()]], []];
        }

        $problems = [];
        $misplaced = $this->misplaced($page, substr(dirname($file), strlen('content/')));
        if ($misplaced !== null) {
            $problems[] = ['file' => $file, 'page' => $page->id, 'message' => $misplaced];
        }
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
            return [[...$problems, ['file' => $file, 'page' => $page->id, 'message' => "uses the Template $page->template, which the Schema does not declare"]], []];
        }
        foreach ($template->pageProblems((object) $page->fields(), $this->schema, $found) as $problem) {
            $problems[] = ['file' => $file, 'page' => $page->id] + $problem;
        }
        foreach (Uses::inPage($page) as $media => $uses) {
            if (!$this->library->holds($media)) {
                foreach ($uses as $use) {
                    $problems[] = ['file' => $file, 'page' => $page->id, 'field' => $use['field']] + (isset($use['lang']) ? ['lang' => $use['lang']] : [])
                        + ['message' => "references $media, which is not in the media library"];
                }
            }
        }
        [$translationProblems, $stale] = Translations::check($page, $template, $this->schema);
        foreach ($translationProblems as $problem) {
            $problems[] = ['file' => $file, 'page' => $page->id] + $problem;
        }

        return [$problems, array_map(static fn (array $translation) => ['file' => $file, 'page' => $page->id] + $translation, $stale)];
    }
}
