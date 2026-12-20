<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Page;
use Leporello\ContentError;
use Leporello\SiteFiles;

/** Renders the Page at a URL path through its Template. */
final readonly class Renderer
{
    /** A slug: lower-case letters and digits, joined by single hyphens. */
    private const string SEGMENT = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    public function __construct(private SiteFiles $site) {}

    /** The Page's HTML, or null when no public Page sits at the canonical $path. */
    public function render(string $path): ?string
    {
        $page = $this->page($path);
        if ($page === null) {
            return null;
        }

        $templates = (array) ($this->site->schema()->toDump()['templates'] ?? []);

        return self::include(
            $this->template($page->template, $templates),
            $this->view($page, self::fieldTypes($templates[$page->template] ?? null)),
            new Dates(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
        );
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
     * `$page` as an instance of its Template's typed class, which `leporello build` wrote.
     *
     * @param array<string, string> $fieldTypes
     */
    private function view(Page $page, array $fieldTypes): PageView
    {
        $classes = "{$this->site->code}/build/classes.php";
        if (!is_file($classes)) {
            throw new ContentError('build/classes.php is missing: run leporello build.');
        }
        require_once $classes;
        $class = 'Site\\' . TemplateClasses::page($page->template);
        if (!is_a($class, PageView::class, true)) {
            throw new ContentError("build/classes.php has no class for the Template $page->template: run leporello build.");
        }

        return new $class($page, $fieldTypes);
    }

    /** @return array<string, string> Field name => Field type */
    private static function fieldTypes(mixed $template): array
    {
        $types = [];
        $fields = is_array($template) ? $template['fields'] ?? null : null;
        foreach (is_array($fields) ? $fields : [] as $field) {
            if (is_array($field) && is_string($field['name'] ?? null) && is_string($field['type'] ?? null)) {
                $types[$field['name']] = $field['type'];
            }
        }

        return $types;
    }

    /** Renders into a buffer, so a template that fails part-way sends nothing, and any PHP warning fails it. */
    private static function include(string $template, PageView $page, Dates $dates): string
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
            (static function (PageView $page, Dates $dates, string $templateFile): void {
                require $templateFile;
            })($page, $dates, $template);

            return (string) ob_get_clean();
        } finally {
            restore_error_handler();
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}
