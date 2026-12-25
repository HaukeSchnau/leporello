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

    /** The largest sample table read: about 4 million samples, a day of sound. */
    private const int MAX_TABLE = 1 << 24;

    private int $boxes = 0;
    private int $blanked = 0;
    /** @var non-empty-list<array{int, int}> where the content of each `mdat` starts and ends, in the order of the file */
    private array $media = [[0, 0]];

    /** @param resource $file */
    private function __construct(private $file, private int $size, private string $name) {}

    /** Whether a file that starts with $head is made of boxes, as an MP4 is, and a MOV or an iPhone's HEIC photo too. */
    public static function starts(string $head): bool
    {
        return substr($head, 4, 4) === 'ftyp';
    }

    /**
     * Checks that the boxes fill the file from its first byte to its last, and takes out in place what
     * no player needs. What it wrote is read again: the same tracks must be there, with the same samples.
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
        [$kept, $gone, $needless] = $this->parts();
        $samples = $this->samples($kept);
        foreach ($gone as [$start, $from, $to]) {
            $this->blankSamples($from, $to);
            $this->free($start, $from, $to);
        }
        foreach ($needless as [$start, $from, $to]) {
            $this->free($start, $from, $to);
        }
        foreach ($kept as [, $from, $to]) {
            $this->keepWithin('trak', $from, $to);
        }
        $this->boxes = 0;
        if ($this->parts()[0] !== $kept || $this->samples($kept) !== $samples) {
            throw $this->damaged();
        }

        return in_array('vide', array_column($kept, 0), true) ? 'video/mp4' : 'audio/mp4';
    }

    /**
     * The tracks that stay, each with its kind and where its content starts and ends, then the tracks and
     * the other boxes that go, each with where it starts and where its content starts and ends.
     *
     * @return array{non-empty-list<array{'soun'|'vide', int, int}>, list<array{int, int, int}>, list<array{int, int, int}>}
     */
    private function parts(): array
    {
        // After a size of 64 bits, the content starts later.
        $brand = $this->read(self::number($this->read(0, 4), 0) === 1 ? 16 : 8, 4);
        if ($brand === 'qt  ') {
            throw new Refused(Refusal::Mov, "$this->name is a QuickTime film (MOV), which not every browser plays. Save it as MP4 with H.264.");
        }
        $top = $this->inside(0, $this->size, true);
        $moov = array_values(array_filter($top, static fn (array $box): bool => $box[0] === 'moov'));
        $media = array_values(array_filter($top, static fn (array $box): bool => $box[0] === 'mdat'));
        if (count($moov) !== 1 || $media === []) {
            throw new Refused(Refusal::Silent, "$this->name is no MP4 with a film or sound in it.");
        }
        $this->media = array_map(static fn (array $box): array => [$box[2], $box[3]], $media);
        $inMoov = $this->inside($moov[0][2], $moov[0][3]);
        if (in_array('mvex', array_column($inMoov, 0), true)) {
            throw new Refused(Refusal::Fragmented, "$this->name is a fragmented MP4, as a live recording writes it, in which a browser cannot seek. Save it as an ordinary MP4.");
        }
        // The pictures an M4A may have are its chapters' covers, not a film.
        $isAudio = str_starts_with($brand, 'M4A') || str_starts_with($brand, 'M4B');
        [$kept, $gone, $needless] = [[], [], []];
        foreach ($inMoov as [$type, $start, $from, $to]) {
            $kind = $type === 'trak' ? $this->kind($from, $to) : '';
            if ($kind === 'soun' || ($kind === 'vide' && !$isAudio)) {
                $this->checkCodec($kind, $from, $to);
                $kept[] = [$kind, $from, $to];
            } elseif ($type === 'trak') {
                $gone[] = [$start, $from, $to];
            } elseif (!in_array($type, self::KEPT['moov'], true)) {
                $needless[] = [$start, $from, $to];
            }
        }
        if ($kept === []) {
            throw new Refused(Refusal::Silent, "$this->name is no MP4 with a film or sound in it.");
        }
        foreach ($top as [$type, $start, $from, $to]) {
            if (!in_array($type, self::KEPT['file'], true)) {
                $needless[] = [$start, $from, $to];
            }
        }

        return [$kept, $gone, $needless];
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
     * @param bool $isFile whether that is the whole file, whose last box may be an `mdat` that runs to its end
     * @return list<array{string, int, int, int}> each one's type, where it starts, and where its content starts and ends
     */
    private function inside(int $from, int $to, bool $isFile = false): array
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
            } elseif ($size === 0 && $isFile && $type === 'mdat') {
                $size = $to - $from;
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

    /** Overwrites the samples of a track that goes. */
    private function blankSamples(int $from, int $to): void
    {
        $chunks = $this->chunks($from, $to);
        foreach ($chunks as [$at, $end]) {
            if (!$this->isMedia($at, $end)) {
                throw $this->damaged();
            }
            $this->blank($at, $end);
        }
        if (!$chunks->getReturn()) {
            throw $this->damaged();
        }
    }

    /**
     * The samples of $tracks, as one hash.
     *
     * @param list<array{string, int, int}> $tracks from parts()
     */
    private function samples(array $tracks): string
    {
        $hash = hash_init('xxh128');
        $left = 2 * $this->size;
        foreach ($tracks as [, $from, $to]) {
            foreach ($this->chunks($from, $to) as [$at, $end]) {
                $left -= $end - $at;
                if ($left < 0) {
                    throw $this->damaged();
                }
                fseek($this->file, $at);
                hash_update_stream($hash, $this->file, $end - $at);
            }
        }

        return hash_final($hash);
    }

    /**
     * Where each chunk of a track starts and ends, which its tables say: how many samples a chunk has, how
     * large each is, and where each chunk starts.
     *
     * @return \Generator<int, array{int, int}, mixed, bool> whether the chunks hold every sample the tables name
     */
    private function chunks(int $from, int $to): \Generator
    {
        $perChunk = $this->table($from, $to, 'stsc');
        $sizes = $this->table($from, $to, 'stsz');
        $offsets = $this->table($from, $to, 'co64');
        $width = $offsets === '' ? 4 : 8;
        $offsets = $offsets === '' ? $this->table($from, $to, 'stco') : $offsets;
        // Every table starts with its version, and `stsz` then says one size for all samples, or 0.
        [$size, $count] = [self::number($sizes, 4), self::number($sizes, 8)];
        [$sample, $run] = [0, 8];
        for ($chunk = 1, $i = 8; $i + $width <= strlen($offsets); $chunk++, $i += $width) {
            $at = $width === 4 ? self::number($offsets, $i) : self::number($offsets, $i) << 32 | self::number($offsets, $i + 4);
            while ($run + 12 < strlen($perChunk) && self::number($perChunk, $run + 12) <= $chunk) {
                $run += 12;
            }
            $samples = min(self::number($perChunk, $run + 4), $count - $sample);
            $length = $size > 0 ? $size * $samples : self::sum($sizes, 12 + 4 * $sample, $samples);
            $sample += $samples;
            if ($at < 0 || $at + $length > $this->size) {
                throw $this->damaged();
            }
            if ($length > 0) {
                yield [$at, (int) ($at + $length)];
            }
        }

        return $sample === $count && ($size > 0 || strlen($sizes) >= 12 + 4 * $count) && ($count > 0 || strlen($offsets) <= 8);
    }

    /** The sum of $count numbers in $table from $at on, a few at a time: PHP takes 16 bytes for each it unpacks, and a chunk may hold millions. */
    private static function sum(string $table, int $at, int $count): int
    {
        $sum = 0;
        for ($end = $at + 4 * $count; $at < $end; $at += 1 << 16) {
            $sum += (int) array_sum(unpack('N*', substr($table, $at, min(1 << 16, $end - $at))) ?: []);
        }

        return $sum;
    }

    /** Whether the bytes $at to $end lie in one `mdat`, where samples are. */
    private function isMedia(int $at, int $end): bool
    {
        [$box, $after] = [0, count($this->media)];
        while ($after - $box > 1) {
            $middle = intdiv($box + $after, 2);
            [$box, $after] = $this->media[$middle][0] <= $at ? [$middle, $after] : [$box, $middle];
        }

        return $at >= $this->media[$box][0] && $end <= $this->media[$box][1];
    }

    /** The bytes of a sample table, empty when the track has none. */
    private function table(int $from, int $to, string $type): string
    {
        [$start, $end] = $this->find($from, $to, 'mdia', 'minf', 'stbl', $type) ?? [0, 0];
        if ($end - $start > self::MAX_TABLE) {
            throw new Refused(Refusal::Damaged, "$this->name has a track of more samples than Leporello can check.");
        }

        return $this->read($start, $end - $start);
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
