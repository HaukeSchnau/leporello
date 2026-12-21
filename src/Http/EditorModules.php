<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Schema\Site;
use Leporello\SiteFiles;

/**
 * The editor modules a Site ships for its custom Field types: `site/editors/<type>.js`, one ES
 * module per type, served under `/panel/editors/<type>.<hash>.js` to people logged in to the panel.
 * Only the module of a type the Schema declares is ever read, so no other file of the Site's code
 * can be fetched this way. The name holds a hash of the bytes, so a Deploy that changes a module
 * changes its URL.
 */
final readonly class EditorModules
{
    public const string PREFIX = '/panel/editors/';

    private function __construct(
        private string $folder,
        private Site $schema,
    ) {}

    public static function of(SiteFiles $site): self
    {
        return new self("$site->code/site/editors", $site->schema());
    }

    /** @return array<string, string> the URL of each module by the Field type it edits */
    public function urls(): array
    {
        $urls = [];
        foreach ($this->schema->fieldTypeNames() as $type) {
            $bytes = $this->bytes($type);
            if ($bytes !== null) {
                $urls[$type] = self::PREFIX . "$type." . self::hash($bytes) . '.js';
            }
        }

        return $urls;
    }

    /**
     * @param string $path the URL path, below `/panel/editors/`
     * @return array{int, string, array<string, string>} status, body and headers
     */
    public function answer(string $path): array
    {
        if (preg_match('~\A/panel/editors/([a-z][a-z0-9]*(?:-[a-z0-9]+)*)\.([0-9a-f]{16})\.js\z~', $path, $match) !== 1) {
            return self::missing();
        }
        $bytes = $this->bytes($match[1]);

        return $bytes === null || self::hash($bytes) !== $match[2] ? self::missing() : [200, $bytes, [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]];
    }

    /** The module of a declared Field type, when the Site ships one as a file right in `site/editors/`. */
    private function bytes(string $type): ?string
    {
        if (!$this->schema->hasFieldType($type)) {
            return null;
        }
        $base = realpath($this->folder);
        $file = realpath("$this->folder/$type.js");
        if ($base === false || $file === false || $file !== "$base/$type.js" || !is_file($file)) {
            return null;
        }
        $bytes = @file_get_contents($file);

        return $bytes === false ? null : $bytes;
    }

    private static function hash(string $bytes): string
    {
        return substr(hash('sha256', $bytes), 0, 16);
    }

    /** @return array{int, string, array<string, string>} */
    private static function missing(): array
    {
        return [404, "<!doctype html>\n<meta charset=\"utf-8\">\n<title>Not Found</title>\n<h1>Not Found</h1>\n", []];
    }
}
