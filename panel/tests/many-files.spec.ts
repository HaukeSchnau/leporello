import { existsSync } from "node:fs"
import { cp, mkdir, readdir, readFile, rm, writeFile } from "node:fs/promises"
import { join, resolve } from "node:path"
import type { Locator, Page } from "@playwright/test"
import { EMAIL, expect, openPage, PASSWORD, removeEntry, type Site, test, toLibrary } from "./site.ts"

// Many files: several chosen at once, in the library and in a list, how far each is, what becomes of a
// refused, a known and a broken-off one, and a library of a thousand. With LEPORELLO_SHOTS set to a
// folder, each run saves screenshots there.

const MEDIA = resolve(import.meta.dirname, "../../tests/fixtures/media")
const FIXTURE_MEDIA = ["md_01JFQB00000000000000000000", "md_01JFQD00000000000000000000"]

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
}

const library = (page: Page) => page.getByRole("region", { name: /^(Fotos|Dokumente)$/ })
const files = (page: Page) => library(page).getByRole("list", { name: /^(Fotos|Dokumente)$/ }).getByRole("listitem")
const rows = (page: Page) => page.getByRole("list", { name: "Hochladen" }).getByRole("listitem")
const sign = (page: Page) => page.getByRole("banner").getByRole("link", { name: /Lädt hoch|Noch \d+ Dateien|nicht hochgeladen/ })
const formular = (page: Page) => page.getByRole("region", { name: "Formular" })

const open = async (page: Page, title: string) => {
  await openPage(page, title)
}

const uploaded = async (site: Site) => (await readdir(join(site.root, "media"))).filter((name) => name.startsWith("md_") && !FIXTURE_MEDIA.includes(name)).toSorted()
/** The Change log, oldest first. */
const entries = async (site: Site): Promise<ReadonlyArray<{ readonly changes: ReadonlyArray<{ readonly field: string }> }>> => {
  const log = join(site.root, "content/.changes/log")
  const names = await readdir(log, { recursive: true }).catch(() => [])
  return Promise.all(names.filter((name) => name.endsWith(".json")).toSorted().map(async (name) => JSON.parse(await readFile(join(log, name), "utf8"))))
}
const titles = async (site: Site) => {
  const ids = await uploaded(site)
  // The log names a file a moment before its record is there.
  await expect.poll(() => ids.every((id) => existsSync(join(site.root, "media", id, "media.json")))).toBe(true)
  return Promise.all(ids.map(async (id) => JSON.parse(await site.read(`media/${id}/media.json`)).fields.title as string))
}

const shot = async (page: Page, name: string, width: number, of: Page | Locator = page) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots === undefined) return
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme })
    await of.screenshot({ path: `${shots}/${name}-${width}-${colorScheme}.png` })
  }
  await page.emulateMedia({ colorScheme: null })
}

/** A recording of about 2.4 MB. */
const recording = async (name: string) => ({ name, mimeType: "audio/mpeg", buffer: Buffer.concat(Array.from<Buffer>({ length: 100 }).fill(await readFile(`${MEDIA}/gespraech.mp3`))) })
/** Gives the browser a line that sends `perSecond` bytes. */
const slowDown = async (page: Page, perSecond: number) => {
  const network = await page.context().newCDPSession(page)
  await network.send("Network.enable")
  await network.send("Network.emulateNetworkConditions", { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: perSecond })
}

/** The Brotbackkurs gets a gallery, a list whose entries hold an image. */
const withGallery = async (page: Page, site: Site) => {
  const schema = "releases/test/site/schema.php"
  const php = await site.read(schema)
  await site.write(
    schema,
    php.replace("            Link::make('anmeldung'", "            Items::make('galerie', 'Galerie')->fields(Text::make('zeile', 'Zeile'), Image::make('foto', 'Foto')->required()),\n            Link::make('anmeldung'"),
  )
  // The panel reads the Schema once, as a new release brings it.
  await page.reload()
}

/** Breaks off the upload of the file `name` for as long as the answer says. */
const breakOff = async (page: Page, name: string) => {
  const isIt = { broken: true }
  await page.route("**/panel/api/media", (route) =>
    isIt.broken && route.request().headers()["x-leporello-file-name"] === encodeURIComponent(name) ? route.abort("connectionreset") : route.fallback(),
  )
  return () => {
    isIt.broken = false
  }
}

/** Holds each upload until `arrive` lets the one of that name go on. */
const holdBack = async (page: Page) => {
  const gates = new Map<string, PromiseWithResolvers<void>>()
  const gate = (name: string) => {
    const known = gates.get(name) ?? Promise.withResolvers<void>()
    gates.set(name, known)
    return known
  }
  await page.route("**/panel/api/media", async (route) => {
    const name = route.request().headers()["x-leporello-file-name"]
    if (name === undefined) return route.fallback()
    await gate(decodeURIComponent(name)).promise
    // One that was cancelled meanwhile has no request to go on with.
    await route.fallback().catch(() => undefined)
  })
  return { arrive: (name: string) => gate(name).resolve() }
}

const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const four = (site: Site) => Promise.all([site.photo("Eins.jpg", 1200, 800), site.photo("Zwei.jpg", 800, 1200), site.photo("Drei.jpg", 1000, 1000), site.photo("Vier.jpg", 900, 600)])

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("several files chosen at once go up one by one, and a refused, a known and a broken one stop none of the rest", async ({ page, site }) => {
      const [hafen, laden, ofen] = [await site.photo("Hafen.jpg", 1200, 800), await site.photo("Laden.jpg", 800, 1200), await site.photo("Ofen.jpg", 1000, 1000)]
      await cp(hafen, join(site.root, "Hafen Kopie.jpg"))
      await logIn(page, site)
      const mend = await breakOff(page, "Laden.jpg")
      await toLibrary(page)

      await library(page).getByLabel(/hochladen$/).setInputFiles([hafen, `${MEDIA}/logo.svg`, laden, join(site.root, "Hafen Kopie.jpg"), ofen])

      await expect(library(page).getByRole("status").filter({ hasText: "3 von 5 Dateien hochgeladen, 2 nicht" })).toBeVisible()
      await expect(rows(page).nth(0)).toContainText("Hochgeladen")
      await expect(rows(page).nth(1).getByRole("alert")).toContainText("Diese Datei ist kein Bild, das dein Browser öffnen kann")
      await expect(rows(page).nth(1).getByRole("button", { name: "Noch einmal versuchen" })).toHaveCount(0)
      await expect(rows(page).nth(2).getByRole("alert")).toHaveText("! Die Verbindung ist abgebrochen.")
      await expect(rows(page).nth(3)).toContainText("Schon da")
      await expect(rows(page).nth(4)).toContainText("Hochgeladen")
      await expect(sign(page)).toHaveText(/2 nicht hochgeladen/)
      expect(await titles(site)).toEqual(["Hafen", "Ofen"])
      // The newest come first, before the fixture's PDF and photo.
      await expect(files(page)).toHaveText([/^Ofen/, /^Hafen/, /Ein Laib Brot/])
      await shot(page, "mehrere", width)

      mend()
      await rows(page).nth(2).getByRole("button", { name: "Noch einmal versuchen" }).press("Enter")
      await expect(rows(page).nth(2)).toContainText("Hochgeladen")
      expect(await titles(site)).toEqual(["Hafen", "Ofen", "Laden"])
      await rows(page).nth(1).getByRole("button", { name: "Meldung zu logo.svg schließen" }).click()
      await expect(sign(page)).toHaveCount(0)

      await rows(page).nth(3).getByRole("link").click()
      await expect(page.getByRole("region", { name: "Datei", exact: true }).getByRole("heading", { level: 1 })).toHaveText("Ofen")
    })

    test("an upload says how far it is, goes on while the person works elsewhere, and can be cancelled", async ({ page, site }) => {
      await logIn(page, site)
      await toLibrary(page, "Dokumente")
      await expect(files(page)).toHaveCount(1)
      await slowDown(page, 100_000)
      await library(page).getByLabel(/hochladen$/).setInputFiles([await recording("Lesung.mp3"), await recording("Probe.mp3")])

      const progress = rows(page).nth(0).getByRole("progressbar", { name: "Lesung.mp3" })
      await expect.poll(() => progress.evaluate((bar: HTMLProgressElement) => bar.value)).toBeGreaterThan(5)
      await expect(rows(page).nth(0)).toContainText(/\d+ %/)
      await expect(rows(page).nth(1)).toContainText("wartet")
      await shot(page, "fortschritt", width)

      await open(page, "Kontakt")
      await expect(formular(page)).toBeVisible()
      await expect(sign(page)).toHaveText(/Noch 2 Dateien/)
      await shot(page, "zeichen", width)
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

      // Closing the tab asks first.
      const asked = page.waitForEvent("dialog")
      void page.close({ runBeforeUnload: true })
      const dialog = await asked
      expect(dialog.type()).toBe("beforeunload")
      await dialog.dismiss()

      await sign(page).press("Enter")
      await rows(page).nth(1).getByRole("button", { name: "Probe.mp3 abbrechen" }).press("Enter")
      await rows(page).nth(0).getByRole("button", { name: "Lesung.mp3 abbrechen" }).press("Enter")
      await expect(rows(page)).toHaveCount(0)
      await expect(sign(page)).toHaveCount(0)
      expect(await uploaded(site)).toEqual([])
    })

    test.describe("while the server takes its time over each photo", () => {
      test.use({ pauseAt: "stored:2" })

      test("the next one is sent already, and all go online in one Change set", async ({ page, site }) => {
        const photos = [await site.photo("Eins.jpg", 1200, 800), await site.photo("Zwei.jpg", 800, 1200), await site.photo("Drei.jpg", 1000, 1000)]
        const before = (await entries(site)).length
        await logIn(page, site)
        await toLibrary(page)
        await expect(files(page)).toHaveCount(1)

        await library(page).getByLabel(/hochladen$/).setInputFiles(photos)

        await expect(rows(page)).toContainText(["wird gespeichert", "wird gespeichert", "wartet"])
        await expect(rows(page)).toContainText(["Hochgeladen", "Hochgeladen", "wird gespeichert"])
        expect((await entries(site)).length, "Nothing is online before the last is there.").toBe(before)
        await expect(sign(page)).toHaveCount(0)
        await expect(page.getByRole("banner").getByRole("link", { name: "Geht online" })).toHaveCount(0)
        expect((await entries(site)).slice(before).map(({ changes }) => changes.map(({ field }) => field))).toEqual([["$media", "$media", "$media"]])
      })
    })

    test("taking back what was changed on one photo of an upload leaves the others", async ({ page, site }) => {
      await logIn(page, site)
      await toLibrary(page)
      await library(page).getByLabel(/hochladen$/).setInputFiles([await site.photo("Eins.jpg", 1200, 800), await site.photo("Zwei.jpg", 800, 1200)])
      await expect(library(page).getByRole("status").filter({ hasText: "2 von 2 Dateien hochgeladen" })).toBeVisible()
      await rows(page).nth(0).getByRole("link").click()
      const title = formular(page).getByRole("textbox", { name: "Titel", exact: true })
      await title.fill("Der Hafen")
      await expect(status(page)).toContainText("Gespeichert")
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await page.getByRole("button", { name: /^Letzte Änderung(en)? zurücknehmen$/ }).click()
      await page.getByRole("button", { name: "Ja, zurücknehmen" }).click()
      await expect(status(page)).toContainText("Zurückgenommen.")
      expect(await titles(site)).toEqual(["Eins", "Zwei"])
    })

    test("photos that are stored when the connection breaks go online once it is back, or when the panel opens again", async ({ page, site }) => {
      const before = (await entries(site)).length
      await logIn(page, site)
      await toLibrary(page)
      await expect(files(page)).toHaveCount(1)
      const publish = "**/panel/api/media/publish"
      await page.route(publish, (route) => route.abort("connectionreset"))
      const chosen = library(page).getByLabel(/hochladen$/)

      await chosen.setInputFiles([await site.photo("Eins.jpg", 1200, 800), await site.photo("Zwei.jpg", 800, 1200)])

      await expect(library(page).getByRole("status").filter({ hasText: "2 von 2 Dateien hochgeladen" })).toBeVisible()
      await expect(page.getByRole("banner").getByRole("link", { name: "Geht online" })).toBeVisible()
      await expect(files(page)).toHaveCount(3)
      await page.unroute(publish)
      await expect(page.getByRole("banner").getByRole("link", { name: "Geht online" })).toHaveCount(0)
      expect((await entries(site)).length).toBe(before + 1)

      // The tab dies before it could say so, as on a phone that runs out of memory.
      await page.route(publish, (route) => route.abort("connectionreset"))
      await chosen.setInputFiles([await site.photo("Drei.jpg", 1000, 1000), await site.photo("Vier.jpg", 900, 600)])
      await expect(library(page).getByRole("status").filter({ hasText: "2 von 2 Dateien hochgeladen" })).toBeVisible()
      await page.goto("chrome://crash").catch(() => undefined)
      expect((await entries(site)).length).toBe(before + 1)
      const next = await page.context().newPage()
      await next.goto(`${site.url}/panel/#/medien`)
      await expect(files(next)).toHaveCount(5)
      await expect.poll(async () => (await entries(site)).length).toBe(before + 2)
      expect(await titles(site)).toEqual(["Eins", "Zwei", "Drei", "Vier"])
    })

    test("a file that lost its bytes while it waited is named, and the others go online", async ({ page, site }) => {
      await logIn(page, site)
      await toLibrary(page)
      await expect(files(page)).toHaveCount(1)
      const publish = "**/panel/api/media/publish"
      await page.route(publish, (route) => route.abort("connectionreset"))
      await library(page).getByLabel(/hochladen$/).setInputFiles([await site.photo("Eins.jpg", 1200, 800), await site.photo("Zwei.jpg", 800, 1200)])
      await expect(library(page).getByRole("status").filter({ hasText: "2 von 2 Dateien hochgeladen" })).toBeVisible()
      // As a restore leaves it, which brings back only the bytes of files with a record.
      const broken = (await uploaded(site))[0] ?? ""
      await rm(join(site.root, "media", broken), { recursive: true })
      await page.unroute(publish)

      await expect(page.getByText("„Eins“ ist auf dem Server nicht mehr vollständig und konnte nicht online gehen. Lade die Datei bitte noch einmal hoch.")).toBeVisible()
      await expect(files(page)).toHaveCount(2)
      expect(await titles(site)).toEqual(["Zwei"])
      await shot(page, "datei-weg", width)

      // Until the person has read it, each visit says so again.
      await page.reload()
      await expect(page.getByText("„Eins“ ist auf dem Server nicht mehr vollständig")).toBeVisible()
      const read = page.waitForResponse("**/panel/api/media/lost")
      await page.getByRole("button", { name: "Meldung schließen" }).click()
      await read
      const asked = page.waitForResponse(publish)
      await page.reload()
      await asked
      await expect(files(page)).toHaveCount(2)
      await expect(page.getByText("nicht mehr vollständig")).toHaveCount(0)
    })

    test("an entry without its photo, as an import may leave one, keeps nothing after it from going online once it is removed", async ({ page, site }) => {
      await logIn(page, site)
      await withGallery(page, site)
      const kurs = JSON.parse(await site.read("content/termine/brotbackkurs/page.json"))
      kurs.fields.galerie = [{ id: "it_01JFQA0EMPTY00000000000000", fields: { zeile: null, foto: null } }]
      await site.write("content/termine/brotbackkurs/page.json", JSON.stringify(kurs, null, 4))
      await open(page, "Brotbackkurs")
      const gallery = formular(page).getByRole("group", { name: "Galerie" })
      const zeile = gallery.getByLabel("Zeile")
      if (!(await zeile.isVisible())) await gallery.locator(".li-t").click()
      const refused = page.waitForResponse((response) => response.request().method() === "PUT" && response.status() === 422)
      await zeile.fill("Null")
      await zeile.blur()
      await refused
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status(page)).toContainText("fehlt noch")
      await removeEntry(gallery, "Eintrag 1")

      await gallery.getByLabel("Fotos hochladen").setInputFiles([await site.photo("Eins.jpg", 1200, 800)])

      await expect(gallery.locator(".li .li-name")).toHaveText(["Eins"])
      await expect(status(page)).toContainText("Gespeichert")
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status(page)).toContainText("online")
    })

    test("a list whose entries hold an image gets one entry per file, in the order chosen", async ({ page, site }) => {
      const photos = [await site.photo("Eins.jpg", 1200, 800), await site.photo("Zwei.jpg", 800, 1200), await site.photo("Drei.jpg", 1000, 1000)]
      await logIn(page, site)
      await withGallery(page, site)
      const mend = await breakOff(page, "Zwei.jpg")
      await open(page, "Brotbackkurs")
      const gallery = formular(page).getByRole("group", { name: "Galerie" })

      await gallery.getByLabel("Fotos hochladen").setInputFiles(photos)

      await expect(gallery.getByRole("status").filter({ hasText: "2 von 3 Dateien hochgeladen, 1 nicht" })).toBeVisible()
      await expect(gallery.locator(".li")).toHaveCount(2)
      await shot(page, "galerie", width, gallery)
      mend()
      await gallery.getByRole("button", { name: "Noch einmal versuchen" }).click()
      await expect(gallery.locator(".li .li-name")).toHaveText(["Eins", "Zwei", "Drei"])
      await expect(gallery.getByRole("list", { name: "Hochladen" })).toHaveCount(0)

      await expect(status(page)).toContainText("1 Änderung")
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(gallery.locator(".li")).toHaveCount(0)
      await page.keyboard.press("Control+Shift+Z")
      await expect(gallery.locator(".li")).toHaveCount(3)
      await expect(status(page)).toContainText("Gespeichert")
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status(page)).toContainText("online")
      const [eins, drei, zwei] = await uploaded(site)
      const kurs = JSON.parse(await site.read("content/termine/brotbackkurs/page.json"))
      expect(kurs.fields.galerie.map((entry: { fields: { foto: string } }) => entry.fields.foto)).toEqual([eins, zwei, drei])
    })

    test("files for a list wait while another Page is open, and go into it in the order chosen when it opens again", async ({ page, site }) => {
      const photos = await four(site)
      await logIn(page, site)
      await withGallery(page, site)
      const { arrive } = await holdBack(page)
      await open(page, "Brotbackkurs")
      const gallery = formular(page).getByRole("group", { name: "Galerie" })
      const names = gallery.locator(".li .li-name")
      await gallery.getByLabel("Fotos hochladen").setInputFiles(photos)
      await expect(status(page)).toContainText("Noch 4 Dateien unterwegs")
      arrive("Eins.jpg")
      await expect(names).toHaveText(["Eins"])
      await expect(status(page)).toContainText("Noch 3 Dateien unterwegs")

      await open(page, "Kontakt")
      await expect(status(page)).not.toContainText("unterwegs")
      arrive("Zwei.jpg")
      arrive("Drei.jpg")
      const waits = page.getByRole("banner").getByRole("link", { name: "Noch 1, 2 warten auf Brotbackkurs" })
      await expect(waits).toBeVisible()
      await shot(page, "wartet", width)
      // It shares its row with "Später veröffentlichen", which a phone has no second one for.
      const [signBox, planBox] = [await waits.boundingBox(), await page.getByRole("button", { name: "Später veröffentlichen", exact: true }).boundingBox()]
      expect(Math.abs((signBox?.y ?? 0) + (signBox?.height ?? 0) / 2 - (planBox?.y ?? 0) - (planBox?.height ?? 0) / 2)).toBeLessThan(6)
      expect(await waits.locator("span").evaluate((text) => text.scrollWidth <= text.clientWidth)).toBe(true)
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

      await waits.press("Enter")
      await expect(names).toHaveText(["Eins", "Zwei", "Drei"])
      await expect(status(page)).toContainText("Noch 1 Datei unterwegs")
      await shot(page, "unterwegs", width)
      arrive("Vier.jpg")
      await expect(names).toHaveText(["Eins", "Zwei", "Drei", "Vier"])
      await expect(status(page)).toContainText("Gespeichert")

      // One step back takes them all, also what came before the Page was left.
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(names).toHaveCount(0)
      await page.keyboard.press("Control+Shift+Z")
      await expect(names).toHaveText(["Eins", "Zwei", "Drei", "Vier"])
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status(page)).toContainText("online")
      expect(JSON.parse(await site.read("content/termine/brotbackkurs/page.json")).fields.galerie).toHaveLength(4)
    })

    test("a step back while files still wait takes back all of them, whatever was edited in between", async ({ page, site }) => {
      const photos = await four(site)
      await logIn(page, site)
      await withGallery(page, site)
      const { arrive } = await holdBack(page)
      await open(page, "Brotbackkurs")
      const gallery = formular(page).getByRole("group", { name: "Galerie" })
      const names = gallery.locator(".li .li-name")
      const undo = page.getByRole("button", { name: "Schritt zurück" })
      await gallery.getByLabel("Fotos hochladen").setInputFiles(photos)
      arrive("Eins.jpg")
      await expect(names).toHaveText(["Eins"])
      await gallery.locator(".li-t").first().click()
      const line = gallery.getByRole("textbox", { name: "Zeile" }).first()
      await line.fill("Am Hafen")
      await line.blur()
      arrive("Zwei.jpg")
      await expect(names).toHaveText(["Am Hafen", "Zwei"])

      await undo.click()
      await expect(line).toHaveValue("")
      await expect(names).toHaveText(["Eins", "Zwei"])
      await undo.click()
      await expect(names).toHaveCount(0)
      await expect(page.getByText("2 Dateien, die noch unterwegs waren, kommen nicht mehr in die Liste.")).toBeVisible()
      await expect(sign(page)).toHaveCount(0)
      arrive("Drei.jpg")
      arrive("Vier.jpg")
      await expect(status(page)).not.toContainText("unterwegs")
      await page.waitForTimeout(1000)
      await expect(names).toHaveCount(0)
      expect((await titles(site)).slice(0, 2)).toEqual(["Eins", "Zwei"])
    })

    test("after a session ended, the next login names the files that never went up and the ones no Page has", async ({ page, site }) => {
      const photos = await four(site)
      await logIn(page, site)
      await withGallery(page, site)
      const { arrive } = await holdBack(page)
      await open(page, "Brotbackkurs")
      const eins = page.waitForRequest((request) => request.method() === "PUT" && request.url().endsWith("/panel/api/media"))
      await formular(page).getByRole("group", { name: "Galerie" }).getByLabel("Fotos hochladen").setInputFiles(photos.slice(0, 3))
      await eins
      await open(page, "Kontakt")
      await expect(formular(page).getByRole("heading", { name: "Kontakt" })).toBeVisible()
      // The first arrives and waits for its Page. The second meets the end of the session, and the third never starts.
      await page.route("**/panel/api/media", (route) => (route.request().method() === "PUT" ? route.fulfill({ status: 401, json: { error: "Bitte melde dich an." } }) : route.fallback()))
      arrive("Eins.jpg")
      await expect(page.getByRole("button", { name: "Anmelden" })).toBeVisible()
      await page.context().clearCookies()

      await logIn(page, site)

      const left = page.getByRole("status").filter({ hasText: "Beim letzten Mal" })
      await expect(left).toContainText("waren 2 Dateien noch nicht hochgeladen: „Zwei.jpg“, „Drei.jpg“.")
      await expect(left).toContainText("1 Datei ist hochgeladen, aber noch nicht auf der Seite „Brotbackkurs“: „Eins.jpg“.")
      await shot(page, "sitzung", width)
      await left.getByRole("button", { name: "Meldung schließen" }).press("Enter")
      await expect(left).toHaveCount(0)
      await page.reload()
      await expect(page.getByRole("navigation", { name: "Bereiche" })).toBeVisible()
      await expect(left).toHaveCount(0)
    })

    test("a library of a thousand files opens at its newest, is searched, and shows more by keyboard", async ({ page, site }) => {
      await fill(site, 1000)
      await logIn(page, site)
      const asked: Array<string> = []
      page.on("request", (request) => void asked.push(request.url()))
      await toLibrary(page)

      await expect(library(page)).toContainText("1.001 Fotos")
      await expect(files(page)).toHaveCount(60)
      await expect(files(page).first()).toContainText("Foto 1000")
      await shot(page, "tausend", width)
      // Pictures far below the window are not fetched. A wide window has all sixty near it.
      if (width === 390) expect(new Set(asked.filter((url) => /\/media\/md_.*\.jpg$/.test(url))).size).toBeLessThan(60)
      await library(page).getByRole("button", { name: "Mehr zeigen" }).press("Enter")
      await expect(files(page)).toHaveCount(120)
      await expect(files(page).nth(60).getByRole("link")).toBeFocused()

      const calls = () => asked.filter((url) => url.includes("/panel/api/")).length
      const before = calls()
      const search = library(page).getByRole("searchbox", { name: "Suchen: Titel, Beschreibung oder Seite" })
      await search.pressSequentially("foto 77")
      await expect(library(page).getByRole("status")).toHaveText(/^19 von [\d.]+$/)
      await search.fill("backstube")
      await expect(files(page)).toHaveText([/Ein Laib Brot/])
      await search.fill("nirgends")
      await expect(library(page).getByRole("status")).toHaveText("Nichts passt dazu.")
      await search.fill("")
      const kinds = library(page).getByRole("group", { name: "Zeigen" })
      await search.fill("brot")
      await expect(files(page)).toHaveCount(1)
      await kinds.getByRole("button", { name: "Auf keiner Seite" }).press("Enter")
      await expect(files(page)).toHaveCount(0)
      await search.fill("")
      await expect(library(page)).toContainText("60 von 1.000")
      expect(calls()).toBe(before)

      // A Field's choice from the library is as short and is searched the same way.
      await open(page, "Brotbackkurs")
      const image = formular(page).getByRole("group", { name: "Bild (Pflichtfeld)" })
      await image.getByRole("button", { name: "Aus den Fotos wählen" }).click()
      await expect(image.getByRole("radio")).toHaveCount(60)
      await shot(page, "auswahl", width, image)
      await image.getByRole("searchbox", { name: "Foto suchen" }).fill("foto 512")
      await image.getByRole("radio", { name: "Foto 512" }).click({ force: true })
      await expect(image.locator(".img-name")).toHaveText("Foto 512")
      await toLibrary(page)

      // Back from a file, the library is as the person left it.
      await search.fill("foto 77")
      await files(page).first().getByRole("link").click()
      await expect(page.getByRole("region", { name: "Datei", exact: true })).toBeVisible()
      await page.goBack()
      await expect(search).toHaveValue("foto 77")
      await expect(files(page)).toHaveCount(19)
    })
  })
}

/** Adds `count` photos to the library, as an import of an old site leaves them. */
const fill = async (site: Site, count: number) => {
  const { file } = JSON.parse(await site.read(`media/${FIXTURE_MEDIA[0]}/media.json`))
  const bytes = await readFile(join(site.root, `media/${FIXTURE_MEDIA[0]}/${file.name}`))
  for (let i = 1; i <= count; i++) {
    const id = `md_01MA${String(i).padStart(22, "0")}`
    await mkdir(join(site.root, "media", id))
    await writeFile(join(site.root, "media", id, file.name), bytes)
    await site.write(`media/${id}/media.json`, JSON.stringify({ format: 2, id, file, fields: { title: `Foto ${i}`, alt: null, caption: null, credit: null } }))
  }
}

/** How the upload of each file ends: the server takes it as ever, says that the session is over, or the line breaks before or after the server has the file. */
type End = "taken" | "sessionOver" | "neverArrives" | "answerLost"
const ending = (page: Page, ends: Readonly<Record<string, End>>) =>
  page.route("**/panel/api/media", async (route) => {
    const end = ends[decodeURIComponent(route.request().headers()["x-leporello-file-name"] ?? "")]
    if (end === "sessionOver") return route.fulfill({ status: 401, json: { error: "Bitte melde dich an." } })
    if (end === "neverArrives") return route.abort("connectionreset")
    if (end !== "answerLost") return route.fallback()
    await route.fetch()
    return route.abort("connectionreset")
  })

test.describe("when the session ends in the middle of an upload", () => {
  // The first photo is stored, and its answer still on its way, when the second hears that the session is over.
  test.use({ pauseAt: "stored:3" })

  const MISSING = (names: string) => `noch nicht hochgeladen: ${names}.`
  const EINS_WAITS = "1 Datei ist hochgeladen, aber noch nicht auf der Seite „Brotbackkurs“: „Eins.jpg“."
  const cases: ReadonlyArray<{ readonly name: string; readonly eins: End; readonly says: ReadonlyArray<string>; readonly not: ReadonlyArray<string> }> = [
    { name: "a photo the server was still storing is in the library", eins: "taken", says: [MISSING("„Zwei.jpg“, „Drei.jpg“"), EINS_WAITS], not: [] },
    { name: "a photo whose answer got lost is in the library", eins: "answerLost", says: [MISSING("„Zwei.jpg“, „Drei.jpg“"), EINS_WAITS], not: [] },
    { name: "a photo that never arrived is not", eins: "neverArrives", says: [MISSING("„Eins.jpg“, „Zwei.jpg“, „Drei.jpg“")], not: ["hochgeladen, aber"] },
  ]
  for (const { name, eins, says, not } of cases) {
    test(`the next login knows that ${name}`, async ({ page, site }) => {
      const photos = (await four(site)).slice(0, 3)
      await logIn(page, site)
      await withGallery(page, site)
      await ending(page, { "Eins.jpg": eins, "Zwei.jpg": "sessionOver" })
      const { arrive } = await holdBack(page)
      await open(page, "Brotbackkurs")
      await formular(page).getByRole("group", { name: "Galerie" }).getByLabel("Fotos hochladen").setInputFiles(photos)
      await open(page, "Kontakt")
      await expect(formular(page).getByRole("heading", { name: "Kontakt" })).toBeVisible()
      arrive("Eins.jpg")
      arrive("Zwei.jpg")
      await expect(page.getByRole("button", { name: "Anmelden", exact: true })).toBeVisible()
      await page.context().clearCookies()

      await logIn(page, site)

      const left = page.getByRole("status").filter({ hasText: "Beim letzten Mal" })
      for (const sentence of says) await expect(left).toContainText(sentence)
      for (const sentence of not) await expect(left).not.toContainText(sentence)
      expect(await titles(site)).toEqual(eins === "neverArrives" ? [] : ["Eins"])
    })
  }

  test("the panel says nothing of the files before the server has answered, and asks until it has", async ({ page, site }) => {
    const photos = (await four(site)).slice(0, 2)
    await logIn(page, site)
    await toLibrary(page)
    await expect(files(page)).toHaveCount(1)
    await ending(page, { "Zwei.jpg": "sessionOver" })
    await library(page).getByLabel(/hochladen$/).setInputFiles(photos)
    await expect(page.getByRole("button", { name: "Anmelden", exact: true })).toBeVisible()
    await page.context().clearCookies()
    let isBroken = true
    const asked = page.waitForRequest("**/panel/api/media/received")
    await page.route("**/panel/api/media/received", (route) => (isBroken ? route.abort("connectionreset") : route.continue()))

    await logIn(page, site)
    await asked
    await toLibrary(page)
    const left = page.getByText(/noch nicht hochgeladen/)
    await expect(files(page)).toHaveCount(2)
    await expect(left).toHaveCount(0)

    // Asked again, also by a tab that was reloaded meanwhile.
    await page.reload()
    await expect(files(page)).toHaveCount(2)
    await expect(left).toHaveCount(0)
    isBroken = false
    await expect(left).toHaveText("Beim letzten Mal war 1 Datei noch nicht hochgeladen: „Zwei.jpg“.")
  })

  test("a new version that was not taken over goes up after the next login, and stays a draft", async ({ page, site }) => {
    await logIn(page, site)
    await page.goto(`${site.url}/panel/#/medien/${FIXTURE_MEDIA[0]}`)
    const photo = await site.photo("Neu.jpg", 1200, 800)
    await page.route("**/panel/api/media/*/file", (route) => route.fulfill({ status: 401, json: { error: "Bitte melde dich an.", code: "sessionRanOut" } }))
    await page.getByLabel(/Neue Fassung/).setInputFiles(photo)
    await expect(page.getByRole("button", { name: "Anmelden", exact: true })).toBeVisible()
    await page.context().clearCookies()
    await page.unroute("**/panel/api/media/*/file")

    await logIn(page, site)

    await expect(page.getByText(/^Die neue Fassung von .* ist hochgeladen, aber noch nicht online\.$/)).toBeVisible({ timeout: 40_000 })
    await page.getByRole("link", { name: "Ansehen", exact: true }).click()
    await expect(page.getByRole("figure", { name: "Neue Fassung" })).toBeVisible()
    await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("Online ist noch die bisherige Fassung")
  })
})

test("after a session that someone ended, the next login names a photo whose place on its Page is lost, and a new version that never got there", async ({ page, site }) => {
  const photos = await four(site)
  await logIn(page, site)
  await withGallery(page, site)
  const over = { status: 401, json: { error: "Bitte melde dich an." } }
  // The first photo gets there, the draft that puts it on the Page doesn't, and the second photo meets the end of the session.
  await page.route("**/panel/api/media", (route) => (route.request().headers()["x-leporello-file-name"] === "Zwei.jpg" ? route.fulfill(over) : route.fallback()))
  await page.route("**/panel/api/pages/*/change-set", (route) => (route.request().method() === "PUT" ? undefined : route.fallback()))
  const { arrive } = await holdBack(page)
  await open(page, "Brotbackkurs")
  await formular(page).getByRole("group", { name: "Galerie" }).getByLabel("Fotos hochladen").setInputFiles(photos.slice(0, 2))
  arrive("Eins.jpg")
  // The list has it, and only the browser knows.
  await page.waitForFunction(() => Object.entries(localStorage).some(([key, value]) => key.startsWith("leporello.unsaved.") && String(value).includes('"md_')))
  arrive("Zwei.jpg")
  await expect(page.getByRole("button", { name: "Anmelden", exact: true })).toBeVisible()
  await page.context().clearCookies()
  await page.unrouteAll()

  await logIn(page, site)
  const left = page.getByRole("status").filter({ hasText: "Beim letzten Mal" })
  await expect(left).toContainText("1 Datei ist hochgeladen, aber noch nicht auf der Seite „Brotbackkurs“: „Eins.jpg“.")
  await left.getByRole("button", { name: "Meldung schließen" }).press("Enter")

  await page.goto(`${site.url}/panel/#/medien/${FIXTURE_MEDIA[0]}`)
  await page.route("**/panel/api/media/*/file", (route) => route.fulfill(over))
  await page.getByLabel(/Neue Fassung/).setInputFiles(await site.photo("Neu.jpg", 1200, 800))
  await expect(page.getByRole("button", { name: "Anmelden", exact: true })).toBeVisible()
  await page.context().clearCookies()
  await page.unrouteAll()

  await logIn(page, site)
  await expect(left).toContainText("war 1 Datei noch nicht hochgeladen: „Neu.jpg“.")
})

test("after a session that someone ended, nothing is said of a photo that is safe on its Page, whatever else was not saved there", async ({ page, site }) => {
  const photos = await four(site)
  await logIn(page, site)
  await withGallery(page, site)
  await page.route("**/panel/api/media", (route) => (route.request().headers()["x-leporello-file-name"] === "Zwei.jpg" ? route.fulfill({ status: 401, json: { error: "Bitte melde dich an." } }) : route.fallback()))
  const { arrive } = await holdBack(page)
  await open(page, "Brotbackkurs")
  const saved = page.waitForResponse((response) => response.request().method() === "PUT" && response.url().endsWith("/change-set") && (response.request().postData() ?? "").includes('"md_'))
  await formular(page).getByRole("group", { name: "Galerie" }).getByLabel("Fotos hochladen").setInputFiles(photos.slice(0, 2))
  arrive("Eins.jpg")
  expect((await saved).status()).toBe(200)
  await page.route("**/panel/api/pages/*/change-set", (route) => (route.request().method() === "PUT" ? undefined : route.fallback()))
  await formular(page).getByRole("textbox", { name: "Titel (Pflichtfeld)" }).fill("Nur im Browser")
  await page.waitForFunction(() => Object.entries(localStorage).some(([key, value]) => key.startsWith("leporello.unsaved.") && String(value).includes("Nur im Browser")))
  arrive("Zwei.jpg")
  await expect(page.getByRole("button", { name: "Anmelden", exact: true })).toBeVisible()
  await page.context().clearCookies()
  await page.unrouteAll()

  await logIn(page, site)
  const left = page.getByRole("status").filter({ hasText: "Beim letzten Mal" })
  await expect(left).toContainText("war 1 Datei noch nicht hochgeladen: „Zwei.jpg“.")
  await expect(left).not.toContainText("Eins.jpg")
})

test("files dropped on the library go up, and a picture dragged out of it does not", async ({ page, site }) => {
  await logIn(page, site)
  await toLibrary(page)
  await expect(files(page)).toHaveCount(1)
  const bytes = [...(await readFile(`${MEDIA}/gespraech.mp3`))]
  const drop = (own: boolean) =>
    page.evaluate(
      ([data, isOwn]) => {
        const transfer = new DataTransfer()
        transfer.items.add(new File([new Uint8Array(data)], "Gespräch.mp3"))
        const on = document.querySelector(".lib-thumb") ?? document.body
        if (isOwn) on.dispatchEvent(new DragEvent("dragstart", { bubbles: true, dataTransfer: transfer }))
        const taken = ["dragover", "drop"].map((type) => !on.dispatchEvent(new DragEvent(type, { bubbles: true, cancelable: true, dataTransfer: transfer })))
        if (isOwn) on.dispatchEvent(new DragEvent("dragend", { bubbles: true }))
        return taken
      },
      [bytes, own] as const,
    )

  expect(await drop(true)).toEqual([false, false])
  expect(await drop(false)).toEqual([true, true])

  await expect(page.getByRole("region", { name: "Datei", exact: true }).getByRole("heading", { level: 1 })).toHaveText("Gespräch")
  expect(await uploaded(site)).toHaveLength(1)
})

test("a file the library has is used where it was sent again", async ({ page, site }) => {
  await logIn(page, site)
  await open(page, "Brotbackkurs")
  const image = formular(page).getByRole("group", { name: "Bild (Pflichtfeld)" })
  const photo = await site.photo("Kurs.jpg", 1200, 800)
  await image.getByLabel("Foto hochladen").setInputFiles(photo)
  await expect(image.locator(".img-name")).toHaveText("Kurs")
  await image.getByRole("button", { name: "Aus den Fotos wählen" }).click()
  await image.getByRole("radio", { name: "Ein Laib Brot" }).click()
  await expect(image.locator(".img-name")).toHaveText("Ein Laib Brot")

  await image.getByLabel("Foto hochladen").setInputFiles(photo)

  await expect(image.locator(".img-name")).toHaveText("Kurs")
  await expect(image.getByRole("list", { name: "Hochladen" }), "It is simply there, without a word that sounds like a mistake.").toHaveCount(0)
  expect(await uploaded(site)).toHaveLength(1)
  await image.getByLabel("Foto hochladen").setInputFiles(`${MEDIA}/flyer.pdf`)
  await expect(image.getByRole("alert")).toHaveText("! Diese Art von Datei passt nicht in dieses Feld. Es nimmt: Bilder.")
  expect(await uploaded(site)).toHaveLength(1)
})

test("files whose answer got lost go online with those that follow, once the server is back", async ({ page, site }) => {
  const before = (await entries(site)).length
  await logIn(page, site)
  await toLibrary(page)
  await expect(files(page)).toHaveCount(1)
  const publish = "**/panel/api/media/publish"
  await page.route(publish, (route) => route.abort("connectionreset"))
  const upload = "**/panel/api/media"
  await page.route(upload, async (route) => {
    if (route.request().method() !== "PUT") return route.fallback()
    await route.fetch()
    return route.abort("connectionreset")
  })
  const chosen = library(page).getByLabel(/hochladen$/)
  await chosen.setInputFiles([await site.photo("Eins.jpg", 1200, 800), await site.photo("Zwei.jpg", 800, 1200)])
  await expect(rows(page).filter({ hasText: "Die Verbindung ist abgebrochen." })).toHaveCount(2)
  await page.unroute(upload)

  await chosen.setInputFiles([await site.photo("Drei.jpg", 1000, 1000)])
  // One file alone opens once it is stored.
  await expect(page.getByRole("heading", { name: "Drei" })).toBeVisible()
  await page.unroute(publish)

  await expect.poll(async () => (await uploaded(site)).length === 3 && (await uploaded(site)).every((id) => existsSync(join(site.root, "media", id, "media.json")))).toBe(true)
  expect(await titles(site)).toEqual(["Eins", "Zwei", "Drei"])
  expect((await entries(site)).length).toBe(before + 1)
})

test("what an earlier visit left waiting goes online although the server is busy as the panel opens", async ({ page, site }) => {
  await logIn(page, site)
  await toLibrary(page)
  const publish = "**/panel/api/media/publish"
  await page.route(publish, (route) => route.abort("connectionreset"))
  await library(page).getByLabel(/hochladen$/).setInputFiles([await site.photo("Eins.jpg", 1200, 800), await site.photo("Zwei.jpg", 800, 1200)])
  await expect(library(page).getByRole("status").filter({ hasText: "2 von 2 Dateien hochgeladen" })).toBeVisible()
  await page.goto("chrome://crash").catch(() => undefined)

  const next = await page.context().newPage()
  let asked = 0
  await next.route(publish, (route) => (++asked === 1 ? route.fulfill({ status: 503, json: { error: "Gerade ist viel los." } }) : route.fallback()))
  await next.goto(`${site.url}/panel/#/medien`)
  await expect(files(next)).toHaveCount(3)
  await expect.poll(async () => (await uploaded(site)).every((id) => existsSync(join(site.root, "media", id, "media.json")))).toBe(true)
  await expect(next.getByText("Gerade ist viel los.")).toHaveCount(0)
})

test("a late answer from when the panel opened keeps files from going online no more than a busy server does", async ({ page, site }) => {
  const publish = "**/panel/api/media/publish"
  const opened = Promise.withResolvers<void>()
  let asked = 0
  await page.route(publish, async (route) => {
    asked++
    if (asked === 1) {
      const response = await route.fetch()
      await opened.promise
      return route.fulfill({ response })
    }
    return asked === 2 ? route.fulfill({ status: 503, json: { error: "Gerade ist viel los." } }) : route.fallback()
  })
  await page.route("**/panel/api/media", async (route) => {
    if (route.request().method() !== "PUT") return route.fallback()
    await route.fetch()
    return route.abort("connectionreset")
  })
  await logIn(page, site)
  await toLibrary(page)
  await library(page).getByLabel(/hochladen$/).setInputFiles([await site.photo("Eins.jpg", 1200, 800), await site.photo("Zwei.jpg", 800, 1200)])
  await expect(rows(page).filter({ hasText: "Die Verbindung ist abgebrochen." })).toHaveCount(2)
  await expect.poll(() => asked).toBe(2)

  opened.resolve()

  await expect.poll(async () => (await uploaded(site)).filter((id) => existsSync(join(site.root, "media", id, "media.json"))).length, { timeout: 15_000 }).toBe(2)
})
