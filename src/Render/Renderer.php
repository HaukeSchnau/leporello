<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Page;
use Leporello\ContentError;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/** Renders the Page at a URL path through its Template. */
final readonly class Renderer
{
    /** A slug: lower-case letters and digits, joined by single hyphens. */
    private const string SEGMENT = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    public function __construct(private SiteFiles $site) {}

    /**
     * The Page's HTML, or null when no public Page sits at the canonical $path.
     *
     * @param Dates|null $dates the clock the template reads, from dates(), for a caller that wants
     *     to know the boundaries it compared with
     */
    public function render(string $path, ?Dates $dates = null): ?string
    {
        $page = $this->page($path);
        if ($page === null) {
            return null;
        }

        $dump = $this->site->schema()->toDump();
        $templates = (array) ($dump['templates'] ?? []);
        $values = new Values(
            new Links($this->site),
            array_map(self::fieldTypes(...), (array) ($dump['embeds'] ?? [])),
            "{$this->site->code}/site/embeds",
        );

        return self::include($this->template($page->template, $templates), [
            'page' => new PageView($page, self::fieldTypes($templates[$page->template] ?? null), $values),
            'dates' => $dates ?? $this->dates(),
        ]);
    }

    /** Fresh date helpers at the current instant, for one render. */
    public function dates(): Dates
    {
        return new Dates(new \DateTimeImmutable('@' . TestHooks::time()), $this->site->schema()->timeZone());
    }

    /** Whether a public Page sits at the canonical $path. */
    public function has(string $path): bool
    {
        return $this->page($path) !== null;
    }

    /** The canonical path of the Page at $tree in `content/`, such as `termine/brotbackkurs`. */
    public function urlOf(string $tree): string
    {
        return $tree === 'home' ? '/' : "/$tree/";
    }

    private function page(string $path): ?Page
    {
        $file = $this->pageFile($path);
        if ($file === null) {
            return null;
        }
        $page = Page::fromJson((string) file_get_contents($file), substr($file, strlen(dirname($this->site->content)) + 1));

        return $page->status === 'draft' ? null : $page;
    }

    /**
     * The URL tree: `/` is `content/home/`, and `/termine/brotbackkurs/` is that folder. A canonical
     * path ends in a slash, so each Page has one path and one cache file.
     */
    private function pageFile(string $path): ?string
    {
        if ($path !== '/' && (!str_starts_with($path, '/') || !str_ends_with($path, '/'))) {
            return null;
        }
        $segments = $path === '/' ? ['home'] : explode('/', substr($path, 1, -1));
        foreach ($segments as $segment) {
            if (preg_match(self::SEGMENT, $segment) !== 1) {
                return null;
            }
        }
        $root = realpath($this->site->content);
        $file = realpath($this->site->content . '/' . implode('/', $segments) . '/page.json');

        return $root !== false && $file !== false && str_starts_with($file, "$root/") ? $file : null;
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
     * @param array<string, object> $variables what the template sees, by name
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
