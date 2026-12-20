<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Changes\Migrate;
use Leporello\Changes\Publish;
use Leporello\Render\HtmlCache;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * The cron tick: a host cron job calls it, so a Site applies what is due even when nobody visits.
 * It runs only the due check, which applies only what is already due and is idempotent, so it
 * takes no secret, and a query string, where a secret would end up in logs, is refused.
 *
 * One tick per window runs, whoever calls. The rest are refused before they read the wake-up, so
 * calling it more often never makes the Site do more.
 */
final readonly class Tick
{
    public const string PATH = '/_leporello/tick';

    /** Short enough that a cron job every minute always gets through. */
    private const int WINDOW_SECONDS = 10;

    public function __construct(private SiteFiles $site, private HtmlCache $cache) {}

    /** @return array{int, string, array<string, string>} status, body and headers */
    public function answer(string $method, string $query): array
    {
        if ($method !== 'GET') {
            return self::json(405, ['error' => 'Der Tick nimmt nur GET an.'], ['Allow' => 'GET']);
        }
        if ($query !== '') {
            return self::json(400, ['error' => 'Der Tick nimmt keine Parameter und kein Geheimnis an.']);
        }
        $wait = $this->claimWindow();
        if ($wait > 0) {
            return self::json(429, ['error' => "Zu viele Ticks. Der nächste läuft in $wait Sekunden."], ['Retry-After' => (string) $wait]);
        }
        // As on any request: behind the format, every due Change set is a format-mismatch.
        if (!Migrate::caughtUp($this->site)) {
            return self::json(503, ['error' => 'Leporello bringt die Inhalte gerade auf den neuen Stand.'], ['Retry-After' => '5']);
        }
        $published = 0;
        if ($this->cache->wakeUpHasPassed()) {
            foreach (Publish::of($this->site, $this->site->schema())->due()['applied'] as $answer) {
                $published += $answer['result'] === 'live' ? 1 : 0;
            }
        }

        return self::json(200, ['published' => $published]);
    }

    /** @return int 0 when this call has the window's run, else the seconds until the next window */
    private function claimWindow(): int
    {
        $file = $this->site->storage('tick') . '/last';
        $handle = fopen($file, 'c+');
        if ($handle === false) {
            throw new \RuntimeException('Could not open storage/tick/last.');
        }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                // Another tick holds it right now, so this window's run is taken.
                return self::WINDOW_SECONDS;
            }
            $now = TestHooks::time();
            $last = (int) stream_get_contents($handle);
            // A clock that went back opens the window again.
            if ($last <= $now && $now < $last + self::WINDOW_SECONDS) {
                return $last + self::WINDOW_SECONDS - $now;
            }
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, "$now\n");

            return 0;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array{int, string, array<string, string>}
     */
    private static function json(int $status, array $body, array $headers = []): array
    {
        return [$status, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            ...$headers,
        ]];
    }
}
