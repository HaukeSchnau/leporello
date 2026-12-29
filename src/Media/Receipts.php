<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\Content\Ids;
use Leporello\SiteFiles;

/**
 * What became of each file the panel sent, for a panel whose session or connection ended before the answer
 * came. The panel names an upload by a ULID of its own, and asks for it after the next login.
 *
 * A receipt is `storage/state/uploads/<ULID>`. It is locked while the server takes the file in, so whoever asks
 * meanwhile waits for the end, also when the process dies. It only grows, by a line each time: `begun`, the file's ID
 * before anything is stored, and `stored` once it is in the library or waits to go online with others. A process killed between
 * the last two leaves the ID, and the library says whether the file made it. `alone` comes from another request, one that
 * puts the person's files online while this one is still under way: nobody comes for it any more.
 *
 * `stored` is what counts. A new version writes it in one step with the person's draft (Pending), so a file sent again
 * under its key does nothing, whatever the person chose, published or discarded since. With it stands the answer, for
 * as long as nothing was erased: it may name what an erasure took away, so that goes and the bare word stays.
 */
final readonly class Receipts
{
    /** The panel asks no longer than this after it sent a file (panel/src/Uploads.ts). */
    private const int KEPT_DAYS = 30;

    private const string BEGUN = 'begun';
    private const string ALONE = 'alone';
    private const string STORED = 'stored';

    private string $folder;

    public function __construct(SiteFiles $site, private string $author)
    {
        $this->folder = $site->storage('state/uploads');
    }

    public static function isKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/\A' . Ids::ULID . '\z/', $key) === 1;
    }

    /**
     * Answers an upload under the receipt $key, from before the server has read any of it, and one that was answered
     * before with the same again.
     *
     * @param \Closure(\Closure(string): void): array{int, string, array<string, string>} $answer gets what notes
     *     the file's ID, for just before it is stored, and gives the response
     * @param ?\Closure(): array{int, string, array<string, string>} $done what to say to one that is stored and whose
     *     answer is gone; without it the upload runs again, which a file the library knows by its bytes may
     * @return array{int, string, array<string, string>}
     */
    public function during(string $key, \Closure $answer, ?\Closure $done = null): array
    {
        foreach (glob("$this->folder/*") ?: [] as $old) {
            if (@filemtime($old) < time() - self::KEPT_DAYS * 86400) {
                @unlink($old);
            }
        }
        $receipt = fopen("$this->folder/$key", 'a+') ?: throw new \RuntimeException("Could not open storage/state/uploads/$key.");
        flock($receipt, LOCK_EX);
        try {
            $lines = (string) stream_get_contents($receipt, offset: 0);
            $before = $this->answerIn($lines) ?? ($done !== null && $this->isStored($lines) ? $done() : null);
            if ($before !== null) {
                return $before;
            }
            $note = function (string $line) use ($receipt): void {
                fwrite($receipt, "$this->author $line\n");
                fflush($receipt);
            };
            $note(self::BEGUN);
            $response = $answer($note);
            if ($response[0] < 300) {
                $note(self::STORED . ' ' . json_encode($response, JSON_THROW_ON_ERROR));
            }

            return $response;
        } finally {
            fclose($receipt);
        }
    }

    /**
     * Notes that the upload $key of $author is done. Pending calls it as part of the step that writes what the upload
     * changed, so the two hold together, and again when it finishes what a dead request left.
     *
     * @param string $site the Site's folder
     */
    public static function done(string $site, string $key, string $author): void
    {
        $path = "$site/storage/state/uploads/$key";
        if (!in_array("$author " . self::STORED, explode("\n", (string) @file_get_contents($path)), true)) {
            file_put_contents($path, "$author " . self::STORED . "\n", FILE_APPEND);
        }
    }

    /**
     * Whether the server stored the file of $key, once it is done with it.
     *
     * @param \Closure(string): bool $holds whether the library, or a set that waits, has the file with an ID
     */
    public function has(string $key, \Closure $holds): bool
    {
        $receipt = @fopen("$this->folder/$key", 'r');
        if ($receipt === false) {
            return false;
        }
        flock($receipt, LOCK_SH);
        $lines = explode("\n", (string) stream_get_contents($receipt));
        fclose($receipt);
        foreach ($lines as $line) {
            [$author, $what] = [...explode(' ', $line, 2), ''];
            if ($author === $this->author && !in_array($what, [self::BEGUN, self::ALONE], true) && (self::is($what, self::STORED) || $holds($what))) {
                return true;
            }
        }

        return false;
    }

    /** Takes the answer out of every receipt, since it may name what was erased. That the upload is done stays. */
    public static function forgetAnswers(SiteFiles $site): void
    {
        foreach (glob($site->storagePath('state/uploads') . '/*') ?: [] as $path) {
            $lines = (string) @file_get_contents($path);
            $bare = preg_replace('/^(\S+ ' . self::STORED . ') .*$/m', '$1', $lines);
            if ($bare !== $lines) {
                file_put_contents($path, $bare, LOCK_EX);
            }
        }
    }

    /** @return ?array{int, string, array<string, string>} what the upload was answered whose receipt says $lines */
    private function answerIn(string $lines): ?array
    {
        $start = "$this->author " . self::STORED . ' ';
        foreach (explode("\n", $lines) as $line) {
            $answer = str_starts_with($line, $start) ? json_decode(substr($line, strlen($start)), true) : null;
            if (is_array($answer) && is_int($answer[0] ?? null) && is_string($answer[1] ?? null) && is_array($answer[2] ?? null)) {
                return [$answer[0], $answer[1], array_filter($answer[2], static fn (mixed $value, mixed $name): bool => is_string($value) && is_string($name), ARRAY_FILTER_USE_BOTH)];
            }
        }

        return null;
    }

    private function isStored(string $lines): bool
    {
        return array_filter(explode("\n", $lines), fn (string $line): bool => self::is($line, "$this->author " . self::STORED)) !== [];
    }

    private static function is(string $what, string $word): bool
    {
        return $what === $word || str_starts_with($what, "$word ");
    }

    /**
     * Tells the person's uploads that are still under way to put their files online themselves. Called before
     * asking which files wait, as an upload asks isAlone() after its file does: so one of the two sees the other.
     */
    public function leaveAlone(): void
    {
        foreach (glob("$this->folder/*") ?: [] as $path) {
            $receipt = @filemtime($path) < time() - 86400 ? false : @fopen($path, 'r');
            if ($receipt === false) {
                continue;
            }
            $isUnderWay = !flock($receipt, LOCK_SH | LOCK_NB);
            if ($isUnderWay && str_contains((string) stream_get_contents($receipt), "$this->author " . self::BEGUN . "\n")) {
                file_put_contents($path, "$this->author " . self::ALONE . "\n", FILE_APPEND);
            }
            fclose($receipt);
        }
    }

    /** Whether the upload under way with $key puts its file online itself. The same file may have been sent before under that key. */
    public function isAlone(string $key): bool
    {
        $lines = explode("\n", (string) @file_get_contents("$this->folder/$key"));
        $begun = array_search("$this->author " . self::BEGUN, array_reverse($lines, true), true);

        return in_array("$this->author " . self::ALONE, array_slice($lines, (int) $begun), true);
    }
}
