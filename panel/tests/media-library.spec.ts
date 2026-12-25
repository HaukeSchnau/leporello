import { access, readdir, readFile } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, KONTAKT, PASSWORD, type Site, test, unfold } from "./site.ts"

// The media library in the panel. The fixture's photo "Ein Laib Brot" is the Brotbackkurs's image
// and the Titelbild of "Über die Backstube"; its "Preisliste" PDF is on no Page. A file opens like a
// Page: its metadata, a new version and deleting it are an editing Change set, published with
// Veröffentlichen and taken back with Rückgängig. With LEPORELLO_SHOTS set to a folder, each run
// saves screenshots there.

const BROT = "md_01JFQB00000000000000000000"
const FIXTURE_MEDIA = [BROT, "md_01JFQD00000000000000000000"]

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
}

const library = (page: Page) => page.getByRole("region", { name: "Mediathek" })
const fileView = (page: Page) => page.getByRole("region", { name: "Datei" })
const formular = (page: Page) => page.getByRole("region", { name: "Formular" })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const saved = (page: Page) => expect(status(page)).toContainText("Gespeichert")

const openLibrary = async (page: Page) => {
  // On a phone the rail hides while something is open; the start screen shows it again.
  await page.getByRole("link", { name: "Leporello" }).click()
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: "Mediathek" }).click()
  await expect(library(page)).toBeVisible()
}

const openFile = async (page: Page, name: string) => {
  await openLibrary(page)
  await library(page).getByRole("link", { name: new RegExp(`^${name}`) }).click()
  await expect(fileView(page).getByRole("heading", { level: 1 })).toBeVisible()
}

const openPage = async (page: Page, title: string) => {
  await page.getByRole("link", { name: "Leporello" }).click()
  await unfold(page)
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: title }).click()
  await expect(formular(page)).toBeVisible()
}

const publish = async (page: Page, outcome: string) => {
  await saved(page)
  await page.getByRole("button", { name: "Veröffentlichen" }).click()
  await expect(status(page)).toContainText(outcome)
}

interface MediaRecord {
  readonly file: { readonly name: string }
  readonly fields: Readonly<Record<string, string | null>>
  readonly translations?: Readonly<Record<string, Readonly<Record<string, { readonly value: string }>>>>
}
const record = async (site: Site, id: string): Promise<MediaRecord> => JSON.parse(await site.read(`media/${id}/media.json`))
const exists = (path: string) => access(path).then(() => true, () => false)
const uploaded = async (site: Site) => (await readdir(join(site.root, "media"))).filter((name) => name.startsWith("md_") && !FIXTURE_MEDIA.includes(name))

const shot = async (page: Page, name: string, width: number) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots !== undefined) await page.screenshot({ path: `${shots}/${name}-${width}.png`, fullPage: true })
}

/** The Brotbackkurs's image Field requires alt text, as a Site's Schema can say with `requireAlt()`. Call it logged in. */
const requireAltOnTheKurs = async (page: Page, site: Site) => {
  const schema = "releases/test/site/schema.php"
  const php = await site.read(schema)
  await site.write(schema, php.replace("Image::make('bild', 'Bild')->required(),\n            Link::make('anmeldung'", "Image::make('bild', 'Bild')->required()->requireAlt(),\n            Link::make('anmeldung'"))
  // PHP's opcache looks at a changed file again only every few seconds.
  await expect.poll(async () => (await page.request.get(`${site.url}/panel/api/schema`)).text()).toContain('"requireAlt":true')
  // The panel reads the Schema once, as a new release brings it.
  await page.reload()
  await expect(page.getByRole("navigation", { name: "Seiten" })).toBeVisible()
}

/** A one-page PDF whose text is `text`, as a word processor writes it. */
const textPdf = (text: string) => {
  const stream = `BT /F1 12 Tf 72 720 Td (${text}) Tj ET`
  const objects = [
    "<< /Type /Catalog /Pages 2 0 R >>",
    "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
    "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>",
    `<< /Length ${stream.length} >>\nstream\n${stream}\nendstream`,
    "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
  ]
  let pdf = "%PDF-1.4\n"
  const offsets = objects.map((object, i) => {
    const at = pdf.length
    pdf += `${i + 1} 0 obj\n${object}\nendobj\n`
    return at
  })
  const xref = pdf.length
  pdf += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n${offsets.map((at) => `${String(at).padStart(10, "0")} 00000 n \n`).join("")}`
  pdf += `trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`
  return Buffer.from(pdf, "latin1")
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("the library lists every file with the Pages that use it", async ({ page, site }) => {
      await logIn(page, site)
      await openLibrary(page)

      const files = library(page).getByRole("list", { name: "Dateien" }).getByRole("link")
      await expect(files).toHaveCount(2)
      await expect(files.filter({ hasText: "Ein Laib Brot" })).toContainText("Auf: Über die Backstube, Brotbackkurs")
      await expect(files.filter({ hasText: "Preisliste" })).toContainText("Auf keiner Seite")
      // The thumbnail is the photo itself, as the webspace serves it.
      await expect.poll(() => files.filter({ hasText: "Ein Laib Brot" }).locator("img").evaluate((img: HTMLImageElement) => img.naturalWidth)).toBe(12)
      await shot(page, "library", width)

      await files.filter({ hasText: "Ein Laib Brot" }).click()
      const uses = fileView(page).getByRole("list", { name: "Verwendet auf" })
      await expect(uses.getByRole("link")).toHaveText(["Über die Backstube", "Brotbackkurs"])
      await uses.getByRole("link", { name: "Brotbackkurs" }).click()
      await expect(formular(page).getByRole("heading", { name: "Brotbackkurs" })).toBeVisible()
    })

    test("metadata is edited in German and English through a Change set, and the alt text a Page requires is enforced", async ({ page, site }) => {
      await logIn(page, site)
      await requireAltOnTheKurs(page, site)
      await openFile(page, "Ein Laib Brot")

      const german = formular(page).getByRole("group", { name: "Deutsch" })
      const english = formular(page).getByRole("group", { name: "Englisch" })
      await german.getByLabel("Beschreibung (Pflichtfeld)").fill("Ein Laib Roggenbrot")
      await german.getByLabel("Foto oder Grafik von").fill("Foto: Backstube Möwe")
      await english.getByLabel("Beschreibung (Englisch)").fill("A loaf of rye bread")
      await expect(status(page)).toContainText("3 Änderungen, nicht veröffentlicht")
      await saved(page)
      expect((await record(site, BROT)).fields.alt).toBe("Ein Laib Brot")
      await shot(page, "metadata", width)

      await publish(page, "Veröffentlicht. Die Datei ist so online.")
      const live = await record(site, BROT)
      expect(live.fields).toMatchObject({ alt: "Ein Laib Roggenbrot", credit: "Foto: Backstube Möwe" })
      expect(live.translations?.en?.alt?.value).toBe("A loaf of rye bread")
      expect(await (await fetch(`${site.url}/backstube/`)).text()).toContain('alt="Ein Laib Roggenbrot"')

      // The Brotbackkurs requires alt text, so the file can't lose it.
      await german.getByLabel("Beschreibung (Pflichtfeld)").fill("")
      await expect(german.getByRole("alert")).toBeVisible()
      await expect(page.getByRole("button", { name: "Veröffentlichen" })).toBeDisabled()
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(german.getByLabel("Beschreibung (Pflichtfeld)")).toHaveValue("Ein Laib Roggenbrot")
    })

    test("deleting a used file is blocked with its Pages, and deleting a Page offers the files only it used", async ({ page, site }) => {
      await logIn(page, site)
      await openFile(page, "Ein Laib Brot")
      await fileView(page).getByRole("button", { name: "Datei löschen" }).click()
      await expect(fileView(page).getByRole("alert")).toHaveText("! Diese Datei wird noch verwendet auf: Über die Backstube, Brotbackkurs. Nimm sie dort zuerst heraus, dann kannst du sie löschen.")
      await expect(status(page)).toContainText("Alles ist veröffentlicht")
      await shot(page, "delete-blocked", width)

      // The Brotbackkurs gets a photo of its own, which no other Page uses.
      await openPage(page, "Brotbackkurs")
      const bild = formular(page).getByRole("group", { name: "Bild (Pflichtfeld)" })
      await bild.getByLabel("Bild hochladen").setInputFiles(await site.photo("Kursbild.jpg", 1200, 800))
      await expect(bild).toContainText("Kursbild")
      await publish(page, "Veröffentlicht. Die Seite ist online.")
      const [id] = await uploaded(site)

      await formular(page).getByRole("button", { name: "Seite löschen" }).click()
      const offer = formular(page).getByRole("group", { name: "Diese Dateien verwendet nur diese Seite. Sollen sie mit gelöscht werden?" })
      await expect(offer.getByRole("checkbox")).toHaveCount(1)
      await offer.getByRole("checkbox", { name: "Kursbild" }).check()
      await expect(status(page)).toContainText("Wird beim Veröffentlichen gelöscht")
      await shot(page, "delete-page-offer", width)
      await saved(page)
      await page.getByRole("button", { name: "Veröffentlichen" }).click()
      await expect(page.getByRole("status").filter({ hasText: "Die Seite ist gelöscht." })).toBeVisible()
      expect(await exists(join(site.root, "content/termine/brotbackkurs/page.json"))).toBe(false)
      expect(await exists(join(site.root, `media/${id}/media.json`))).toBe(false)
      expect(await exists(join(site.root, `media/${BROT}/media.json`))).toBe(true)

      // Rückgängig brings the Page and its photo back together.
      await page.getByRole("button", { name: "Löschen rückgängig machen" }).click()
      await expect(page.getByRole("status").filter({ hasText: "Rückgängig gemacht. Die Seite ist wieder da." })).toBeVisible()
      expect(await exists(join(site.root, "content/termine/brotbackkurs/page.json"))).toBe(true)
      expect(await exists(join(site.root, `media/${id}/media.json`))).toBe(true)
    })

    test("replacing an image and restoring the previous version", async ({ page, site }) => {
      await logIn(page, site)
      await openFile(page, "Ein Laib Brot")
      const before = (await record(site, BROT)).file.name

      await fileView(page).getByLabel("Neue Fassung hochladen").setInputFiles(await site.photo("Brot neu.jpg", 1600, 1200))
      await expect(fileView(page)).toContainText("Diese Fassung ist online, sobald du veröffentlichst.")
      await expect(fileView(page).getByRole("heading", { level: 1 })).toBeVisible()
      await shot(page, "replace", width)
      expect((await record(site, BROT)).file.name).toBe(before)
      await publish(page, "Veröffentlicht. Die Datei ist so online.")
      const replaced = (await record(site, BROT)).file.name
      expect(replaced).not.toBe(before)
      expect(await (await fetch(`${site.url}/backstube/`)).text()).toContain(`/media/${BROT}/${replaced.slice(0, 16)}-480`)

      const versions = fileView(page).getByRole("radiogroup", { name: "Fassungen" })
      await expect(versions.getByRole("radio")).toHaveCount(2)
      await versions.getByRole("radio", { name: /^Andere Fassung/ }).check()
      await expect(status(page)).toContainText("1 Änderung, nicht veröffentlicht")
      await publish(page, "Veröffentlicht. Die Datei ist so online.")
      expect((await record(site, BROT)).file.name).toBe(before)
      expect(await (await fetch(`${site.url}/backstube/`)).text()).toContain(`/media/${BROT}/${before}`)
    })
  })
}

test("a file that loads slowly does not replace the Page opened after it", async ({ page, site }) => {
  await logIn(page, site)
  const [asked, held] = [Promise.withResolvers<void>(), Promise.withResolvers<void>()]
  await page.route(`**/panel/api/media/${BROT}`, async (route) => {
    asked.resolve()
    await held.promise
    await route.continue()
  })
  await openLibrary(page)
  await library(page).getByRole("link", { name: /^Ein Laib Brot/ }).click()
  await asked.promise
  await openPage(page, "Kontakt")
  const answered = page.waitForResponse((response) => response.url().endsWith(`/panel/api/media/${BROT}`))
  held.resolve()
  await (await answered).finished()

  const titel = formular(page).getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })
  await titel.fill("Schreib uns")
  const saving = page.waitForRequest((request) => request.method() === "PUT")
  await titel.blur()
  expect((await saving).url()).toContain(`/pages/${KONTAKT}/`)
})

test("a new version that arrives after the person opened another file stays out of that file's draft", async ({ page, site }) => {
  await logIn(page, site)
  await openFile(page, "Ein Laib Brot")
  const [asked, held] = [Promise.withResolvers<void>(), Promise.withResolvers<void>()]
  await page.route(`**/panel/api/media/${BROT}/file`, async (route) => {
    asked.resolve()
    await held.promise
    await route.continue()
  })
  await fileView(page).getByLabel("Neue Fassung hochladen").setInputFiles(await site.photo("Brot neu.jpg", 1600, 1200))
  await asked.promise
  await openFile(page, "Preisliste")
  held.resolve()

  await expect(page.getByText("Die neue Fassung ist nicht übernommen, weil du die Datei vorher verlassen hast.")).toBeVisible()
  await expect(status(page)).toContainText("Alles ist veröffentlicht")
})

test("a PDF uploaded to the library has its text read, and one that can't be read is still added with a note", async ({ page, site }) => {
  const fixtures = join(import.meta.dirname, "../../tests/fixtures")
  await logIn(page, site)
  await openLibrary(page)
  await library(page).getByLabel("Dateien hochladen").setInputFiles({ name: "Preise 2027.pdf", mimeType: "application/pdf", buffer: textPdf("Roggenmischbrot 4,80 EUR") })
  await expect(fileView(page).getByRole("heading", { name: "Preise 2027" })).toBeVisible()
  const [id] = await uploaded(site)
  const pdf = (await record(site, id ?? "")).file.name
  expect(await site.read(`media/${id}/${pdf.slice(0, 16)}.txt`)).toBe("Roggenmischbrot 4,80 EUR\n")

  // The parser can't read this one: the file is in the library all the same, and the panel says what that means.
  await openLibrary(page)
  // With one byte more, since the fixture's library has the flyer as it is.
  const flyer = Buffer.concat([await readFile(join(fixtures, "media/flyer.pdf")), Buffer.from("\n")])
  await library(page).getByLabel("Dateien hochladen").setInputFiles({ name: "flyer.pdf", mimeType: "application/pdf", buffer: flyer })
  await expect(fileView(page).getByRole("heading", { name: "flyer" })).toBeVisible()
  await expect(page.getByRole("status").filter({ hasText: "Den Text dieser PDF konnte Leporello nicht lesen." })).toBeVisible()
  expect(await uploaded(site)).toHaveLength(2)
})
