import { mkdir, readdir, readFile, writeFile } from "node:fs/promises"
import { join, resolve } from "node:path"
import type { Locator, Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test, unfold } from "./site.ts"

// Sound, films and GIFs in the panel: uploaded, played and searched through in the library, and picked
// in a file Field, which the test gives the Brotbackkurs. With LEPORELLO_SHOTS set to a folder, each
// run saves screenshots there.

const MEDIA = resolve(import.meta.dirname, "../../tests/fixtures/media")
const FIXTURE_MEDIA = ["md_01JFQB00000000000000000000", "md_01JFQD00000000000000000000"]

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
}

const library = (page: Page) => page.getByRole("region", { name: "Mediathek" })
const fileView = (page: Page) => page.getByRole("region", { name: "Datei" })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const nav = (page: Page) => page.getByRole("navigation", { name: "Seiten" })

const open = async (page: Page, title: string) => {
  // On a phone the rail hides while something is open; the start screen shows it again.
  await page.getByRole("link", { name: "Leporello" }).click()
  await unfold(page)
  await nav(page).getByRole("link", { name: title }).click()
}

const uploadInLibrary = async (page: Page, file: string) => {
  await open(page, "Mediathek")
  await library(page).getByLabel("Dateien hochladen").setInputFiles(file)
  await expect(fileView(page).getByRole("heading", { level: 1 })).toBeVisible()
}

const uploaded = async (site: Site) => (await readdir(join(site.root, "media"))).filter((name) => name.startsWith("md_") && !FIXTURE_MEDIA.includes(name))
const stored = async (site: Site, id: string) => {
  const { file }: { file: { name: string; type: string } } = JSON.parse(await site.read(`media/${id}/media.json`))
  return { type: file.type, bytes: await readFile(join(site.root, "media", id, file.name)) }
}

/** Plays the file, then jumps near its end, as a person does on the timeline, and plays on from there. */
const playAndSeek = async (player: Locator) => {
  await expect.poll(() => player.evaluate((media: HTMLMediaElement) => media.duration)).toBeGreaterThan(7.5)
  const heard = await player.evaluate(async (media: HTMLMediaElement) => {
    const at = (time: number) =>
      new Promise<number>((done) => {
        const look = () => (media.currentTime > time && !media.seeking ? done(media.currentTime) : void setTimeout(look, 20))
        look()
      })
    media.muted = true
    await media.play()
    const start = await at(0.1)
    media.currentTime = 6
    const later = await at(6.1)
    media.pause()
    return { start, later, error: media.error?.message ?? null }
  })
  expect(heard.error).toBeNull()
  expect(heard.start).toBeLessThan(6)
  expect(heard.later).toBeGreaterThan(6)
}

const shot = async (page: Page, name: string, width: number) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots !== undefined) await page.screenshot({ path: `${shots}/${name}-${width}.png`, fullPage: true })
}

const withRecordingField = async (page: Page, site: Site) => {
  const schema = "releases/test/site/schema.php"
  const php = await site.read(schema)
  await site.write(
    schema,
    php
      .replace("use Leporello\\Schema\\FieldType;\n", "use Leporello\\Schema\\FieldType;\nuse Leporello\\Schema\\File;\n")
      .replace("            Link::make('anmeldung'", "            File::make('aufnahme', 'Aufnahme')->types('audio', 'video')->help('Ein Gespräch oder ein Film.'),\n            Link::make('anmeldung'"),
  )
  // PHP's opcache looks at a changed file again only every few seconds.
  await expect.poll(async () => (await page.request.get(`${site.url}/panel/api/schema`)).text()).toContain('"aufnahme"')
  // The panel reads the Schema once, as a new release brings it.
  await page.reload()
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("an MP3 and a film are uploaded, played and searched through in the library", async ({ page, site }) => {
      await logIn(page, site)
      await open(page, "Mediathek")
      await expect(library(page)).toContainText("Fotos und Dateien: Bilder, PDF bis 16 MB, MP3, M4A und WAV bis 128 MB, MP4 bis 128 MB.")

      await uploadInLibrary(page, `${MEDIA}/gespraech.mp3`)
      await expect(fileView(page)).toContainText("MP3, 24 KB")
      await playAndSeek(fileView(page).getByLabel("gespraech"))
      await shot(page, "ton", width)

      await uploadInLibrary(page, `${MEDIA}/film.mp4`)
      await expect(fileView(page)).toContainText("MP4, 41 KB")
      await playAndSeek(fileView(page).getByLabel("film"))
      await shot(page, "film", width)

      await open(page, "Mediathek")
      const files = library(page).getByRole("list", { name: "Dateien" }).getByRole("listitem")
      await expect(files).toHaveCount(4)
      await shot(page, "mediathek", width)
      const kinds = library(page).getByRole("group", { name: "Zeigen" })
      await expect(kinds.getByRole("button")).toHaveText(["Alle", "Bilder", "PDF", "Audio", "Filme", "Nicht verwendet"])
      await kinds.getByRole("button", { name: "Audio" }).click()
      await expect(files).toHaveText([/gespraechMP3, 24 KB/])
      await kinds.getByRole("button", { name: "Alle" }).click()
      await expect(files).toHaveCount(4)
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
    })

    test("a file Field takes an upload or a pick of its kinds, and Publish puts it on the Page", async ({ page, site }) => {
      await logIn(page, site)
      await withRecordingField(page, site)
      await uploadInLibrary(page, `${MEDIA}/film.mp4`)
      await open(page, "Brotbackkurs")
      const field = page.getByRole("region", { name: "Formular" }).getByRole("group", { name: "Aufnahme" })
      await expect(field).toContainText("Keine Datei")
      await expect(field).toContainText("MP3, M4A und WAV bis 128 MB, MP4 bis 128 MB")
      await expect(field).toContainText("Ein Gespräch oder ein Film.")

      await field.getByLabel("Datei hochladen").setInputFiles(`${MEDIA}/ton.m4a`)
      await expect(field).toContainText("ton M4A, 25 KB")
      await playAndSeek(field.getByLabel("ton", { exact: true }))
      await field.getByRole("button", { name: "Aus der Mediathek" }).click()
      // Neither the fixture's photo nor its PDF.
      await expect(field.getByRole("radio")).toHaveCount(2)
      await shot(page, "auswahl", width)
      await field.getByRole("radio", { name: /^film/ }).click({ force: true })
      await expect(field.locator("video.player")).toHaveCount(1)
      await expect(status(page)).toContainText("Gespeichert")
      await page.getByRole("button", { name: "Veröffentlichen" }).click()
      await expect(status(page)).toContainText("online")

      const kurs = JSON.parse(await site.read("content/termine/brotbackkurs/page.json"))
      expect((await stored(site, kurs.fields.aufnahme)).type).toBe("video/mp4")
      expect(await site.check()).toEqual([])
    })
  })
}

test("a GIF stays animated, also under a PNG's name", async ({ page, site }) => {
  const gif = await readFile(`${MEDIA}/bewegt.gif`)
  const named = join(site.root, "bewegt.png")
  await writeFile(named, gif)
  await logIn(page, site)

  await uploadInLibrary(page, named)

  await expect(fileView(page)).toContainText("24 × 16 px")
  const [id] = await uploaded(site)
  expect(await stored(site, id ?? "")).toEqual({ type: "image/gif", bytes: gif })
})

test("a WAV plays, and a file no browser plays everywhere is refused in German with what to do", async ({ page, site }) => {
  await logIn(page, site)

  await uploadInLibrary(page, `${MEDIA}/gespraech.wav`)
  await expect(fileView(page)).toContainText("WAV, 63 KB")
  await playAndSeek(fileView(page).getByLabel("gespraech"))

  await open(page, "Mediathek")
  await library(page).getByLabel("Dateien hochladen").setInputFiles(`${MEDIA}/hevc.mp4`)
  await expect(library(page).getByRole("alert")).toHaveText(
    "! Diese Datei spielt nicht jeder Browser ab. Speichere einen Film als MP4 mit H.264 und eine Tonaufnahme als MP3 und lade sie dann hoch.",
  )
})

test("a file larger than the host takes is refused before it is sent", async ({ page, site }) => {
  await writeFile(join(site.root, "lang.mp3"), Buffer.concat([await readFile(`${MEDIA}/gespraech.mp3`), Buffer.alloc(3 << 19)]))
  await mkdir(join(site.root, "storage/doctor"), { recursive: true })
  await site.write("storage/doctor/report.json", JSON.stringify({ checks: { upload: { ok: false, maxBytes: 1 << 20 } } }))
  await logIn(page, site)
  await open(page, "Mediathek")
  await expect(library(page)).toContainText("MP3, M4A und WAV bis 1 MB")
  let sent = 0
  page.on("request", (request) => {
    if (request.method() === "PUT") sent++
  })

  await library(page).getByLabel("Dateien hochladen").setInputFiles(join(site.root, "lang.mp3"))

  await expect(library(page).getByRole("alert")).toContainText("Diese Datei hat 1,5 MB. Der Server nimmt solche Dateien nur bis 1 MB.")
  expect(sent).toBe(0)
})
