<?php

declare(strict_types=1);

namespace Leporello\Media;

/**
 * An MP4 or M4A, which is a tree of boxes, each with its size and its type. Phones write where a film
 * was shot into several of them: `udta` and `meta` hold it as text, XMP sits in a `uuid`, a dashcam
 * uses `free`, and an iPhone, a GoPro or a drone records it along the way as a track of its own. So
 * only the boxes a player needs stay, and only the tracks with picture and sound. Everything else
 * becomes a `free` box of zeros. No byte moves, so the offsets that lead a player to each sample
 * stay right.
 *
 * What a camera puts into the compressed picture itself, or hides between the samples of a film, no box
 * says, so it stays.
 */
final class Mp4
{
    /** The boxes that stay, by the box that holds them, `file` for the outermost. Those with an entry of their own are looked into. */
    private const array KEPT = [
        'file' => ['ftyp', 'moov', 'mdat'],
        'moov' => ['mvhd', 'trak'],
        'trak' => ['tkhd', 'edts', 'tapt', 'mdia'],
        'mdia' => ['mdhd', 'hdlr', 'elng', 'minf'],
        'minf' => ['vmhd', 'smhd', 'hdlr', 'dinf', 'stbl'],
        'stbl' => ['stsd', 'stts', 'ctts', 'cslg', 'stss', 'stps', 'stsh', 'sdtp', 'stsc', 'stsz', 'stz2', 'stco', 'co64', 'sgpd', 'sbgp', 'subs', 'saiz', 'saio'],
    ];

    /**
     * What every browser plays, by the kind of track. Not HEVC, ALAC and Opus, which some lack, nor AV1,
     * which Safari plays only where the device has a decoder for it, nor VP9, which it expects in WebM.
     */
    private const array CODECS = ['vide' => ['avc1', 'avc3'], 'soun' => ['mp4a']];

    /** A film has a few hundred boxes. More than this is a file made to keep the server busy. */
    private const int MAX_BOXES = 10_000;

    /** The largest sample table read of a track that goes: about 250,000 samples. */
    private const int MAX_TABLE = 1 << 20;

    private int $boxes = 0;
    private int $blanked = 0;
    /** @var array{int, int} where the box that describes every track starts and ends */
    private array $moov = [0, 0];

    /** @param resource $file */
    private function __construct(private $file, private int $size, private string $name) {}

    /** Whether a file that starts with $head is made of boxes, as an MP4 is, and a MOV or an iPhone's HEIC photo too. */
    public static function starts(string $head): bool
    {
        return substr($head, 4, 4) === 'ftyp';
    }

    /**
     * Checks that the boxes fill the file from its first byte to its last, and takes out in place what
     * no player needs.
     *
     * @param string $path a file of the Site's own, never the person's
     * @param string $name the client's file name, for messages
     * @return 'audio/mp4'|'video/mp4' what its tracks make it
     */
    public static function clean(string $path, string $name): string
    {
        $file = fopen($path, 'r+');
        if ($file === false) {
            throw new \RuntimeException("Could not open $path.");
        }
        try {
            return (new self($file, (int) filesize($path), $name))->cleaned();
        } finally {
            fclose($file);
        }
    }

    /** @return 'audio/mp4'|'video/mp4' */
    private function cleaned(): string
    {
        $brand = $this->read(8, 4);
        if ($brand === 'qt  ') {
            throw new Refused(Refusal::Mov, "$this->name is a QuickTime film (MOV), which not every browser plays. Save it as MP4 with H.264.");
        }
        $top = $this->inside(0, $this->size);
        $moov = array_values(array_filter($top, static fn (array $box): bool => $box[0] === 'moov'));
        if (count($moov) !== 1 || !in_array('mdat', array_column($top, 0), true)) {
            throw new Refused(Refusal::Silent, "$this->name is no MP4 with a film or sound in it.");
        }
        $this->moov = [$moov[0][1], $moov[0][3]];
        $inMoov = $this->inside($moov[0][2], $moov[0][3]);
        if (in_array('mvex', array_column($inMoov, 0), true)) {
            throw new Refused(Refusal::Fragmented, "$this->name is a fragmented MP4, as a live recording writes it, in which a browser cannot seek. Save it as an ordinary MP4.");
        }
        // The pictures an M4A may have are its chapters' covers, not a film.
        $isAudio = str_starts_with($brand, 'M4A') || str_starts_with($brand, 'M4B');
        $kinds = [];
        foreach ($inMoov as [$type, $start, $from, $to]) {
            if ($type !== 'trak') {
                continue;
            }
            $kind = $this->kind($from, $to);
            if ($kind === 'soun' || ($kind === 'vide' && !$isAudio)) {
                $kinds[$kind] = true;
                $this->checkCodec($kind, $from, $to);
                $this->keepWithin('trak', $from, $to);
            } else {
                $this->blankSamples($from, $to);
                $this->free($start, $from, $to);
            }
        }
        if ($kinds === []) {
            throw new Refused(Refusal::Silent, "$this->name is no MP4 with a film or sound in it.");
        }
        foreach ([...$top, ...$inMoov] as [$type, $start, $from, $to]) {
            if (!in_array($type, [...self::KEPT['file'], ...self::KEPT['moov']], true)) {
                $this->free($start, $from, $to);
            }
        }

        return isset($kinds['vide']) ? 'video/mp4' : 'audio/mp4';
    }

    /** Frees every box below a kept one that no player needs. */
    private function keepWithin(string $parent, int $from, int $to): void
    {
        foreach ($this->inside($from, $to) as [$type, $start, $inner, $end]) {
            if (!in_array($type, self::KEPT[$parent], true)) {
                $this->free($start, $inner, $end);
            } elseif (isset(self::KEPT[$type])) {
                $this->keepWithin($type, $inner, $end);
            }
        }
    }

    /**
     * The boxes that fill the bytes $from to $to.
     *
     * @return list<array{string, int, int, int}> each one's type, where it starts, and where its content starts and ends
     */
    private function inside(int $from, int $to): array
    {
        $boxes = [];
        while ($from < $to) {
            $head = $this->read($from, 16);
            $size = self::number($head, 0);
            $type = substr($head, 4, 4);
            $header = 8;
            if ($size === 1) {
                $size = self::number($head, 8) << 32 | self::number($head, 12);
                $header = 16;
            }
            if ($size < $header || $size > $to - $from) {
                throw $this->damaged();
            }
            if (++$this->boxes > self::MAX_BOXES) {
                throw new Refused(Refusal::Damaged, "$this->name has more parts than a film has.");
            }
            $boxes[] = [$type, $from, $from + $header, $from + $size];
            $from += $size;
        }

        return $boxes;
    }

    /** @return ?array{int, int} where the content of the box at $path below $from to $to starts and ends */
    private function find(int $from, int $to, string ...$path): ?array
    {
        foreach ($path as $type) {
            $found = null;
            foreach ($this->inside($from, $to) as [$candidate, , $inner, $end]) {
                $found ??= $candidate === $type ? [$inner, $end] : null;
            }
            if ($found === null) {
                return null;
            }
            [$from, $to] = $found;
        }

        return [$from, $to];
    }

    /** What a track holds, as its handler says it: `vide`, `soun`, or something else. */
    private function kind(int $from, int $to): string
    {
        $handler = $this->find($from, $to, 'mdia', 'hdlr');

        return $handler === null ? '' : $this->read($handler[0] + 8, 4);
    }

    /** @param 'soun'|'vide' $kind */
    private function checkCodec(string $kind, int $from, int $to): void
    {
        $descriptions = $this->find($from, $to, 'mdia', 'minf', 'stbl', 'stsd') ?? throw $this->damaged();
        // The table starts with its version and its length.
        $codecs = array_column($this->inside($descriptions[0] + 8, $descriptions[1]), 0);
        if ($codecs === []) {
            throw $this->damaged();
        }
        foreach (array_diff($codecs, self::CODECS[$kind]) as $codec) {
            $codec = preg_match('/\A[\x20-\x7E]{4}\z/', $codec) === 1 ? $codec : '?';
            throw new Refused(Refusal::Codec, "$this->name holds " . ($kind === 'vide' ? 'a picture' : 'sound') . " as $codec, which not every browser plays. Save it as MP4 with H.264 and AAC.");
        }
    }

    /** Overwrites the samples of a track that goes, which its tables find: how many a chunk has, how large each is, and where each chunk starts. */
    private function blankSamples(int $from, int $to): void
    {
        $perChunk = $this->table($from, $to, 'stsc');
        $sizes = $this->table($from, $to, 'stsz');
        $wide = $this->table($from, $to, 'co64');
        $offsets = $wide === [] ? array_slice($this->table($from, $to, 'stco'), 2) : [];
        for ($i = 2; $i + 1 < count($wide); $i += 2) {
            $offsets[] = $wide[$i] << 32 | $wide[$i + 1];
        }
        // Every table starts with its version, and `stsz` then says one size for all samples, or 0.
        [, $size, $count] = $sizes + [0, 0, 0];
        $sample = 0;
        $run = 2;
        foreach ($offsets as $chunk => $at) {
            while (($perChunk[$run + 3] ?? PHP_INT_MAX) <= $chunk + 1) {
                $run += 3;
            }
            $samples = min($perChunk[$run + 1] ?? 0, $count - $sample);
            $length = $size > 0 ? $size * $samples : array_sum(array_slice($sizes, 3 + $sample, max(0, $samples)));
            $sample += $samples;
            if ($at + $length > $this->size || ($at < $this->moov[1] && $at + $length > $this->moov[0])) {
                throw $this->damaged();
            }
            $this->blank($at, $at + $length);
        }
        if ($sample < $count || ($offsets !== [] && $count === 0)) {
            throw $this->damaged();
        }
    }

    /** @return list<int> a sample table as its 32-bit numbers, empty when the track has none */
    private function table(int $from, int $to, string $type): array
    {
        $table = $this->find($from, $to, 'mdia', 'minf', 'stbl', $type);
        if ($table === null) {
            return [];
        }
        [$start, $end] = $table;
        if ($end - $start > self::MAX_TABLE) {
            throw new Refused(Refusal::Damaged, "$this->name has a data track too long to take out. Save it as a new MP4 without it.");
        }
        /** @var array<int, int>|false $numbers */
        $numbers = $end - $start < 4 ? [] : unpack('N*', $this->read($start, ($end - $start) & ~3));

        return array_values($numbers === false ? [] : $numbers);
    }

    /** Turns a box into a `free` one of the same size, which holds nothing. */
    private function free(int $start, int $from, int $to): void
    {
        fseek($this->file, $start + 4);
        fwrite($this->file, 'free');
        $this->blank($from, $to);
    }

    private function blank(int $from, int $to): void
    {
        $this->blanked += $to - $from;
        // Each byte goes once, or twice in a track. A file whose tables name the same bytes over and over would take for ever.
        if ($this->blanked > 2 * $this->size) {
            throw $this->damaged();
        }
        fseek($this->file, $from);
        for ($left = $to - $from; $left > 0; $left -= 1 << 16) {
            fwrite($this->file, str_repeat("\0", min($left, 1 << 16)));
        }
    }

    private function read(int $at, int $length): string
    {
        fseek($this->file, $at);

        return (string) stream_get_contents($this->file, $length);
    }

    private static function number(string $bytes, int $at): int
    {
        $number = strlen($bytes) < $at + 4 ? false : unpack('N', $bytes, $at);

        return is_array($number) && is_int($number[1]) ? $number[1] : 0;
    }

    private function damaged(): Refused
    {
        return new Refused(Refusal::Damaged, "$this->name is cut short or damaged.");
    }
}
