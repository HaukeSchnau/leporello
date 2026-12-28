<?php

declare(strict_types=1);

namespace Leporello\Backup;

/**
 * How files travel from the webspace to the nightly job: one after the other, each in pieces of at most
 * SIZE bytes. A piece is a line of JSON, `{file, size, modified, from, bytes, sha256}`, and then its bytes.
 * The last line is `{"end": true}`, so an answer that broke off never passes for a short one, and each
 * piece's hash shows a byte that changed on the way. What arrived before the break stays good.
 *
 * @phpstan-type Piece array{file: string, size: int, modified: int, from: int, bytes: string}
 */
final class Pieces
{
    public const int SIZE = 1 << 20;

    public static function send(string $file, int $size, int $modified, int $from, string $bytes): void
    {
        self::line(['file' => $file, 'size' => $size, 'modified' => $modified, 'from' => $from, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]);
        echo $bytes;
        flush();
    }

    /** Sends a file that is in memory. */
    public static function sendWhole(string $file, string $bytes): void
    {
        $size = strlen($bytes);
        for ($from = 0; $from === 0 || $from < $size; $from += self::SIZE) {
            self::send($file, $size, 0, $from, substr($bytes, $from, self::SIZE));
        }
    }

    /** Says that there is no such file, or no longer. */
    public static function sendGone(string $file): void
    {
        self::line(['file' => $file, 'gone' => true]);
    }

    public static function end(): void
    {
        self::line(['end' => true]);
    }

    /** Lets each piece leave PHP as it is sent, so an answer of any length takes little memory. */
    public static function begin(): void
    {
        while (ob_get_level() > 0 && ob_end_clean());
    }

    /**
     * @param resource $stream
     * @return \Generator<int, Piece|string> each piece, or the name of a file that is gone
     * @throws CutShort where the answer breaks off, or a byte of it changed
     */
    public static function read($stream): \Generator
    {
        while (true) {
            $line = fgets($stream, 8192);
            $head = is_string($line) && str_ends_with($line, "\n") ? json_decode($line, true) : null;
            if (!is_array($head)) {
                throw new CutShort('The answer broke off.');
            }
            if (($head['end'] ?? null) === true) {
                return;
            }
            ['file' => $file, 'size' => $size, 'modified' => $modified, 'from' => $from, 'bytes' => $length, 'sha256' => $sha256] = $head + ['file' => null, 'size' => null, 'modified' => null, 'from' => null, 'bytes' => null, 'sha256' => null];
            if (is_string($file) && ($head['gone'] ?? null) === true) {
                yield $file;
                continue;
            }
            if (!is_string($file) || !is_int($size) || !is_int($modified) || !is_int($from) || !is_int($length) || $length < 0 || $length > self::SIZE) {
                throw new CutShort('The answer is not made of pieces of files.');
            }
            $bytes = $length === 0 ? '' : (string) stream_get_contents($stream, $length);
            if (strlen($bytes) !== $length) {
                throw new CutShort('The answer broke off.');
            }
            if (hash('sha256', $bytes) !== $sha256) {
                throw new CutShort('A byte changed on the way.');
            }
            yield ['file' => $file, 'size' => $size, 'modified' => $modified, 'from' => $from, 'bytes' => $bytes];
        }
    }

    /** @param array<string, mixed> $head */
    private static function line(array $head): void
    {
        echo json_encode($head, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
    }
}
