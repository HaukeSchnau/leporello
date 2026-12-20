<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\ContentError;
use Leporello\Media\Library;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/** Renders the Page at a URL path, in the language the path is in, through its Template. */
final readonly class Renderer
{
    public function __construct(private SiteFiles $site) {}

    /**
     * The Page's HTML, or null when no public Page sits at the canonical $path.
     *
     * @param Dates|null $dates the clock the template reads, from dates(), for a caller that wants
     *     to know the boundaries it compared with
     */
    public function render(string $path, ?Dates $dates = null): ?string
    {
        $tree = UrlTree::of($this->site);
        $found = $tree->page($path);
        if ($found === null) {
            return null;
        }
        [$page, $lang, $urls] = $found;
        $translation = $lang === $this->site->schema()->sourceLanguage() ? null : $lang;

        $dump = $this->site->schema()->toDump();
        $templates = (array) ($dump['templates'] ?? []);
        $values = new Values(
            new Links($tree, $lang, Library::of($this->site)),
            array_map(self::fieldTypes(...), (array) ($dump['embeds'] ?? [])),
            "{$this->site->code}/site/embeds",
        );
        $menu = [];
        foreach ($tree->menu($lang) as [$item, $url]) {
            $title = $item->fieldIn('title', $translation);
            $menu[] = new MenuItem(new Url($item->id, '$path', $url), new Text($item->id, 'title', is_string($title) ? $title : null));
        }

        TemplateClasses::load($this->site->code);

        return self::include($this->template($page->template, $templates), [
            'page' => new (TemplateClasses::page($page->template))(
                $page,
                self::fieldTypes($templates[$page->template] ?? null),
                $values,
                $lang,
                $translation,
                new Hreflang(array_map(static fn (string $url) => $tree->origin . $url, $urls)),
            ),
            'dates' => $dates ?? $this->dates(),
            'menu' => $menu,
        ]);
    }

    /** Fresh date helpers at the current instant, for one render. */
    public function dates(): Dates
    {
        return new Dates(new \DateTimeImmutable('@' . TestHooks::time()), $this->site->schema()->timeZone());
    }

    /**
     * Where a canonical $path that serves no Page sends its visitor, with the status to send. An old URL
     * of a Page goes where the Page is now (Redirects). A path under `/<lang>/` whose Page is there only
     * in the source language goes to it with a 302: a Page without a Translation is never an empty page,
     * and the Translation may come.
     *
     * @return array{301|302, string}|array{410, null}|null
     */
    public function redirect(string $path): ?array
    {
        $tree = UrlTree::of($this->site);
        $location = $tree->redirect($path);

        return Redirects::of($this->site, $tree)->at($path) ?? ($location === null ? null : [302, $location]);
    }

    /** Whether the canonical $path serves a Page. */
    public function has(string $path): bool
    {
        return UrlTree::of($this->site)->page($path) !== null;
    }

    /** The sitemap: every URL that serves a Page, in every language. */
    public function sitemap(): string
    {
        $tree = UrlTree::of($this->site);
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach ($tree->live() as $url) {
            $xml .= '<url><loc>' . htmlspecialchars($tree->origin . $url, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</loc></url>\n";
        }

        return "$xml</urlset>\n";
    }

    /**
     * Only a Template the Schema declares picks a file, so stored Content never names a path.
     *
     * @param array<mixed> $templates the dump's templates
     */
    private function template(string $name, array $templates): string
    {
        $file = "{$this->site->code}/site/templates/$name.php";
        if (!array_key_exists($name, $templates) || !is_file($file)) {
            throw new ContentError("The Template $name has no site/templates/$name.php.");
        }

        return $file;
    }

    /**
     * @param mixed $entry a Template's or an Embed's entry in the dump
     * @return array<string, string> Field name => Field type
     */
    private static function fieldTypes(mixed $entry): array
    {
        $types = [];
        $fields = is_array($entry) ? $entry['fields'] ?? null : null;
        foreach (is_array($fields) ? $fields : [] as $field) {
            if (is_array($field) && is_string($field['name'] ?? null) && is_string($field['type'] ?? null)) {
                $types[$field['name']] = $field['type'];
            }
        }

        return $types;
    }

    /**
     * Renders a Page or Embed template into a buffer, so a template that fails part-way sends
     * nothing, and any PHP warning fails it.
     *
     * @param array<string, mixed> $variables what the template sees, by name
     */
    public static function include(string $template, array $variables): string
    {
        $level = ob_get_level();
        ob_start();
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            (static function (string $templateFile, array $variables): void {
                extract($variables);
                require $templateFile;
            })($template, $variables);

            return (string) ob_get_clean();
        } finally {
            restore_error_handler();
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}
