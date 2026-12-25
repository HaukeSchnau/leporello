<?php

declare(strict_types=1);

namespace Leporello\Media;

/** Why the library doesn't take a file, as the `code` the panel's API answers. */
enum Refusal: string
{
    case Unknown = 'unknownType';
    case Svg = 'svg';
    case Damaged = 'damaged';
    case HoldsPhp = 'holdsPhp';
    case Mov = 'mov';
    case Fragmented = 'fragmented';
    case Silent = 'noPictureOrSound';
    case Codec = 'codec';
    case WavFormat = 'wavFormat';
    case NoResize = 'noResize';

    /** What the panel tells a person, who has no use for what is wrong inside the file: what to do. */
    public function german(): string
    {
        return match ($this) {
            self::Unknown => 'Diese Art von Datei nimmt die Mediathek nicht. Sie nimmt Bilder als JPEG, PNG, WebP oder GIF, Dokumente als PDF, Ton als MP3, M4A oder WAV und Filme als MP4.',
            self::Svg => 'SVG-Dateien nimmt die Mediathek nicht, weil in ihnen Programme stecken können. Speichere die Grafik als PNG und lade sie dann hoch.',
            self::Damaged => 'Diese Datei ist unvollständig oder beschädigt. Speichere sie in ihrem Programm noch einmal und lade sie dann hoch.',
            self::HoldsPhp => 'In dieser Datei steckt Programmcode, deshalb nimmt die Mediathek sie nicht. Speichere sie in ihrem Programm noch einmal und lade sie dann hoch.',
            self::Mov => 'Das ist ein MOV-Film, den nicht jeder Browser abspielt. Speichere ihn als MP4 mit H.264 und lade ihn dann hoch.',
            self::Fragmented => 'In diesem Film könnten Besucher nicht vor- und zurückspringen. Speichere ihn noch einmal als gewöhnliche MP4 und lade ihn dann hoch.',
            self::Silent => 'In dieser Datei ist weder ein Film noch Ton. Speichere sie in ihrem Programm noch einmal und lade sie dann hoch.',
            self::Codec => 'Diese Datei spielt nicht jeder Browser ab. Speichere einen Film als MP4 mit H.264 und eine Tonaufnahme als MP3 und lade sie dann hoch.',
            self::WavFormat => 'Diese WAV-Datei spielt nicht jeder Browser ab. Speichere die Aufnahme als MP3 und lade sie dann hoch.',
            self::NoResize => 'Dieser Server kann solche Bilder nicht verkleinern. Speichere das Bild als JPEG und lade es dann hoch.',
        };
    }
}
