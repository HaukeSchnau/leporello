import { readdir, readFile } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, KURS, PASSWORD, type Site, test, unfold } from "./site.ts"

// Uploads: the browser shrinks a photo, fixes its orientation and drops its metadata before the
// server makes the library's master from it. The fixture's "Über die Backstube" starts with a
// Titelbild Section, whose image the page renders with its srcset.

const FIXTURE_MEDIA = ["md_01JFQB00000000000000000000", "md_01JFQD00000000000000000000"]
/** The colours a viewer sees in the photo's corners: top left, top right, bottom left, bottom right (tests/TestImages.php). */
const CORNERS = [
  [220, 30, 30],
  [30, 200, 30],
  [30, 30, 220],
  [240, 230, 40],
]

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
}

const openPage = async (page: Page, title: string) => {
  await unfold(page)
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: title }).click()
}

/** The Backstube page's Titelbild, selected, with its fields in the card. */
const openHero = async (page: Page, site: Site) => {
  await logIn(page, site)
  await openPage(page, "Über die Backstube")
  await page.getByRole("navigation", { name: "Abschnitte" }).getByRole("button", { name: /^Abschnitt 1:/ }).click()
  return page.getByRole("region", { name: "Formular" }).getByRole("group", { name: "Bild" })
}

const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })

/** The library files the test added, by ID. */
const uploaded = async (site: Site) => (await readdir(join(site.root, "media"))).filter((name) => name.startsWith("md_") && !FIXTURE_MEDIA.includes(name))

interface Record {
  readonly file: { readonly name: string; readonly type: string; readonly width: number; readonly height: number }
  readonly fields: { readonly title: string | null }
}
const record = async (site: Site, id: string): Promise<Record> => JSON.parse(await site.read(`media/${id}/media.json`))

/** A JPEG's markers up to its first scan, such as 0xe1 for APP1 (EXIF), and the pixel size its frame header gives. */
const jpeg = (bytes: Buffer) => {
  const markers: Array<number> = []
  let size: readonly [number, number] | null = null
  let at = 2
  while (at + 4 <= bytes.length && bytes[at] === 0xff) {
    const marker = bytes[at + 1] ?? 0
    markers.push(marker)
    if (marker === 0xda) break
    if (marker >= 0xc0 && marker <= 0xcf && ![0xc4, 0xc8, 0xcc].includes(marker)) size = [bytes.readUInt16BE(at + 7), bytes.readUInt16BE(at + 5)]
    at += 2 + bytes.readUInt16BE(at + 2)
  }
  return { markers, size }
}

/** The colour 10 px in from each corner, as the browser decodes the image. */
const corners = (page: Page, bytes: Buffer) =>
  page.evaluate(async (url) => {
    const image = new Image()
    image.src = url
    await image.decode()
    const canvas = document.createElement("canvas")
    canvas.width = image.naturalWidth
    canvas.height = image.naturalHeight
    const context = canvas.getContext("2d")
    if (context === null) throw new Error("No 2D canvas")
    context.drawImage(image, 0, 0)
    const at = (x: number, y: number) => [...context.getImageData(x, y, 1, 1).data.slice(0, 3)]
    const [right, bottom] = [canvas.width - 11, canvas.height - 11]
    return [at(10, 10), at(right, 10), at(10, bottom), at(right, bottom)]
  }, `data:image/jpeg;base64,${bytes.toString("base64")}`)

const near = (actual: ReadonlyArray<ReadonlyArray<number>>) =>
  actual.every((pixel, corner) => pixel.every((channel, index) => Math.abs(channel - (CORNERS[corner]?.[index] ?? -999)) <= 24))

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("a 6000 px photo from a phone becomes an upright master of 3200 px without EXIF or GPS", async ({ page, site }) => {
      // Stored 6000 × 4000 with Orientation 6: a viewer turns it to stand 4000 × 6000.
      const photo = await site.photo("Hafen.jpg", 4000, 6000, 6)
      const field = await openHero(page, site)

      let sent = (_: Buffer | null) => {}
      const request = new Promise<Buffer | null>((done) => {
        sent = done
      })
      await page.route("**/panel/api/media", (route) => {
        if (route.request().method() === "PUT") sent(route.request().postDataBuffer())
        return route.continue()
      })
      await field.getByLabel("Bild hochladen").setInputFiles(photo)
      const body = await request
      await expect(field).toContainText("Hafen")
      await expect(status(page)).toContainText("1 Änderung")

      // The browser sent the master already: upright, 3200 px on the long edge, and without the camera's EXIF.
      expect(body).not.toBeNull()
      const upload = jpeg(body ?? Buffer.alloc(0))
      expect(upload.size).toEqual([2133, 3200])
      expect(upload.markers).not.toContain(0xe1)
      expect(body?.includes("TestPhone")).toBe(false)

      const [id] = await uploaded(site)
      expect(id).toBeDefined()
      const { file, fields } = await record(site, id ?? "")
      expect(file).toMatchObject({ type: "image/jpeg", width: 2133, height: 3200 })
      expect(fields.title).toBe("Hafen")
      const master = await readFile(join(site.root, `media/${id}/${file.name}`))
      expect(jpeg(master).size).toEqual([2133, 3200])
      expect(jpeg(master).markers).not.toContain(0xe1)
      expect(master.includes("TestPhone")).toBe(false)
      expect(near(await corners(page, master))).toBe(true)
    })

    test("an image Field picks an uploaded file, and the published page carries its srcset", async ({ page, site }) => {
      const photo = await site.photo("Brotkorb.jpg", 1600, 1200)
      const field = await openHero(page, site)
      await field.getByLabel("Bild hochladen").setInputFiles(photo)
      await expect(field).toContainText("Brotkorb")
      await expect(page.getByText("Gespeichert")).toBeVisible()
      await page.getByRole("button", { name: "Veröffentlichen" }).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")

      const [id] = await uploaded(site)
      const { file } = await record(site, id ?? "")
      const stem = file.name.slice(0, 16)
      const live = await (await page.request.get(`${site.url}/backstube/`)).text()
      expect(live).toContain(`srcset="/media/${id}/${stem}-480.webp 480w, /media/${id}/${stem}-960.webp 960w, /media/${id}/${stem}-1600.webp 1600w"`)
      expect(live).toContain(`srcset="/media/${id}/${stem}-480.jpg 480w, /media/${id}/${stem}-960.jpg 960w, /media/${id}/${stem}-1600.jpg 1600w"`)

      // The Brotbackkurs's image picks the same file from the library.
      await page.getByRole("link", { name: "Leporello" }).click()
      await openPage(page, "Brotbackkurs")
      const bild = page.getByRole("region", { name: "Formular" }).getByRole("group", { name: "Bild (Pflichtfeld)" })
      await expect(bild).toContainText("Ein Laib Brot")
      await bild.getByRole("button", { name: "Aus der Mediathek" }).click()
      await bild.getByRole("radiogroup", { name: "Mediathek" }).getByRole("radio", { name: "Brotkorb" }).click()
      await expect(bild).toContainText("Brotkorb")
      await expect(page.getByText("Gespeichert")).toBeVisible()
      await page.getByRole("button", { name: "Veröffentlichen" }).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      expect(JSON.parse(await site.read("content/termine/brotbackkurs/page.json")).fields.bild).toBe(id)
    })
  })
}

test.describe("on a host with 64 MB", () => {
  // The pixel budget is (64 − 40) / 4.5 = 5.3 MP, less than the 7.7 MP master the browser makes from a 4:3 photo.
  test.use({ ini: { memory_limit: "64M" } })

  for (const width of [1440, 390]) {
    test(`at ${width} px, an image over the host's pixel budget is refused with the largest size it takes`, async ({ page, site }) => {
      await page.setViewportSize({ width, height: 900 })
      const photo = await site.photo("Gross.jpg", 4000, 3000)
      const field = await openHero(page, site)
      await field.getByLabel("Bild hochladen").setInputFiles(photo)

      await expect(field.getByRole("alert")).toHaveText("! Das Bild ist zu groß für diesen Server. Er nimmt Bilder bis 5 Megapixel.")
      await expect(field).toContainText("Ein Laib Brot")
      expect(await uploaded(site)).toEqual([])
    })
  }
})

test("an image that arrives after the person opened another Page stays out of that Page's image Field", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  // Another Termin, whose image Field has the same path.
  const other = await page.evaluate(async () => {
    const { csrf }: { csrf: string } = await (await fetch("/panel/api/session")).json()
    const answer = await fetch("/panel/api/pages", {
      method: "POST",
      headers: { "Content-Type": "application/json", "X-Leporello-Csrf": csrf },
      body: JSON.stringify({ template: "termin", path: "termine/osterbacken", fields: { title: "Osterbacken" } }),
    })
    const { id }: { id: string } = await answer.json()
    return id
  })
  const image = page.getByRole("region", { name: "Formular" }).getByRole("group", { name: "Bild" })
  const [asked, held] = [Promise.withResolvers<void>(), Promise.withResolvers<void>()]
  await page.route("**/panel/api/media", async (route) => {
    if (route.request().method() !== "PUT") return route.fallback()
    asked.resolve()
    await held.promise
    await route.continue()
  })
  await image.getByLabel("Bild hochladen").setInputFiles(await site.photo("Brotkorb.jpg", 1600, 1200))
  await asked.promise
  await page.evaluate((id) => {
    window.location.hash = `#/seiten/${id}`
  }, other)
  await expect(page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })).toHaveValue("Osterbacken")
  held.resolve()

  await expect(page.getByText("Die Datei ist hochgeladen. Du findest sie in der Mediathek.")).toBeVisible()
  await expect(image).toContainText("Kein Bild")
  expect(await uploaded(site)).toHaveLength(1)
  await page.evaluate((id) => {
    window.location.hash = `#/seiten/${id}`
  }, KURS)
  await expect(image).toContainText("Ein Laib Brot")
})
