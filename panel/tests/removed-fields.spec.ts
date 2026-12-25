import { readdir } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { ABLAUF, EMAIL, expect, KONTAKT, KURS, PASSWORD, type Site, test } from "./site.ts"

// An update of the Site removes a Field, a Section type or a list's sub-field that a draft on the server, or
// the live Page, still holds. Nobody is locked out of the Page by it: what was typed there shows to copy, and
// everything else is saved and goes online. With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const BACKSTUBE = "pg_01JFQ9ABSCHN1TTE0000000000"
const HERO = "se_01JFQA0HER0000000000000000"
const SCHEMA = "releases/test/site/schema.php"
const RAUM = "            Text::make('raum', 'Raum')->translatable(false),\n"

const logIn = async (page: Page, site: Site, id: string) => {
  await page.goto(`${site.url}/panel/#/seiten/${id}`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden", exact: true }).click()
  await site.secondFactor(page)
  await expect(page.getByRole("region", { name: "Formular" })).toBeVisible()
}

const formular = (page: Page) => page.getByRole("region", { name: "Formular" })
const field = (page: Page, name: string) => formular(page).getByRole("textbox", { name, exact: true })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const gone = (page: Page) => page.getByRole("region", { name: /gibt es nicht mehr/ })
const publish = async (page: Page) => {
  await expect(status(page).locator("small")).toHaveText(/^Gespeichert/)
  await page.getByRole("button", { name: "Veröffentlichen" }).click()
  await expect(status(page)).toContainText("Veröffentlicht.")
}

/** The person's draft of a record as the server holds it, saved as a tab from before the update saves it. */
const save = (page: Page, record: string, changes: ReadonlyArray<{ readonly page?: string; readonly field: string; readonly lang?: string; readonly before: unknown; readonly after: unknown }>) =>
  page.evaluate(
    async ([id, all]) => {
      const { csrf }: { csrf: string } = await (await fetch("/panel/api/session")).json()
      const response = await fetch(`/panel/api/${id.startsWith("md_") ? "media" : "pages"}/${id}/change-set`, {
        method: "PUT",
        headers: { "Content-Type": "application/json", "X-Leporello-Csrf": csrf },
        body: JSON.stringify({ changeSet: null, rev: 0, changes: all }),
      })
      if (!response.ok) throw new Error(`The draft was refused with ${response.status}: ${await response.text()}`)
    },
    [record, changes] as const,
  )

/** The update: each piece of the Schema gives way to another, and the panel opens again on it. */
const update = async (page: Page, site: Site, pieces: Readonly<Record<string, string>>) => {
  const before = await (await page.request.get(`${site.url}/panel/api/schema`)).text()
  let php = await site.read(SCHEMA)
  for (const [piece, instead] of Object.entries(pieces)) {
    expect(php, piece).toContain(piece)
    php = php.replace(piece, instead)
  }
  await site.write(SCHEMA, php)
  // PHP's opcache looks at a changed file again only every few seconds.
  await expect.poll(async () => (await page.request.get(`${site.url}/panel/api/schema`)).text()).not.toBe(before)
  await page.reload()
}

const live = async (site: Site, path: string) => JSON.parse(await site.read(`content/${path}/page.json`)).fields
const pending = async (site: Site) => {
  const files = (await readdir(join(site.root, "content/.changes/pending"))).filter((name) => name.endsWith(".json"))
  return Promise.all(files.map(async (name) => JSON.parse(await site.read(`content/.changes/pending/${name}`))))
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    const shot = async (page: Page, name: string) => {
      const shots = process.env.LEPORELLO_SHOTS
      for (const colorScheme of shots === undefined ? [] : (["light", "dark"] as const)) {
        await page.emulateMedia({ colorScheme, reducedMotion: "reduce" })
        await page.screenshot({ path: `${shots}/${name}-${width}-${colorScheme}.png`, animations: "disabled" })
      }
      expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), "horizontal overflow in px").toBeLessThanOrEqual(0)
    }

    test("a draft goes on without a Field that is gone, and shows what was typed there until the person dismisses it", async ({ page, site }) => {
      await logIn(page, site, KURS)
      await field(page, "Raum").fill("Hafenspeicher, zweiter Stock")
      await field(page, "Titel (Pflichtfeld)").fill("Kurs am Hafen")
      await expect(status(page)).toContainText("2 Änderungen")
      await expect(status(page).locator("small")).toHaveText(/^Gespeichert/)

      await update(page, site, { [RAUM]: "" })

      await expect(gone(page)).toContainText("Hafenspeicher, zweiter Stock")
      await expect(field(page, "Titel (Pflichtfeld)")).toHaveValue("Kurs am Hafen")
      await expect(status(page)).toContainText("1 Änderung, nicht veröffentlicht")
      await shot(page, "entwurf-feld-weg")
      await field(page, "Untertitel").fill("Mit Blick aufs Wasser")
      await publish(page)
      expect(await live(site, "termine/brotbackkurs")).toMatchObject({ title: "Kurs am Hafen", untertitel: "Mit Blick aufs Wasser", raum: "Backstube" })
      expect(await pending(site)).toEqual([])

      await page.reload()
      await expect(gone(page), "Undecided, it is still there the next time.").toContainText("Hafenspeicher, zweiter Stock")
      await gone(page).getByRole("button", { name: "Brauche ich nicht mehr" }).click()
      await page.reload()
      await expect(field(page, "Titel (Pflichtfeld)")).toHaveValue("Kurs am Hafen")
      await expect(gone(page)).toHaveCount(0)
    })

    test("a scheduled change and a Proposal say which Field keeps them from going online", async ({ page, site }) => {
      await site.assistant("propose_change", { note: "Neuer Raum", changes: [{ op: "set", page: KURS, field: "raum", value: "Mühle" }] })
      await logIn(page, site, KURS)
      await field(page, "Raum").fill("Hafenspeicher")
      await field(page, "Titel (Pflichtfeld)").fill("Kurs am Hafen")
      await expect(status(page).locator("small")).toHaveText(/^Gespeichert/)
      await page.getByRole("button", { name: "Einplanen" }).click()
      await page.getByLabel("Online ab").fill("2099-12-20T08:00")
      await page.getByRole("region", { name: "Einplanen" }).getByRole("button", { name: "Einplanen" }).click()
      await expect(page.getByRole("region", { name: "Auf dieser Seite geplant" })).toBeVisible()

      await update(page, site, { [RAUM]: "" })
      await page.goto(`${site.url}/panel/#/geplant`)

      const list = page.getByRole("region", { name: "Geplante Änderungen" })
      await expect(list).toContainText("Soll am 20.12.2099, 08:00 Uhr online gehen. Das geht so nicht: „raum“ gibt es auf der Website nicht mehr.")
      await shot(page, "geplant-feld-weg")
      await list.getByRole("button", { name: "Zurück in den Entwurf" }).click()
      await expect(gone(page)).toContainText("Hafenspeicher")
      await publish(page)
      expect((await live(site, "termine/brotbackkurs")).title).toBe("Kurs am Hafen")

      if (width < 900) await page.getByRole("link", { name: "Leporello" }).click()
      await page.getByRole("link", { name: /Neuer Raum/ }).click()
      await expect(page.getByRole("region", { name: "Vorschlag", exact: true })).toContainText("„raum“ gibt es auf der Website nicht mehr. So kann der Vorschlag nicht online gehen")
      await shot(page, "vorschlag-feld-weg")
    })
  })
}

test("a list goes on without a sub-field that is gone, in a draft and later", async ({ page, site }) => {
  await logIn(page, site, KURS)
  const before = (await live(site, "termine/brotbackkurs")).ablauf
  const after = [
    { id: ABLAUF[0], fields: { zeit: "10:00", schritt: "Sauerteig kneten" } },
    { id: ABLAUF[1], fields: { zeit: "13:00", schritt: "Brote formen" } },
  ]
  await save(page, KURS, [{ field: "ablauf", before, after }])

  await update(page, site, { ", Text::make('schritt', 'Schritt')->required()": "" })

  await expect(gone(page)).toContainText("Sauerteig kneten")
  await expect(gone(page), "Only what was typed since.").not.toContainText("Brote formen")
  await publish(page)
  expect((await live(site, "termine/brotbackkurs")).ablauf).toEqual([before[0], { id: ABLAUF[1], fields: { zeit: "13:00", schritt: "Brote formen" } }])

  await formular(page).getByRole("group", { name: "Ablauf" }).getByRole("textbox", { name: /Uhrzeit/ }).first().fill("09:30")
  await publish(page)
  expect((await live(site, "termine/brotbackkurs")).ablauf[0].fields.zeit).toBe("09:30")
})

test("a Page with a Section whose type is gone is edited and published as ever", async ({ page, site }) => {
  await logIn(page, site, BACKSTUBE)
  const added = { id: "se_01JFQZNEW00000000000000000", type: "hero", variant: "geteilt", tone: "dunkel", fields: { titel: "Kuchen vom Deich", bild: null } }
  await save(page, BACKSTUBE, [
    { field: `inhalt/${HERO}/titel`, before: "Brot vom Hafen", after: "Kuchen vom Hafen" },
    { field: `inhalt/${added.id}`, before: null, after: added },
  ])

  await update(page, site, { "allow('hero', 'oeffnungszeiten', 'text')": "allow('oeffnungszeiten', 'text')", "SectionType::make('hero'": "SectionType::make('banner'" })

  await expect(gone(page)).toContainText("Kuchen vom Hafen")
  await expect(gone(page)).toContainText("Kuchen vom Deich")
  await expect(status(page)).toContainText("Alles ist veröffentlicht")
  await expect.poll(() => pending(site)).toEqual([])
  await field(page, "Titel (Pflichtfeld)").fill("Die Backstube")
  await page.getByRole("button", { name: /^Abschnitt 2:/ }).first().click()
  await field(page, "Überschrift").fill("Geöffnet")
  await expect(status(page)).toContainText("2 Änderungen")
  await publish(page)
  const fields = await live(site, "backstube")
  expect([fields.title, fields.inhalt[0].fields.titel, fields.inhalt[1].fields.titel]).toEqual(["Die Backstube", "Brot vom Hafen", "Geöffnet"])

  // The Section itself can go.
  await page.getByRole("button", { name: "Abschnitt 1 entfernen" }).click()
  await publish(page)
  expect((await live(site, "backstube")).inhalt).toHaveLength(2)
})

test("a photo's description shows to copy when the Field that showed the photo is gone", async ({ page, site }) => {
  await logIn(page, site, KURS)
  const file = "md_01JFQB00000000000000000000"
  const { bild } = await live(site, "termine/brotbackkurs")
  const alt = JSON.parse(await site.read(`media/${file}/media.json`)).fields.alt
  await save(page, KURS, [
    { field: "raum", before: "Backstube", after: "Hafenspeicher" },
    { page: file, field: "alt", before: alt, after: "Der Laib im Hafenspeicher" },
  ])
  expect(bild).toBe(file)

  await update(page, site, { [RAUM]: "", "            Image::make('bild', 'Bild')->required(),\n": "" })

  await expect(gone(page).getByRole("group", { name: "Beschreibung des Bildes" })).toContainText("Der Laib im Hafenspeicher")
  await field(page, "Untertitel").fill("Mit Blick aufs Wasser")
  await publish(page)
})

test("a new Page that was never online goes on without the Field", async ({ page, site }) => {
  await logIn(page, site, KONTAKT)
  const id = await page.evaluate(async (): Promise<string> => {
    const { csrf } = await (await fetch("/panel/api/session")).json()
    const body = JSON.stringify({ template: "termin", path: "termine/ostern", fields: { title: "Osterbacken", raum: "Hafenspeicher", start: "2027-03-27T10:00", bild: "md_01JFQB00000000000000000000" } })
    return (await (await fetch("/panel/api/pages", { method: "POST", headers: { "Content-Type": "application/json", "X-Leporello-Csrf": csrf }, body })).json()).id
  })

  await update(page, site, { [RAUM]: "" })
  await page.goto(`${site.url}/panel/#/seiten/${id}`)

  await expect(gone(page)).toContainText("Hafenspeicher")
  await publish(page)
  expect(await live(site, "termine/ostern")).not.toHaveProperty("raum")
})

test("a draft goes on without a language that is gone, on a Page and on a file", async ({ page, site }) => {
  await logIn(page, site, KURS)
  await save(page, KURS, [
    { field: "title", before: "Brotbackkurs", after: "Kurs am Hafen" },
    { field: "title", lang: "en", before: null, after: { value: "Course at the harbour" } },
  ])
  const file = "md_01JFQB00000000000000000000"
  const { fields, translations } = JSON.parse(await site.read(`media/${file}/media.json`))
  await save(page, file, [
    { field: "caption", before: fields.caption, after: "Frisch aus dem Ofen" },
    { field: "caption", lang: "en", before: translations?.en?.caption ?? null, after: { value: "Fresh from the oven" } },
  ])

  await update(page, site, { "->languages('de', 'en')": "->languages('de')" })

  await expect(gone(page)).toContainText("Course at the harbour")
  await publish(page)
  expect((await live(site, "termine/brotbackkurs")).title).toBe("Kurs am Hafen")

  await page.goto(`${site.url}/panel/#/medien/${file}`)
  await expect(gone(page)).toContainText("Fresh from the oven")
  await publish(page)
  expect(JSON.parse(await site.read(`media/${file}/media.json`)).fields.caption).toBe("Frisch aus dem Ofen")
})

test.describe("on the starter", () => {
  test.use({ fixture: "starter" })

  test("the Site Fields go on without one that is gone", async ({ page, site }) => {
    await logIn(page, site, "pg_0000000000000000000000S1TE")
    await field(page, "Telefon").fill("+49 40 123456")
    await field(page, "Adresse").fill("Am Deich 1")
    await expect(status(page).locator("small")).toHaveText(/^Gespeichert/)

    await update(page, site, { "        Tel::make('telefon', 'Telefon'),\n        Text::make('adresse'": "        Text::make('adresse'" })

    await expect(gone(page)).toContainText("+49 40 123456")
    await publish(page)
    expect((await live(site, "site")).adresse).toBe("Am Deich 1")
  })
})
