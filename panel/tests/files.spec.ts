import { execFile } from "node:child_process"
import { mkdir, readFile, rm } from "node:fs/promises"
import { join, resolve } from "node:path"
import { promisify } from "node:util"
import type { Locator, Page } from "@playwright/test"
import { EMAIL, expect, KURS, openPage, PASSWORD, places, type Site, test, toLibrary } from "./site.ts"

// Photos and documents as someone meets them who opens the panel for the first time: exchange a form that stands
// on several Pages, delete a pile of documents, keep the heads in the picture, describe three photos, and find a
// link's target. With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const BROT = "md_01JFQB00000000000000000000"
const PREISLISTE = "md_01JFQD00000000000000000000"
const DOWNLOADS = "content/downloads/page.json"
const NEWS = "content/neues/page.json"

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}

/** Lists of documents on a Page of their own, and two shapes the design cuts photos to. */
const withDownloads = async (site: Site) => {
  const schema = "releases/test/site/schema.php"
  await site.write(
    schema,
    (await site.read(schema))
      .replace("    ->templates(\n", () => `    ->crops(\\Leporello\\Schema\\Crop::make('karte', 'Karte', 3, 2)->onPhones('Karte am Handy', 1, 1), \\Leporello\\Schema\\Crop::make('titelbild', 'Titelbild', 21, 9))
    ->templates(
        Template::make('downloads', 'Downloads')->fields($titel(), Items::make('eintraege', 'Einträge')->fields(Link::make('datei', 'Dokument')->required(), Text::make('name', 'Name'))),
        Template::make('bericht', 'Bericht')->newestFirst('datum')->fields($titel(), Date::make('datum', 'Datum')->required()),
        Template::make('fotos', 'Fotoseite')->fields($titel(), Items::make('bilder', 'Bilder')->fields(Image::make('bild', 'Bild')->required()->crops('karte'))),
`),
  )
  const template = await site.read("releases/test/site/templates/seite.php")
  for (const name of ["downloads", "bericht"]) await site.write(`releases/test/site/templates/${name}.php`, template)
  await site.write("releases/test/site/templates/fotos.php", `<?php foreach ($page->bilder as $b): ?><?= $b->bild->img('20rem', crop: \\Site\\Crop::Karte) ?><?php endforeach ?>`)
  await promisify(execFile)(process.env.PHP ?? "php", [resolve(import.meta.dirname, "../../bin/leporello"), "build"], { cwd: site.root })
}

const writePage = async (site: Site, path: string, id: string, template: string, fields: Readonly<Record<string, unknown>>) => {
  await mkdir(join(site.root, "content", path), { recursive: true })
  await site.write(`content/${path}/page.json`, `${JSON.stringify({ format: 2, id, template, status: "listed", fields }, null, 4)}\n`)
  // A hand edit has no log entry, so where files are used is read anew.
  await rm(join(site.root, "storage/state/media-uses.json"), { force: true })
}

const item = (n: number, fields: Readonly<Record<string, unknown>>) => ({ id: `it_01JFQ9D0C${String(n).padStart(17, "0")}`, fields })

const pdf = async (n: number) => Buffer.concat([await readFile(join(import.meta.dirname, "../../tests/fixtures/media/flyer.pdf")), Buffer.from("\n".repeat(n))])

const library = (page: Page, name: "Dokumente" | "Fotos") => page.getByRole("region", { name, exact: true })
const toast = (page: Page) => page.locator(".ts-at")
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })

/** The tab closes, as when the telephone rings, and a new one opens the panel. */
const reopened = async (page: Page, site: Site): Promise<Page> => {
  const context = page.context()
  const next = await context.newPage()
  await page.close({ runBeforeUnload: true })
  await expect.poll(() => context.pages().length).toBe(1)
  await next.goto(`${site.url}/panel/`)
  await expect(next.getByRole("region", { name: "Noch nicht online" })).toBeVisible()
  return next
}

const fields = async (site: Site, path: string) => JSON.parse(await site.read(path)).fields
const fileOf = async (site: Site, id: string): Promise<string> => JSON.parse(await site.read(`media/${id}/media.json`)).file.name
const logged = async (site: Site) => (await promisify(execFile)("sh", ["-c", "ls content/.changes/log/*/*.json 2>/dev/null | wc -l"], { cwd: site.root })).stdout.trim()

const shot = async (page: Page, name: string, width: number) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots === undefined) return
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme, reducedMotion: "reduce" })
    await page.screenshot({ path: `${shots}/${name}-${width}-${colorScheme}.png` })
  }
  await page.emulateMedia({ colorScheme: "light" })
}

/** Documents as the library's upload brings them, in the order given, with their IDs. */
const documents = async (page: Page, site: Site, names: ReadonlyArray<string>): Promise<ReadonlyArray<string>> => {
  await toLibrary(page, "Dokumente")
  const before = await logged(site)
  await library(page, "Dokumente")
    .getByLabel("Dokumente hochladen")
    .setInputFiles(await Promise.all(names.map(async (name, i) => ({ name: `${name}.pdf`, mimeType: "application/pdf", buffer: await pdf(i + 1) }))))
  await expect(library(page, "Dokumente").getByText(`${names.length} von ${names.length} Dateien hochgeladen`)).toBeVisible({ timeout: 40_000 })
  await expect.poll(() => logged(site)).not.toBe(before)
  await library(page, "Dokumente").getByRole("button", { name: "Liste schließen" }).click()
  const hrefs = await Promise.all(names.map((name) => library(page, "Dokumente").getByRole("link", { name: new RegExp(`^${name} `) }).getAttribute("href")))
  return hrefs.map((href) => href?.split("/").at(-1) ?? "")
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("a new version stands beside the one online until one press puts it online on every Page, whenever the tab closes", async ({ page, site }) => {
      await withDownloads(site)
      await writePage(site, "downloads", "pg_01JFQ9D0WN10ADS00000000000", "downloads", { title: "Downloads", eintraege: [item(1, { datei: PREISLISTE, name: null })] })
      await writePage(site, "verein", "pg_01JFQ9VERE1N00000000000000", "downloads", { title: "Förderverein", eintraege: [item(1, { datei: PREISLISTE, name: "Was der Beitrag kostet" })] })
      await logIn(page, site)
      await toLibrary(page, "Dokumente")
      const row = library(page, "Dokumente").getByRole("listitem").filter({ hasText: "Preisliste" })
      await expect(row).toContainText("Steht auf: Downloads, Förderverein")
      await shot(page, "dokumente", width)
      const before = await fileOf(site, PREISLISTE)

      await row.getByLabel("Neue Fassung für Preisliste").setInputFiles({ name: "Preise 2027.pdf", mimeType: "application/pdf", buffer: await pdf(3) })

      const file = page.getByRole("region", { name: "Datei" })
      const next = file.getByRole("figure", { name: "Neue Fassung" })
      await expect(next).toContainText("Preise 2027.pdf")
      await expect(next.locator("[data-shown] canvas")).toBeVisible()
      await expect(file.getByRole("figure", { name: "Jetzt online" }).locator("[data-shown] canvas")).toBeVisible()
      await expect(file.getByRole("list", { name: "Steht auf" }).getByRole("link")).toHaveText(["Downloads", "Förderverein"])
      // A name leads to where visitors see the document, and what stands beside it there leads to where one changes that.
      await expect(file.getByRole("link", { name: "Förderverein" })).toHaveAttribute("href", "/verein/")
      await expect(file.getByRole("listitem").filter({ hasText: "Förderverein" })).toContainText("Dort steht: „Was der Beitrag kostet“")
      await expect(status(page)).toContainText("Online ist noch die bisherige Fassung")
      expect(await fileOf(site, PREISLISTE)).toBe(before)
      await shot(page, "neue-fassung", width)

      // The telephone: the tab goes, and it is on the start page.
      const again = await reopened(page, site)
      const waiting = again.getByRole("region", { name: "Noch nicht online" }).getByRole("listitem").filter({ hasText: "Preisliste" })
      await expect(waiting).toContainText(/Neue Fassung der Datei\s*von dir, heute/)
      await shot(again, "start-neue-fassung", width)
      await waiting.getByRole("link").click()
      await again.getByRole("button", { name: "Veröffentlichen", exact: true }).click()

      await expect(status(again)).toContainText("Veröffentlicht. Die neue Fassung ist online.")
      const after = await fileOf(site, PREISLISTE)
      expect(after).not.toBe(before)
      for (const path of ["downloads", "verein"]) expect(await fields(site, `content/${path}/page.json`)).toMatchObject({ eintraege: [{ fields: { datei: PREISLISTE } }] })
      await again.goto(`${site.url}/panel/#/`)
      await expect(again.getByRole("list", { name: "Zuletzt geändert" })).toContainText(/Preisliste\s*Datei ausgetauscht\s*Du, heute/)
      await expect(again.getByText("Alles ist online.")).toBeVisible()

      await again.goto(`${site.url}/panel/#/medien/${PREISLISTE}`)
      await expect(again.getByRole("region", { name: "Datei" })).toContainText(/Online seit heute, \d\d?:\d\d, anna/)
      await again.getByRole("list", { name: "Frühere Fassungen" }).getByRole("button", { name: "Zurückholen" }).click()
      await expect(status(again)).toContainText("Online ist noch die bisherige Fassung")
      expect(await fileOf(site, PREISLISTE)).toBe(after)
      await again.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status(again)).toContainText("Die neue Fassung ist online.")
      expect(await fileOf(site, PREISLISTE)).toBe(before)

      // The file that is online already says so in words, and nothing waits to be published.
      await again.getByLabel("Neue Fassung für Preisliste").setInputFiles(join(site.root, `media/${PREISLISTE}/${before}`))
      await expect(toast(again)).toContainText("Das ist genau die Datei, die bei „Preisliste“ schon online ist.")
      await expect(status(again)).toHaveText("Online")
    })

    test("an exchange that fails says so on the start page and at the document, also after the tab closed, and goes on by itself at the next visit", async ({ page, site }) => {
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/medien/${PREISLISTE}`)
      const before = await fileOf(site, PREISLISTE)
      let isBroken = true
      await page.context().route("**/panel/api/media/*/file", (route) => (isBroken ? route.abort("connectionreset") : route.continue()))
      const failure = (tab: Page) => tab.getByRole("region", { name: "Datei" }).getByRole("alert")
      const line = (tab: Page) => tab.getByRole("region", { name: "Noch nicht online" }).getByRole("listitem").filter({ hasText: "Preisliste" })
      const send = async (tab: Page, name: string, n: number) => {
        await tab.getByLabel("Neue Fassung für Preisliste").setInputFiles({ name, mimeType: "application/pdf", buffer: await pdf(n) })
        await expect(failure(tab)).toContainText("Nicht hochgeladen, online ist weiter die bisherige Fassung. Die Verbindung ist abgebrochen.")
      }
      await send(page, "Preise 2027.pdf", 3)
      await shot(page, "nicht-hochgeladen", width)

      const second = await reopened(page, site)
      await expect(line(second)).toContainText("Neue Fassung „Preise 2027.pdf“, nicht hochgeladen")
      await expect(second.getByText("Alles ist online.")).toHaveCount(0)
      await shot(second, "start-nicht-hochgeladen", width)
      await line(second).getByRole("link").click()
      isBroken = false
      await second.getByRole("button", { name: "Noch einmal versuchen" }).click()
      const next = (tab: Page) => tab.getByRole("figure", { name: "Neue Fassung" })
      await expect(next(second)).toContainText("Preise 2027.pdf")
      isBroken = true
      await send(second, "Preise 2027 richtig.pdf", 5)

      isBroken = false
      const third = await reopened(second, site)
      await expect(toast(third)).toContainText("Die neue Fassung von „Preisliste“ ist hochgeladen, aber noch nicht online.")
      await expect(line(third)).toContainText(/Neue Fassung der Datei\s*von dir, heute/)
      await toast(third).getByRole("link", { name: "Ansehen" }).click()
      await expect(next(third)).toContainText("Preise 2027 richtig.pdf")
      expect(await fileOf(site, PREISLISTE)).toBe(before)
    })

    test("a document that is likely the new version of one on the website is asked about once, before it is sent", async ({ page, site }) => {
      await withDownloads(site)
      await writePage(site, "downloads", "pg_01JFQ9D0WN10ADS00000000000", "downloads", { title: "Downloads", eintraege: [item(1, { datei: PREISLISTE, name: null })] })
      await writePage(site, "verein", "pg_01JFQ9VERE1N00000000000000", "downloads", { title: "Förderverein", eintraege: [item(1, { datei: PREISLISTE, name: null })] })
      await logIn(page, site)
      await toLibrary(page, "Dokumente")
      const documents = library(page, "Dokumente")
      await expect(documents).toContainText("Mit einer neuen Fassung bleiben Adresse und Seiten gleich. Online geht sie mit „Veröffentlichen“.")
      const lines = documents.getByRole("list", { name: "Dokumente" }).getByRole("listitem")
      await expect(lines).toHaveCount(1)
      const before = await logged(site)
      const choose = async () => documents.getByLabel("Dokumente hochladen").setInputFiles({ name: "Preisliste_2027.pdf", mimeType: "application/pdf", buffer: await pdf(3) })
      const question = page.getByRole("dialog", { name: "Ist das die neue Fassung von „Preisliste“?" })

      // Closed without an answer, nothing was sent.
      await choose()
      await expect(question).toContainText("Du hast „Preisliste_2027.pdf“ gewählt. Die bisherige Fassung steht auf Downloads und Förderverein.")
      await shot(page, "neue-fassung-frage", width)
      await page.keyboard.press("Escape")
      await expect(question).toHaveCount(0)
      await expect(lines).toHaveCount(1)
      expect(await logged(site)).toBe(before)

      // Nor does it get lost in silence when the telephone rings.
      await choose()
      await expect(question).toBeVisible()
      page.once("dialog", (dialog) => void dialog.accept())
      const again = await reopened(page, site)
      await expect(again.getByText("Beim letzten Mal war 1 Datei noch nicht hochgeladen: „Preisliste_2027.pdf“.")).toBeVisible()
      await toLibrary(again, "Dokumente")
      await library(again, "Dokumente").getByLabel("Dokumente hochladen").setInputFiles({ name: "Preisliste_2027.pdf", mimeType: "application/pdf", buffer: await pdf(3) })
      await again.getByRole("button", { name: "Ja, austauschen" }).click()
      await expect(again.getByRole("figure", { name: "Neue Fassung" })).toContainText("Preisliste_2027.pdf")
      await again.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status(again)).toContainText("Veröffentlicht. Die neue Fassung ist online.")
      expect((await site.read(`media/${PREISLISTE}/${(await fileOf(site, PREISLISTE)).slice(0, 16)}.name`)).trim()).toBe("Preisliste_2027.pdf")
      await toLibrary(again, "Dokumente")
      await expect(library(again, "Dokumente").getByRole("list", { name: "Dokumente" }).getByRole("listitem")).toHaveCount(1)
    })

    test("a document kept beside the other stands on no page, and nothing calls it online", async ({ page, site }) => {
      await withDownloads(site)
      await writePage(site, "downloads", "pg_01JFQ9D0WN10ADS00000000000", "downloads", { title: "Downloads", eintraege: [item(1, { datei: PREISLISTE, name: null })] })
      await logIn(page, site)
      await toLibrary(page, "Dokumente")
      await library(page, "Dokumente").getByLabel("Dokumente hochladen").setInputFiles({ name: "Preisliste_2027.pdf", mimeType: "application/pdf", buffer: await pdf(3) })
      await page.getByRole("button", { name: "Nein, beide behalten" }).click()

      const file = page.getByRole("region", { name: "Datei" })
      await expect(file.getByRole("heading", { level: 1 })).toHaveText("Preisliste_2027")
      await expect(status(page)).toHaveText("Auf keiner Seite")
      await expect(file).toContainText(/Hochgeladen heute, \d{1,2}:\d\d, anna/)
      await expect(file).not.toContainText("Online")
      await shot(page, "auf-keiner-seite", width)
      await page.getByLabel("Titel", { exact: true }).fill("Preise für Vereine")
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status(page)).toHaveText("Veröffentlicht. Die Datei steht noch auf keiner Seite.")
      await toLibrary(page, "Dokumente")
      await expect(library(page, "Dokumente").getByRole("list", { name: "Dokumente" }).getByRole("listitem")).toHaveCount(2)
    })

    test("the place of the new version says what happens at every moment, however the answers come", async ({ page, site }) => {
      await withDownloads(site)
      await writePage(site, "downloads", "pg_01JFQ9D0WN10ADS00000000000", "downloads", { title: "Downloads", eintraege: [item(1, { datei: PREISLISTE, name: null })] })
      await logIn(page, site)
      await toLibrary(page, "Dokumente")
      const file = page.getByRole("region", { name: "Datei" })
      const next = file.getByRole("figure", { name: "Neue Fassung" })
      const record = (url: URL) => url.pathname === `/panel/api/media/${PREISLISTE}`

      // The file is read before the server has the new version, and that answer comes after it: it would show the old one alone.
      const [stored, held] = [Promise.withResolvers<void>(), Promise.withResolvers<void>()]
      let reads = 0
      await page.route(record, async (route) => {
        const response = await route.fetch()
        if (++reads === 1) {
          held.resolve()
          await stored.promise
        }
        await route.fulfill({ response })
      })
      await page.route(`**/panel/api/media/${PREISLISTE}/file`, async (route) => {
        await held.promise
        const response = await route.fetch()
        await route.fulfill({ response })
        stored.resolve()
      })
      await library(page, "Dokumente").getByLabel("Neue Fassung für Preisliste").setInputFiles({ name: "Preise 2027.pdf", mimeType: "application/pdf", buffer: await pdf(3) })
      await expect(page.getByRole("main")).toContainText("„Preise 2027.pdf“ wird hochgeladen …")
      await expect(next).toContainText("Preise 2027.pdf")
      await page.unroute(record)
      await page.unroute(`**/panel/api/media/${PREISLISTE}/file`)

      // The server has the next one, and until the file is read again it is still on its way.
      const read = Promise.withResolvers<void>()
      await page.route(record, async (route) => {
        await read.promise
        await route.continue()
      })
      const sent = page.waitForResponse(`**/panel/api/media/${PREISLISTE}/file`)
      await file.getByLabel("Neue Fassung für Preisliste").setInputFiles({ name: "Preise 2027 richtig.pdf", mimeType: "application/pdf", buffer: await pdf(5) })
      await sent
      await expect(next).toHaveText("Neue Fassung, wird hochgeladen …")
      await expect(status(page)).toContainText("Online ist noch die bisherige Fassung")
      await expect(page.getByRole("button", { name: "Veröffentlichen", exact: true })).toBeDisabled()
      read.resolve()
      await expect(next).toContainText("Preise 2027 richtig.pdf")
      await page.unroute(record)

      // What is above and what is below say the same as soon as it is online, before the file is read again.
      const after = Promise.withResolvers<void>()
      await page.route(record, async (route) => {
        await after.promise
        await route.continue()
      })
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die neue Fassung ist online.")
      await expect(next).toHaveCount(0)
      await expect(file).toContainText("Preise 2027 richtig.pdf")
      await expect(file).toContainText(/Online seit heute, \d{1,2}:\d\d/)
      after.resolve()
      await expect(file).toContainText(/Online seit heute, \d{1,2}:\d\d, anna/)
    })

    test("a link to a document exchanges it from the Page it stands on", async ({ page, site }) => {
      await withDownloads(site)
      const id = "pg_01JFQ9D0WN10ADS00000000000"
      await writePage(site, "downloads", id, "downloads", { title: "Downloads", eintraege: [item(1, { datei: PREISLISTE, name: null })] })
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/${id}`)
      const link = page.getByRole("group", { name: "Dokument", exact: false }).filter({ has: page.getByRole("button", { name: "Anderes Ziel wählen" }) }).last()
      await expect(link).toContainText("Mit einer neuen Fassung bleiben Adresse und Seiten gleich.")
      await link.getByLabel("Neue Fassung für Preisliste").setInputFiles({ name: "Preise 2027.pdf", mimeType: "application/pdf", buffer: await pdf(3) })
      await expect(page.getByRole("figure", { name: "Neue Fassung" })).toContainText("Preise 2027.pdf")
    })

    test("the start page has all its tasks at once, before the library is read", async ({ page, site }) => {
      await page.route((url) => url.pathname === "/panel/api/media", () => undefined)
      await logIn(page, site)
      await expect(page.getByRole("list", { name: "Was steht an?" })).toContainText("Dokument austauschen")
    })

    test("a file dropped on a document's line is a new version of it, and one dropped beside it is not", async ({ page, site }) => {
      await logIn(page, site)
      await toLibrary(page, "Dokumente")
      const before = await fileOf(site, PREISLISTE)
      const bytes = [...(await pdf(4))]
      // A browser lets go of a file only where the page has taken the drag, so not before the list listens.
      const drop = (target: string, name: string) =>
        expect
          .poll(() =>
            page.locator(target).first().evaluate(
              (element, [data, called]) => {
                const transfer = new DataTransfer()
                transfer.items.add(new File([new Uint8Array(data)], called, { type: "application/pdf" }))
                const isTaken = (type: string) => !element.dispatchEvent(new DragEvent(type, { dataTransfer: transfer, bubbles: true, cancelable: true }))
                return isTaken("dragover") && isTaken("drop")
              },
              [bytes, name] as const,
            ),
          )
          .toBe(true)
      await drop(`[data-file="${PREISLISTE}"] a`, "Preise 2027.pdf")
      await expect(page.getByRole("figure", { name: "Neue Fassung" })).toContainText("Preise 2027.pdf")
      expect(await fileOf(site, PREISLISTE)).toBe(before)

      await page.getByRole("button", { name: "Änderung verwerfen" }).click()
      await page.getByRole("dialog").getByRole("button", { name: "Verwerfen" }).click()
      await expect(status(page)).toHaveText("Auf keiner Seite")
      await toLibrary(page, "Dokumente")
      await drop(".lib-h", "Merkblatt.pdf")
      await expect(page.getByRole("region", { name: "Datei" }).getByRole("heading", { level: 1 })).toHaveText("Merkblatt")
      await expect(page.getByRole("region", { name: "Datei" })).toContainText("Auf keiner Seite.")
    })

    test("a message names its document and is gone at the next one", async ({ page, site }) => {
      await logIn(page, site)
      await documents(page, site, ["Altes Merkblatt", "Curriculum"])
      await library(page, "Dokumente").getByRole("link", { name: /^Altes Merkblatt/ }).click()
      await page.getByRole("button", { name: "Dokument löschen" }).click()
      await page.getByRole("dialog").getByRole("button", { name: "Löschen", exact: true }).click()
      await expect(toast(page)).toContainText("„Altes Merkblatt“ ist gelöscht und liegt im Papierkorb.")
      await expect(library(page, "Dokumente")).toBeVisible()
      await library(page, "Dokumente").getByRole("link", { name: /^Curriculum/ }).click()
      await expect(page.getByRole("region", { name: "Datei" }).getByRole("heading", { level: 1 })).toHaveText("Curriculum")
      await expect(toast(page)).toBeEmpty()
    })

    test("many documents go at once with their list entries, one a text links stays, and all come back", async ({ page, site }) => {
      await withDownloads(site)
      await logIn(page, site)
      const names = Array.from({ length: 6 }, (_, i) => `Curriculum ${i + 1}`)
      const ids = await documents(page, site, [...names, "Merkblatt"])
      await writePage(site, "downloads", "pg_01JFQ9D0WN10ADS00000000000", "downloads", { title: "Downloads", eintraege: ids.map((datei, i) => item(i, { datei, name: null })) })
      await writePage(site, "neues", "pg_01JFQ9NEVES000000000000000", "artikel", {
        title: "Neues",
        text: { type: "doc", content: [{ type: "paragraph", content: [{ type: "text", text: "Lest das Merkblatt.", marks: [{ type: "link", attrs: { href: ids.at(-1) } }] }] }] },
      })
      const before = await fields(site, DOWNLOADS)
      await page.reload()

      const list = library(page, "Dokumente")
      await list.getByRole("checkbox", { name: /^Alle \d+ auswählen/ }).check()
      await list.getByRole("checkbox", { name: "Preisliste auswählen" }).uncheck()
      await expect(list.getByRole("group", { name: "Auswahl" })).toContainText("7 ausgewählt")
      await list.getByRole("group", { name: "Auswahl" }).getByRole("button", { name: "Löschen" }).click()
      const question = page.getByRole("dialog", { name: "6 Dokumente löschen?" })
      await expect(question).toContainText("Die Einträge verschwinden auch auf: Downloads. Danach liegen sie im Papierkorb und lassen sich zurückholen.")
      await expect(question.getByRole("list", { name: "Was bleibt" })).toContainText("„Merkblatt“ wird im Inhalt gebraucht. Nimm es dort zuerst heraus: Neues.")
      await shot(page, "loeschen", width)
      await question.getByRole("button", { name: "6 Dokumente löschen" }).click()

      await expect(toast(page)).toContainText("6 Dateien gelöscht. Sie liegen im Papierkorb.")
      await expect(list.getByRole("list", { name: "Dokumente" }).getByRole("listitem")).toHaveCount(2)
      expect((await fields(site, DOWNLOADS)).eintraege).toHaveLength(1)
      await toast(page).getByRole("button", { name: "Rückgängig" }).click()
      await expect(list.getByRole("list", { name: "Dokumente" }).getByRole("listitem")).toHaveCount(8)
      expect(await fields(site, DOWNLOADS)).toEqual(before)
      expect(await site.read(NEWS)).toContain(ids.at(-1))
    })

    test("one press says what of a photo must stay visible, with every shape beside it, and the website keeps to it", async ({ page, site }) => {
      await withDownloads(site)
      await writePage(site, "album", "pg_01JFQ9A1BVM000000000000000", "fotos", { title: "Album", bilder: [item(1, { bild: BROT })] })
      await logIn(page, site)
      await toLibrary(page, "Fotos")
      await library(page, "Fotos").getByRole("link", { name: /^Ein Laib Brot/ }).click()
      const file = page.getByRole("region", { name: "Datei" })
      const cuts = file.getByRole("list", { name: "So schneidet die Website zu" })
      await expect(cuts.getByRole("listitem")).toHaveText(["Karte", "Karte am Handy"])

      const photo = file.getByRole("button", { name: /^Was immer zu sehen sein soll/ })
      const box = await photo.boundingBox()
      if (box === null) throw new Error("The photo is not on the screen")
      await photo.click({ position: { x: box.width * 0.2, y: box.height * 0.1 } })
      for (const cut of await cuts.getByRole("img", { includeHidden: true }).all()) expect(await cut.evaluate((img) => getComputedStyle(img).objectPosition)).toBe("20% 10%")
      // The frame is the photo, or a press would mean another spot than the one pressed.
      const inside = await photo.locator("img").boundingBox()
      expect([Math.round(inside?.width ?? 0), Math.round(inside?.height ?? 0)]).toEqual([Math.round(box.width), Math.round(box.height)])
      await shot(page, "foto-punkt", width)
      await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("Gespeichert")
      await page.reload()
      await expect(photo).toHaveAccessibleName(/20 % von links, 10 % von oben/)
      await expect(page.getByText("gibt es so nicht mehr")).toHaveCount(0)
      await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("Gespeichert: 1 Änderung")
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("online")
      expect(await (await fetch(`${site.url}/album/`)).text()).toMatch(/data-crop="karte" style="object-position: 20% 10%"/)

      // By keyboard too, and back to the middle.
      await photo.press("ArrowRight")
      await expect(photo).toHaveAccessibleName(/25 % von links, 10 % von oben/)
      await file.getByRole("button", { name: "Zurück zur Mitte" }).click()
      await expect(photo).toHaveAccessibleName(/50 % von links, 50 % von oben/)

      // No point keeps everyone of a class in one row: then the whole photo shows, in every shape, with its own colours around it.
      const whole = file.getByRole("button", { name: "Ganzes Foto zeigen" })
      await whole.click()
      await expect(whole).toHaveAttribute("aria-pressed", "true")
      await expect(photo).toHaveAccessibleName(/das ganze Foto/)
      const seen = (img: Locator) => img.evaluate((element) => [getComputedStyle(element).objectFit, getComputedStyle(element).backgroundImage.slice(0, 26)])
      for (const cut of await cuts.getByRole("img", { includeHidden: true }).all()) await expect.poll(() => seen(cut)).toEqual(["contain", 'url("data:image/png;base64'])
      await shot(page, "foto-ganz", width)
      await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("Gespeichert")
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("online")
      const visitor = await page.context().newPage()
      await visitor.goto(`${site.url}/album/`)
      expect(await seen(visitor.locator("img[data-crop=karte]"))).toEqual(["contain", 'url("data:image/png;base64'])
      await visitor.close()
      // Another press takes it back, and one on the photo says the point again.
      await whole.click()
      await expect(photo).toHaveAccessibleName(/50 % von links, 50 % von oben/)
    })

    test("the word on a photo the page doesn't show stays while one types, so nothing below it moves", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      const word = "Auf dieser Seite selbst ist das Foto nicht zu sehen"
      await expect(page.getByText(word)).toBeVisible()
      const gone = await page.evaluateHandle((word) => {
        const times = { count: 0 }
        new MutationObserver(() => void (document.body.textContent.includes(word) || times.count++)).observe(document.body, { subtree: true, childList: true, characterData: true })
        return times
      }, word)
      await page.getByRole("region", { name: "Formular" }).getByLabel("Titel").first().fill("Brotbackkurs am Abend")
      await expect(status(page)).toContainText("Gespeichert")
      await expect(page.locator("iframe").contentFrame().getByRole("heading", { level: 1 })).toHaveText("Brotbackkurs am Abend")
      await expect(page.getByText(word)).toBeVisible()
      expect(await gone.evaluate(({ count }) => count)).toBe(0)
    })

    test("a photo just chosen is never called missing from a page that is about to show it", async ({ page, site }) => {
      await withDownloads(site)
      await writePage(site, "album", "pg_01JFQ9A1BVM000000000000000", "fotos", { title: "Album", bilder: [item(1, { bild: BROT })] })
      await logIn(page, site)
      await openPage(page, "Album")
      const entry = page.getByRole("group", { name: "Eintrag 1", exact: true })
      await entry.getByRole("button", { expanded: false }).click()
      await expect(entry.getByLabel("Beschreibung")).toHaveValue("Ein Laib Brot")
      const word = "Auf dieser Seite selbst ist das Foto nicht zu sehen"
      const said = await page.evaluateHandle((word) => {
        const times = { count: 0 }
        new MutationObserver(() => void (document.body.textContent.includes(word) && times.count++)).observe(document.body, { subtree: true, childList: true, characterData: true })
        return times
      }, word)
      await entry.locator("input[type=file]").setInputFiles(await site.photo("Lauf.jpg", 900, 600))
      await expect(status(page)).toContainText("Gespeichert: 1 Änderung", { timeout: 40_000 })
      const src = await entry.locator(".pt-photo img").getAttribute("src")
      const id = src?.match(/md_\w{26}/)?.[0]
      if (id === undefined) throw new Error(`The entry shows ${src}`)
      await expect(page.locator("iframe").contentFrame().locator(`img[src*="${id}"]`)).toHaveCount(1)
      expect(await said.evaluate(({ count }) => count)).toBe(0)
    })

    test("three photos are described one after the other and go online together", async ({ page, site }) => {
      await logIn(page, site)
      await toLibrary(page, "Fotos")
      await library(page, "Fotos").getByLabel("Fotos hochladen").setInputFiles([await site.photo("Lauf.jpg", 900, 600), await site.photo("Chor.jpg", 600, 900), await site.photo("Labor.jpg", 800, 800)])
      await expect(library(page, "Fotos").getByText("3 von 3 Dateien hochgeladen")).toBeVisible({ timeout: 40_000 })
      await library(page, "Fotos").getByRole("button", { name: "Ohne Beschreibung" }).click()
      const before = await logged(site)
      for (const [name, text] of [["Lauf", "Zwei Kinder laufen über die Wiese"], ["Chor", "Der Chor singt in der Aula"], ["Labor", "Ein Versuch im Labor"]] as const)
        await library(page, "Fotos").getByLabel(`Beschreibung für ${name}`).fill(text)
      await shot(page, "beschreiben", width)
      await library(page, "Fotos").getByRole("button", { name: "3 Beschreibungen veröffentlichen" }).click()
      await expect(toast(page)).toContainText("3 Beschreibungen sind online.")
      expect(Number(await logged(site))).toBeLessThanOrEqual(Number(before) + 2)
      await expect(library(page, "Fotos").getByRole("button", { name: "Ohne Beschreibung" })).toHaveCount(0)
      await toast(page).getByRole("button", { name: "Rückgängig" }).click()
      await expect(library(page, "Fotos").getByRole("list", { name: "Fotos ohne Beschreibung" }).getByRole("listitem")).toHaveCount(3)
    })

    test("a gallery takes several photos first, and each is described where it stands", async ({ page, site }) => {
      await withDownloads(site)
      await writePage(site, "album", "pg_01JFQ9A1BVM000000000000000", "fotos", { title: "Album", bilder: [item(1, { bild: BROT })] })
      await logIn(page, site)
      await openPage(page, "Album")
      const list = page.getByRole("group", { name: "Bilder", exact: true })
      await expect(list.getByRole("button", { name: "Zu „Bilder“ hinzufügen" })).toHaveCount(0)
      await list.getByLabel("Fotos hochladen").setInputFiles([await site.photo("Lauf.jpg", 900, 600), await site.photo("Chor.jpg", 600, 900)])
      await expect(list.getByRole("group", { name: /^Eintrag/ })).toHaveCount(3, { timeout: 40_000 })

      await list.getByRole("group", { name: "Eintrag 1" }).getByRole("button", { expanded: false }).click()
      const first = list.getByRole("group", { name: "Eintrag 1" })
      await expect(first.getByLabel("Beschreibung")).toHaveValue("Ein Laib Brot")
      await expect(first).toContainText("Für alle, die das Foto nicht sehen können.")
      await first.getByLabel("Beschreibung").fill("Ein dunkler Laib auf einem Brett")
      await first.getByLabel("Beschreibung").blur()
      await first.scrollIntoViewIfNeeded()
      await shot(page, "galerie", width)

      // The library has these two already, and the list simply takes them.
      await list.getByRole("button", { name: "Aus den Fotos wählen" }).first().click()
      await expect(list.getByRole("searchbox", { name: "Foto suchen" })).toBeFocused()
      await list.getByRole("checkbox", { name: "Chor" }).check()
      await list.getByRole("button", { name: "1 Foto einfügen" }).click()
      await expect(list.getByRole("group", { name: /^Eintrag/ })).toHaveCount(4)
      // The two that are new here say nothing yet, which stands at the end of the form and holds nobody up.
      await page.getByRole("button", { name: "2 Fotos beschreiben" }).scrollIntoViewIfNeeded()
      await shot(page, "ohne-beschreibung", width)
      await page.getByRole("button", { name: "2 Fotos beschreiben" }).click()
      await list.getByRole("group", { name: "Eintrag 2" }).getByLabel("Beschreibung").fill("Kinder beim Lauf")
      await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("Gespeichert")
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("Die Seite ist online.")
      await expect(page.getByText("Wenn du Zeit hast: 1 Foto beschreiben, für alle, die es nicht sehen können.")).toBeVisible()
      await shot(page, "ohne-beschreibung-online", width)
      expect(await fields(site, `media/${BROT}/media.json`)).toMatchObject({ alt: "Ein dunkler Laib auf einem Brett" })
    })

    test("choosing a target starts with a search: Pages before news, the newest news first with its year", async ({ page, site }) => {
      await withDownloads(site)
      const news = [["alt", "Sommerfest", "2024-06-01"], ["neu", "Sommerfest", "2026-06-01"], ["mitte", "Sommerfest", "2025-06-01"]] as const
      for (const [i, [path, title, datum]] of news.entries()) await writePage(site, path, `pg_01JFQ9NEW0000000000000000${i}`, "bericht", { title, datum })
      await writePage(site, "feste", "pg_01JFQ9FESTE000000000000000", "seite", { title: "Unsere Feste und das Sommerfest" })
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      const field = page.getByRole("group", { name: "Anmeldung", exact: true })
      await field.getByRole("button", { name: /Ziel wählen$/ }).click()
      const search = field.getByRole("combobox", { name: "Wohin soll der Link führen?" })
      await expect(search).toBeFocused()
      await page.keyboard.type("sommerfest")
      await expect(field.getByRole("option")).toHaveText([/Unsere Feste und das Sommerfest/, /SommerfestBericht, 2026/, /SommerfestBericht, 2025/, /SommerfestBericht, 2024/])
      await field.scrollIntoViewIfNeeded()
      await shot(page, "ziel", width)
      await page.keyboard.press("ArrowDown")
      await page.keyboard.press("Enter")
      await expect(field.getByRole("group", { name: "Führt zu" })).toContainText("SommerfestBericht, 2026")

      await field.getByRole("button", { name: "Anderes Ziel wählen" }).click()
      await field.getByRole("button", { name: "Dokumente" }).click()
      await field.getByRole("option", { name: /Preisliste/ }).click()
      await expect(field.getByRole("group", { name: "Führt zu" })).toContainText("Preisliste")

      // An address is a target by itself.
      await field.getByRole("button", { name: "Anderes Ziel wählen" }).click()
      await search.fill("www.brot.de")
      await search.press("Enter")
      await expect(field.getByRole("group", { name: "Führt zu" })).toContainText("https://www.brot.de")
      await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("Gespeichert")
      const pending = await page.evaluate(async (id) => (await fetch(`/panel/api/pages/${id}/change-set`)).json(), KURS)
      expect(JSON.stringify(pending)).toContain('"after":"https://www.brot.de"')
    })
  })
}
