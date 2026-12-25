import * as Data from "effect/Data"
import * as Effect from "effect/Effect"

// The library's master is made here, before upload (spec: Image pipeline, Master). A phone's 48 MP
// photo is far over a 128 MB host's pixel budget of about 19 MP, while 3200 px on the long edge is
// at most 7.7 MP at 4:3. Drawing the photo onto a canvas also applies its EXIF orientation, converts
// it to sRGB and leaves EXIF and GPS behind.

const LONG_EDGE = 3200
const JPEG_QUALITY = 0.9

/** The browser cannot open the file as an image. */
export class Unreadable extends Data.TaggedError("Downscale.Unreadable")<{ readonly cause: unknown }> {}

export interface Shrunk {
  readonly bytes: Blob
  /** The file's name with the extension of what it is now. */
  readonly name: string
}

/** The photo, upright, in sRGB, at most LONG_EDGE px on its long edge: a PNG stays PNG for its transparency, anything else becomes JPEG. */
export const shrink = (file: File) =>
  Effect.tryPromise({
    try: async (): Promise<Shrunk> => {
      const bitmap = await createImageBitmap(file, { imageOrientation: "from-image" })
      try {
        const scale = Math.min(1, LONG_EDGE / Math.max(bitmap.width, bitmap.height))
        const canvas = document.createElement("canvas")
        canvas.width = Math.max(1, Math.round(bitmap.width * scale))
        canvas.height = Math.max(1, Math.round(bitmap.height * scale))
        const context = canvas.getContext("2d", { colorSpace: "srgb" })
        if (context === null) throw new Error("No 2D canvas")
        context.imageSmoothingQuality = "high"
        context.drawImage(bitmap, 0, 0, canvas.width, canvas.height)
        // By its bytes, since a photo saved under a PNG's name would become a PNG many times its size.
        const png = new Uint8Array(await file.slice(0, 1).arrayBuffer())[0] === 0x89
        const bytes = await new Promise<Blob | null>((done) => canvas.toBlob(done, png ? "image/png" : "image/jpeg", JPEG_QUALITY))
        if (bytes === null) throw new Error("The canvas wrote nothing")
        return { bytes, name: `${file.name.replace(/\.[^.]*$/, "") || "Bild"}.${png ? "png" : "jpg"}` }
      } finally {
        bitmap.close()
      }
    },
    catch: (cause) => new Unreadable({ cause }),
  })

export * as Downscale from "./Downscale.ts"
