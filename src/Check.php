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
use Leporello\Render\ListPart;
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
     * Page wins, so nobody could reach that filter. The same goes for a numbered page of the list or of a filter.
     *
     * @return list<Problem>
     */
    private function hiddenFilters(UrlState $state): array
    {
        $pages = UrlState::pagesIn($this->content, $this->schema->translationLanguages());
        $urls = $state->urls();
        $at = [];
        $numbered = [];
        foreach ($urls as $path => $byLang) {
            foreach (($pages[$path] ?? null)?->status === 'draft' ? [] : $byLang as $lang => $url) {
                $at[$url] = [$path, $lang];
                $number = ListPart::number(basename($url), $lang);
                if ($number !== null && $number > 1) {
                    $numbered[rtrim(dirname($url), '/') . '/'][$number] = $url;
                }
            }
        }
        $problems = [];
        $hides = function (string $url, string $what) use (&$problems, $at, $state): void {
            [$by, $lang] = $at[$url];
            $problems[] = ['file' => "content/$by/page.json", 'page' => (string) $state->id((string) $by)]
                + ($lang === $this->schema->sourceLanguage() ? ['field' => '$path'] : ['field' => UrlTree::SLUG, 'lang' => $lang])
                + ['message' => "its URL $url hides $what"];
        };
        foreach ($urls as $path => $byLang) {
            $page = $pages[$path] ?? null;
            $template = $page === null || $page->status === 'draft' ? null : $this->schema->template($page->template);
            foreach ($byLang as $url) {
                $lists = [$url];
                foreach ($template?->filters($this->schema) ?? [] as $option) {
                    if (isset($at["$url$option/"])) {
                        $hides("$url$option/", "the filter $option of the list at $url");
                    } else {
                        // What is below a Page at a filter's address is that Page's.
                        $lists[] = "$url$option/";
                    }
                }
                foreach ($template?->pageSize() === null ? [] : $lists as $list) {
                    foreach ($numbered[$list] ?? [] as $number => $candidate) {
                        $hides($candidate, "page $number of the list at $list");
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
     * each part of its list and its Feeds, each Template as a new Page starts, with nothing in it but its
     * defaults, and the Kit preview. Each one that throws is named with its language when that is not the
     * source language, and with the Section's path when a Section threw, and the message starts at the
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
        $cuts = [];
        $renderer = new Renderer($site);
        foreach ($renderer->all(drafts: true) as ['at' => $at, 'address' => $address, 'rendered' => $e]) {
            if (!$e instanceof \Throwable) {
                $cuts += $e->undeclaredCuts;
                continue;
            }
            [$page, $lang] = [$address->page, $address->lang];
            $problems[] = ['file' => "content/$at/page.json", 'page' => $page->id]
                + ($e instanceof SectionError ? ['field' => $e->field] : [])
                + ($lang === $source ? [] : ['lang' => $lang])
                + ['message' => self::reason($e, $site->code)];
        }
        foreach ($renderer->unreachableFeeds() as [$at, $page, $lang, $url]) {
            $problems[] = ['file' => "content/$at/page.json", 'page' => $page->id]
                + ($lang === $source ? ['field' => '$path'] : ['field' => UrlTree::SLUG, 'lang' => $lang])
                + ['message' => "its Feed would be at $url, which is " . ($url === '/sitemap.xml' ? 'the sitemap' : "the home Page's") . ', so nobody can reach it; give the Page another address'];
        }
        foreach ($cuts as [$owner, $field, $crop]) {
            $problems[] = ['file' => 'site/schema.php', 'message' => "a template cuts the photo of $field in $owner to $crop, and the Field doesn't say so, so the client never sees that shape: add ->crops('$crop') to it"];
        }
        foreach ($renderer->newPageFailures() as $template => $e) {
            $problems[] = ['file' => "site/templates/$template.php", 'message' => 'on a new Page: ' . self::reason($e, $site->code)];
        }
        foreach ((new Kit($site))->failures() as [$type, $label, $e]) {
            $problems[] = ['file' => "site/sections/$type.sample.json", 'message' => "in the Kit preview as $label: " . self::reason($e, $site->code)];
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
        foreach ($addresses->all() as $address) {
            ['path' => $path, 'query' => $query, 'to' => $to] = $address;
            // The Site's own URL in full, on any of its hosts, leads where its path does.
            if (preg_match('~\Ahttps?://([^/?#]+)(.*)\z~i', $to, $url) === 1 && in_array(strtolower($url[1]), $site->config()->hosts, true)) {
                $to = str_starts_with($url[2], '/') ? $url[2] : "/$url[2]";
            }
            $id = substr($to, 0, strcspn($to, '?#'));
            $message = match (true) {
                $query === [] && ($renderer->serves($path) || $renderer->serves(rtrim($path, '/'))) => 'never redirects, because a Page has this URL',
                Ids::isMedia($id) => $library->url($id) === null ? "leads to $id, which the media library does not have" : null,
                str_starts_with($to, '/') => self::deadEnd($to, $addresses, $renderer),
                !str_starts_with($id, 'pg_') => null,
                $tree->byId($id) === null => "leads to $id, which is no Page",
                $tree->byId($id)[0]->status === 'draft' => "leads to $id, which is a draft, so visitors get a 404",
                default => self::deadEnd((string) ($renderer->leadsTo($address)[1] ?? ''), $addresses, $renderer),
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
        $parameters = OldAddresses::parameters($query);
        $page = rtrim($path, '/') . '/';
        $served = $renderer->serves($page) || $renderer->serves($path);
        $location = $served ? null : $renderer->redirect($page)[1] ?? null;

        return match (true) {
            $parameters !== [] && $addresses->at($path, $parameters) !== null,
            !$served && $addresses->at($path) !== null => "leads to $to, which is an old address itself: name where that one leads",
            $served, str_contains(basename($path), '.'), OldAddresses::isTaken($page) => null,
            $renderer->redirect($page) === null, $location !== null && $renderer->has($location) && !$renderer->serves($location) => "leads to $to, where no Page is",
            default => null,
        };
    }

    /** What a render threw, after the place in the Site's code when there is one: `site/…/x.php:12: message`. */
    private static function reason(\Throwable $e, string $code): string
    {
        $where = self::where($e, $code);

        return ($where === null ? '' : "$where: ") . self::cause($e)->getMessage();
    }

    /** What a Section's template threw, for a SectionError around it. */
    private static function cause(\Throwable $e): \Throwable
    {
        return $e instanceof SectionError ? $e->getPrevious() ?? $e : $e;
    }

    /** `site/…/x.php:12`, the first file and line in the Site's own code that what a render threw passed, or null. */
    public static function where(\Throwable $e, string $code): ?string
    {
        $e = self::cause($e);
        foreach ([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()] as $frame) {
            $file = $frame['file'] ?? '';
            if (str_starts_with($file, "$code/site/")) {
                return substr($file, strlen($code) + 1) . ':' . ($frame['line'] ?? 0);
            }
        }

        return null;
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
