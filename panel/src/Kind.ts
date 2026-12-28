import * as Effect from "effect/Effect"
import type { Api } from "./Api.ts"

// What a media file is to a person: an image, a PDF, sound or a film. The server tells the kinds apart
// by the same first bytes (src/Media/Upload.php), and a file Field names the kinds it takes.

export const ALL = ["image", "pdf", "audio", "video"] as const
export type Kind = (typeof ALL)[number]

/** The files of each kind, as the panel's lists name them. */
export const PLURAL: Readonly<Record<Kind, string>> = { image: "Bilder", pdf: "PDF", audio: "Audio", video: "Filme" }

/** What a person's device offers for upload. */
export const ACCEPT: Readonly<Record<Kind, string>> = { image: "image/*", pdf: "application/pdf", audio: "audio/mpeg,audio/mp4,audio/wav,.mp3,.m4a,.wav", video: "video/mp4,.mp4" }

const SHORT: Readonly<Record<string, string>> = { "application/pdf": "PDF", "audio/mpeg": "MP3", "audio/mp4": "M4A", "audio/wav": "WAV", "video/mp4": "MP4" }

/** The kind of a stored file's type. */
export const of = (type: string): Kind => ALL.find((kind) => type.startsWith(`${kind}/`)) ?? "pdf"

/** What people call a type that has no picture. */
export const short = (type: string): string => SHORT[type] ?? "Bild"

/** A size as people read it, in the thousands the website counts in (src/Render/File.php), so that one file has one size. */
export const size = (bytes: number): string => {
  const kilobytes = Math.max(1, Math.round(bytes / 1000))
  return kilobytes < 1000 ? `${kilobytes} KB` : `${(bytes / 1_000_000).toLocaleString("de-DE", { minimumFractionDigits: 1, maximumFractionDigits: 1 })} MB`
}

/** The most a host takes, in the units its settings are written in. */
export const limit = (bytes: number): string => `${(bytes / 1024 / 1024).toLocaleString("de-DE", { maximumFractionDigits: 1 })} MB`

/** What to do about a WAV, which has about ten times the size of an MP3 of the same sound. */
export const WAV_IS_LARGE = "Als MP3 ist dieselbe Aufnahme etwa zehnmal kleiner und spielt bei Besuchern schneller los."

/** Whether a stored file is a WAV that takes a visitor's phone a while to load. */
export const isLargeWav = (version: Api.Version): boolean => version.type === "audio/wav" && version.size > 20 * 1024 * 1024

/** A version by its measures: an image's pixels, any other file's type and size. */
export const measures = (version: Api.Version): string =>
  version.width === undefined || version.height === undefined ? `${short(version.type)}, ${size(version.size)}` : `${version.width} × ${version.height} px`

/** What a Field or the library takes, and how large it may be on this host. A photo has no limit to name, since the browser shrinks it. */
export const limits = (kinds: ReadonlyArray<Kind>, maxBytes: Readonly<Record<Kind, number>>): string =>
  kinds.map((kind) => (kind === "image" ? "Bilder" : `${{ pdf: "PDF", audio: "MP3, M4A und WAV", video: "MP4" }[kind]} bis ${limit(maxBytes[kind])}`)).join(", ")

/**
 * The kind of a file that goes to the server as it is, by its first bytes, or null for one the browser
 * has to open and shrink first. A GIF goes as it is, because a canvas would keep only its first picture.
 */
export const asItIs = (file: Blob): Effect.Effect<Kind | null> =>
  Effect.promise(async () => {
    const bytes = new Uint8Array(await file.slice(0, 12).arrayBuffer())
    const text = String.fromCharCode(...bytes)
    if (text.startsWith("GIF8")) return "image"
    if (text.startsWith("%PDF-")) return "pdf"
    // An iPhone's HEIC photo is made of the same boxes as a film, and the browser turns it into a JPEG.
    if (text.slice(4, 8) === "ftyp") return /^(?:hei|hev|mif1|msf1|avi)/.test(text.slice(8)) ? null : text.startsWith("M4", 8) ? "audio" : "video"
    if (text.startsWith("RIFF") && text.startsWith("WAVE", 8)) return "audio"
    return text.startsWith("ID3") || (bytes[0] === 0xff && ((bytes[1] ?? 0) & 0xe6) === 0xe2) ? "audio" : null
  })

export * as Kind from "./Kind.ts"
