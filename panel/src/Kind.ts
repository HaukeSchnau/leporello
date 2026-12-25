import * as Effect from "effect/Effect"
import type { Api } from "./Api.ts"

// What a media file is to a person: an image, a PDF, sound or a film. The server tells the kinds apart
// by the same first bytes (src/Media/Upload.php), and a file Field names the kinds it takes.

export const ALL = ["image", "pdf", "audio", "video"] as const
export type Kind = (typeof ALL)[number]

/** The files of each kind, as the panel's lists name them. */
export const PLURAL: Readonly<Record<Kind, string>> = { image: "Bilder", pdf: "PDF", audio: "Audio", video: "Filme" }

/** What a person's device offers for upload. */
export const ACCEPT: Readonly<Record<Kind, string>> = { image: "image/*", pdf: "application/pdf", audio: "audio/mpeg,audio/mp4,.mp3,.m4a", video: "video/mp4,.mp4" }

const SHORT: Readonly<Record<string, string>> = { "application/pdf": "PDF", "audio/mpeg": "MP3", "audio/mp4": "M4A", "video/mp4": "MP4" }

/** The kind of a stored file's type. */
export const of = (type: string): Kind => ALL.find((kind) => type.startsWith(`${kind}/`)) ?? "pdf"

/** What people call a type that has no picture. */
export const short = (type: string): string => SHORT[type] ?? "Bild"

/** A size as people read it. */
export const size = (bytes: number): string =>
  bytes < 1024 * 1000
    ? `${Math.max(1, Math.round(bytes / 1024)).toLocaleString("de-DE")} KB`
    : `${(bytes / 1024 / 1024).toLocaleString("de-DE", { maximumFractionDigits: 1 })} MB`

/** A version by its measures: an image's pixels, any other file's type and size. */
export const measures = (version: Api.Version): string =>
  version.width === undefined || version.height === undefined ? `${short(version.type)}, ${size(version.size)}` : `${version.width} × ${version.height} px`

/** What a Field or the library takes, and how large it may be on this host. A photo has no limit to name, since the browser shrinks it. */
export const limits = (kinds: ReadonlyArray<Kind>, maxBytes: Readonly<Record<Kind, number>>): string =>
  kinds.map((kind) => (kind === "image" ? "Bilder" : `${{ pdf: "PDF", audio: "MP3 und M4A", video: "MP4" }[kind]} bis ${size(maxBytes[kind])}`)).join(", ")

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
    return text.startsWith("ID3") || (bytes[0] === 0xff && ((bytes[1] ?? 0) & 0xe6) === 0xe2) ? "audio" : null
  })

export * as Kind from "./Kind.ts"
