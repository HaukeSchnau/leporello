<?php

declare(strict_types=1);

namespace Leporello\Search;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
use Leporello\Changes\ChangeSet;
use Leporello\Changes\FieldChange;
use Leporello\Changes\SiteLock;
use Leporello\Content\Pages;
use Leporello\Http\AfterTheAnswer;
use Leporello\Http\Outbound;
use Leporello\Render\Renderer;
use Leporello\Render\UrlState;
use Leporello\SiteFiles;

/**
 * Tells the search engines that take part in IndexNow, Bing among them, which addresses changed, so they
 * needn't wait for their next visit. A Site takes part once `site/config.php` names its key, which
 * it also serves at `/<key>.txt`, where the engines check that the message comes from the Site.
 *
 * The Change log says what changed, and `storage/indexnow/seq` up to where the engines know it. So any
 * way to Publish counts, the panel, an Assistant, the schedule or the CLI, and the next request to PHP
 * tells of it once its own answer is out. Each change is told once: when that fails, the sitemap still has it.
 */
final readonly class IndexNow
{
    private const string HOST = 'api.indexnow.org';

    private const int TIMEOUT_SECONDS = 3;

    /** The most addresses the protocol allows in one message. */
    private const int MOST = 10_000;

    private function __construct(private SiteFiles $site, private string $key) {}

    public static function afterTheAnswer(SiteFiles $site): void
    {
        $key = $site->config()->indexNow;
        if ($key !== null && $site->webspace !== null) {
            AfterTheAnswer::run((new self($site, $key))->tell(...), 'the search engines did not hear what changed');
        }
    }

    private function tell(): void
    {
        $log = new ChangeLog("{$this->site->content}/.changes/log", new AtomicFiles("{$this->site->content}/.changes/tmp"));
        $file = $this->site->storage('indexnow') . '/seq';
        if (!$this->site->isLive() || @file_get_contents($file) === (string) $log->head()) {
            return;
        }
        // Under the lock, so the head is applied in full and only one request tells of it.
        [$known, $head] = SiteLock::of($this->site)->hold(function () use ($log, $file): array {
            $known = @file_get_contents($file);
            $head = $log->head();
            (new AtomicFiles($this->site->storage('tmp')))->replace($file, (string) $head);

            // A Site that has just begun to take part has nothing to tell yet.
            return [$known === false ? $head : (int) $known, $head];
        });
        $urls = $known < $head ? $this->changed($log, $known) : [];
        if ($urls !== []) {
            $this->send($urls);
        }
    }

    /**
     * The addresses whose answer differs from what it was at $seq: of each Page that changed, where it is
     * and where it was, and of each Page that moved along. An address no visitor could ever open is not among them, nor that of an unlisted Page, which is for whoever has its link.
     *
     * @return list<string>
     */
    private function changed(ChangeLog $log, int $seq): array
    {
        $now = UrlState::of($this->site->content, $this->site->schema());
        $before = $now;
        [$touched, $hidden, $neverSeen] = [[], [], []];
        foreach ($log->since($seq) as [$at, $id, $changes]) {
            if (ChangeSet::isAdoption($id) || $log->changeSet($at)?->migratesTo() !== null) {
                // Neither changes what a visitor sees.
                continue;
            }
            foreach ($changes as $change) {
                $touched[$change->page] = ($touched[$change->page] ?? false) || $change->field !== '$sort';
                if ($change->field === '$status' && $change->before === 'listed') {
                    $hidden[$change->page] = true;
                }
                if (self::deletesUnknown($change)) {
                    $neverSeen[$change->page] = true;
                }
            }
            $before = $before->through($changes, false);
        }
        [$now, $before] = [self::byId($now), self::byId($before)];
        $renderer = new Renderer($this->site);
        $unlisted = [];
        foreach ((new Pages($this->site->content, new AtomicFiles("{$this->site->content}/.changes/tmp")))->all($this->site->schema()) as $page) {
            if ($page->status === 'unlisted') {
                $unlisted[$page->id] = true;
            }
        }
        $urls = [];
        foreach ($now + $before as $id => $_) {
            $here = [...$now[$id] ?? [], ...$before[$id] ?? []];
            if (isset($neverSeen[$id]) || isset($unlisted[$id]) || (!($touched[$id] ?? false) && ($now[$id] ?? []) === ($before[$id] ?? []))) {
                continue;
            }
            foreach (array_unique($here) as $url) {
                if (isset($hidden[$id]) || $renderer->has($url) || ($renderer->redirect($url)[0] ?? 404) !== 404) {
                    $urls[$url] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($urls));
    }

    private static function deletesUnknown(FieldChange $change): bool
    {
        return $change->field === '$page' && $change->after === null && $change->before instanceof \stdClass && in_array($change->before->status ?? null, ['draft', 'unlisted'], true);
    }

    /** @return array<string, list<string>> each Page's URLs by its ID */
    private static function byId(UrlState $state): array
    {
        $byId = [];
        foreach ($state->urls() as $path => $urls) {
            $byId[(string) $state->id((string) $path)] = array_values($urls);
        }

        return $byId;
    }

    /** @param list<string> $urls */
    private function send(array $urls): void
    {
        $origin = $this->site->config()->origin();
        $body = json_encode([
            'host' => $this->site->config()->hosts[0],
            'key' => $this->key,
            'keyLocation' => "$origin/$this->key.txt",
            'urlList' => array_map(static fn (string $url): string => $origin . $url, array_slice($urls, 0, self::MOST)),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $socket = Outbound::connect(self::HOST, self::TIMEOUT_SECONDS);
        if ($socket === false) {
            throw new \RuntimeException(self::HOST . ' cannot be reached');
        }
        stream_set_timeout($socket, self::TIMEOUT_SECONDS);
        fwrite($socket, "POST /indexnow HTTP/1.0\r\nHost: " . self::HOST . "\r\nUser-Agent: Leporello\r\nContent-Type: application/json; charset=utf-8\r\nContent-Length: " . strlen($body) . "\r\n\r\n$body");
        $status = (string) fgets($socket);
        fclose($socket);
        if (preg_match('~\AHTTP/1\.[01] 20[02] ~', $status) !== 1) {
            throw new \RuntimeException(self::HOST . ' answered ' . (trim($status) ?: 'nothing in time'));
        }
    }
}
