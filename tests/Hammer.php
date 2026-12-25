<?php

declare(strict_types=1);

namespace Leporello\Tests;

/**
 * Visitors as the release spike's hammer had them: 16 at once, each asking for a page and then the
 * stylesheet the page links, as a browser does. Some ask with a query string, so PHP answers; the
 * rest may get the HTML cache. It records what each answer was, and report() judges them once the
 * releases are known.
 *
 * Each release's layout says "Ausgabe <n>" and links its own hashed stylesheet. PHP names the
 * release in `X-Leporello-Release`. An answer is mixed when those disagree.
 */
final class Hammer
{
    private const int CONCURRENCY = 16;

    /** @var list<array{path: string, status: int, release: ?string, edition: ?int, css: ?string}> */
    private array $pages = [];

    /** @var list<string> */
    private array $failed = [];

    private int $next = 0;

    /**
     * @param string $address where the server listens, `127.0.0.1:<port>`
     * @param string $host the Site's host
     * @param list<string> $paths the paths the visitors ask for, in turn
     */
    public function __construct(private string $address, private string $host, private array $paths) {}

    /** @param \Closure(): bool $while */
    public function runWhile(\Closure $while): void
    {
        $this->run($while);
    }

    /**
     * Asks for four seconds while these cached files come and go. A Publish deletes each once; here it happens
     * all the time, so some requests find a file and can't open it.
     */
    public function runWhileTheyGo(string ...$cached): void
    {
        foreach ($cached as $file) {
            copy($file, "$file.kept");
        }
        $code = 'for ($end = microtime(true) + 4; microtime(true) < $end; usleep(50)) { foreach (array_slice($argv, 1) as $file) { @link("$file.kept", $file); } usleep(50); foreach (array_slice($argv, 1) as $file) { @unlink($file); } }';
        $publishes = proc_open([PHP_BINARY, '-r', $code, '--', ...array_values($cached)], [], $pipes);
        if ($publishes === false) {
            throw new \RuntimeException('Could not start PHP.');
        }
        $this->runWhile(static fn (): bool => proc_get_status($publishes)['running']);
        proc_close($publishes);
    }

    public function runFor(float $seconds): void
    {
        $end = microtime(true) + $seconds;
        $this->run(static fn (): bool => microtime(true) < $end);
    }

    /**
     * @param array<string, int> $releases each release ID with the edition its layout names
     * @return array{pages: int, failed: list<string>, mixed: list<string>, servedBy: array<string, int>}
     */
    public function report(array $releases): array
    {
        $mixed = [];
        $servedBy = [];
        $cssOf = [];
        foreach ($this->pages as $page) {
            $at = "{$page['path']} from " . ($page['release'] ?? 'the cache');
            if ($page['edition'] === null) {
                $mixed[] = "$at names no edition";
                continue;
            }
            if ($page['release'] !== null) {
                $servedBy[$page['release']] = ($servedBy[$page['release']] ?? 0) + 1;
                if (($releases[$page['release']] ?? null) !== $page['edition']) {
                    $mixed[] = "$at shows Ausgabe {$page['edition']}";
                }
            }
            $cssOf[$page['edition']] ??= $page['css'];
            if ($cssOf[$page['edition']] !== $page['css']) {
                $mixed[] = "$at links {$page['css']}, another page of Ausgabe {$page['edition']} {$cssOf[$page['edition']]}";
            }
        }

        return ['pages' => count($this->pages), 'failed' => array_slice($this->failed, 0, 20), 'mixed' => array_slice($mixed, 0, 20), 'servedBy' => $servedBy];
    }

    /** @param \Closure(): bool $while */
    private function run(\Closure $while): void
    {
        $multi = curl_multi_init();
        for ($i = 0; $i < self::CONCURRENCY; $i++) {
            $this->add($multi, $this->paths[$this->next++ % count($this->paths)]);
        }
        $active = self::CONCURRENCY;
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
            while (($info = curl_multi_info_read($multi)) !== false) {
                $handle = $info['handle'];
                if (!$handle instanceof \CurlHandle) {
                    continue;
                }
                $path = curl_getinfo($handle, CURLINFO_PRIVATE);
                $path = is_string($path) ? $path : '';
                $css = $this->record($path, $handle, (string) curl_multi_getcontent($handle));
                curl_multi_remove_handle($multi, $handle);
                $active--;
                if ($css !== null) {
                    // The visitor's browser asks for the stylesheet right away, whatever happens meanwhile.
                    $this->add($multi, $css);
                    $active++;
                } elseif ($while()) {
                    $this->add($multi, $this->paths[$this->next++ % count($this->paths)]);
                    $active++;
                }
            }
        } while ($active > 0);
        curl_multi_close($multi);
    }

    private function add(\CurlMultiHandle $multi, string $path): void
    {
        $handle = curl_init("http://$this->address$path");
        $port = substr($this->address, strrpos($this->address, ':') + 1);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ["Host: $this->host:$port"],
            CURLOPT_PRIVATE => $path,
        ]);
        curl_multi_add_handle($multi, $handle);
    }

    /** @return string|null the stylesheet a page links, for the visitor to fetch next */
    private function record(string $path, \CurlHandle $handle, string $response): ?string
    {
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
        $head = substr($response, 0, $headerSize);
        $body = substr($response, $headerSize);
        if ($status !== 200) {
            $this->failed[] = "$path answered $status" . ($status === 0 ? ': ' . curl_error($handle) : ': ' . substr(trim(strip_tags($body)), 0, 120));

            return null;
        }
        if (str_starts_with($path, '/assets/') || preg_match('~\.(?:ics|xml|json|txt)\z~', $path) === 1) {
            return null;
        }
        $release = preg_match('/^X-Leporello-Release: (\S+)/mi', $head, $match) === 1 ? $match[1] : null;
        $edition = preg_match_all('/Ausgabe (\d+)/', $body, $editions) === 1 ? (int) $editions[1][0] : null;
        $css = preg_match('~href="(/assets/site\.[0-9a-f]{16}\.css)"~', $body, $link) === 1 ? $link[1] : null;
        $this->pages[] = ['path' => $path, 'status' => $status, 'release' => $release, 'edition' => $edition, 'css' => $css];
        if ($css === null) {
            $this->failed[] = "$path links no stylesheet";
        }

        return $css;
    }
}
