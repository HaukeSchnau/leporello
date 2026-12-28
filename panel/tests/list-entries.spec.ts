import { execFile } from "node:child_process"
import { mkdir } from "node:fs/promises"
import { join, resolve } from "node:path"
import { promisify } from "node:util"
import type { Locator, Page } from "@playwright/test"
import { EMAIL, expect, openPage, PASSWORD, type Site, test } from "./site.ts"

// Lists that say what they hold: one word for an entry, a list of lines typed like one in a letter, a new entry in
// front of the person, photos described where they stand, and an entry that moves to another group. With
// LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const run = promisify(execFile)
const leporello = resolve(import.meta.dirname, "../../bin/leporello")
const PHOTO = "md_01JFQB00000000000000000000"
const TEAM = "pg_01JFQATEAM0000000000000000"

const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const list = (page: Page, name: string) => card(page).getByRole("group", { name, exact: true })
/** What stands in place of an entry that left the list. */
const gone = (within: Locator) => within.locator(".li-gone")
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const canvas = (page: Page) => page.frameLocator('iframe[title="Vorschau der Seite"]')
const item = (n: number, fields: Record<string, unknown>) => ({ id: `it_01JFQATEAM${String(n).padStart(16, "0")}`, fields })

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
}

const publish = async (page: Page) => {
  await expect(status(page)).toContainText("Gespeichert")
  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(status(page)).toContainText("online")
}

/** Changes the Schema as a new release brings it. */
const release = async (site: Site, before: string, after: string) => {
  const schema = "releases/test/site/schema.php"
  const php = await site.read(schema)
  expect(php.split(before)).toHaveLength(2)
  await site.write(schema, php.replace(before, () => after))
  await run(process.env.PHP ?? "php", [leporello, "build"], { cwd: site.root })
}

const KURS = "content/termine/brotbackkurs/page.json"

/** Adds a list to the Brotbackkurs, with its entries. */
const onKurs = async (site: Site, field: string, values: Record<string, unknown> = {}) => {
  await release(site, "            Link::make('anmeldung'", `            ${field},\n            Link::make('anmeldung'`)
  const page = JSON.parse(await site.read(KURS)) as { fields: Record<string, unknown> }
  Object.assign(page.fields, values)
  await site.write(KURS, `${JSON.stringify(page, null, 4)}\n`)
}

const stored = async (site: Site, name: string) => (JSON.parse(await site.read(KURS)) as { fields: Record<string, ReadonlyArray<{ id: string; fields: Record<string, unknown> }> | null> }).fields[name]

const people = "Items::make('leute', 'Leute')->entry('Person')->fields(Text::make('name', 'Name')->required(), Text::make('aufgabe', 'Aufgabe')->translatable(), Tel::make('telefon', 'Telefon'))"

/** A team in two groups. */
const team = async (site: Site, translations: Record<string, unknown> = {}) => {
  const seite = "        Template::make('seite', 'Seite')->fields("
  await release(site, seite, `        Template::make('team', 'Team')->fields(Text::make('title', 'Titel')->required()->translatable(), Items::make('gruppen', 'Gruppen')->entry('Gruppe')->fields(Text::make('name', 'Name')->required(), ${people})),\n${seite}`)
  await site.write("releases/test/site/templates/team.php", `<?php /** @var \\Site\\TeamPage $page */ ?><h1><?= $page->title ?></h1><?php foreach ($page->gruppen as $gruppe): ?><h2><?= $gruppe->name ?></h2><ul><?php foreach ($gruppe->leute as $person): ?><li><?= $person->name ?>, <?= $person->aufgabe ?></li><?php endforeach ?></ul><?php endforeach ?>`)
  await mkdir(join(site.root, "content/team"))
  const gruppen = [
    item(1, { name: "Backstube", leute: [item(2, { name: "Ines", aufgabe: "Sauerteig", telefon: null }), item(3, { name: "Ole", aufgabe: "Kuchen", telefon: null })] }),
    item(4, { name: "Verkauf", leute: [item(5, { name: "Meike", aufgabe: "Theke", telefon: null })] }),
  ]
  await site.write("content/team/page.json", `${JSON.stringify({ format: 2, id: TEAM, template: "team", status: "listed", fields: { title: "Team", gruppen }, ...translations }, null, 4)}\n`)
}

const shot = async (page: Page, name: string) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots === undefined) return
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme })
    await page.waitForTimeout(250)
    await page.screenshot({ path: join(shots, `${name}-${page.viewportSize()?.width}-${colorScheme}.png`) })
  }
  await page.emulateMedia({ colorScheme: null })
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("a list of lines is typed like a list in a letter, and an empty line is never an entry", async ({ page, site, context }) => {
      await context.grantPermissions(["clipboard-read", "clipboard-write"])
      await onKurs(site, "Items::make('tipps', 'Tipps')->fields(Text::make('satz', 'Satz')->required()->maxLength(40))")
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      const tipps = list(page, "Tipps")
      const lines = tipps.getByRole("textbox")
      await expect(lines, "An empty list has a line to write in.").toHaveCount(1)
      await expect(status(page)).toHaveText("Online")

      await lines.first().click()
      await page.keyboard.type("Mehl sieben")
      await page.keyboard.press("Enter")
      await page.keyboard.type("Wasser wiegen")
      await page.keyboard.press("Enter")
      await expect(lines).toHaveCount(3)
      await expect(tipps.getByRole("textbox", { name: "Satz 3" })).toBeFocused()
      await page.keyboard.press("Backspace")
      await expect(lines).toHaveCount(2)
      await expect(lines.last(), "Backspace goes back to the end of the line before.").toBeFocused()
      await page.keyboard.type("!")
      await expect(lines.last()).toHaveValue("Wasser wiegen!")

      // Enter at the start of a line puts one above it, and in the middle cuts it in two.
      await lines.first().focus()
      await page.keyboard.press("Home")
      await page.keyboard.press("Enter")
      await page.evaluate(() => navigator.clipboard.writeText("• Schürze an\r\n• Hände waschen\r\n\r\n"))
      await page.keyboard.press("Control+V")
      await expect(lines).toHaveCount(4)
      for (const [i, text] of ["Schürze an", "Hände waschen", "Mehl sieben", "Wasser wiegen!"].entries()) await expect(lines.nth(i)).toHaveValue(text)
      await expect(lines.nth(1), "The cursor is behind what was pasted.").toBeFocused()
      await page.keyboard.press("ArrowDown")
      await expect(lines.nth(2)).toBeFocused()
      for (let i = 0; i < 4; i++) await page.keyboard.press("ArrowRight")
      await page.keyboard.press("Enter")
      await expect(lines.nth(2)).toHaveValue("Mehl")
      await expect(lines.nth(3)).toHaveValue("sieben")
      await page.keyboard.press("Backspace")
      await expect(lines.nth(2)).toHaveValue("Mehl sieben")
      await expect(lines).toHaveCount(4)
      await shot(page, "zeilen")

      await tipps.getByRole("button", { name: "Satz hinzufügen" }).click()
      await expect(lines).toHaveCount(5)
      await expect(lines.last()).toBeFocused()
      await card(page).getByRole("textbox", { name: "Titel (Pflichtfeld)" }).focus()
      await expect(lines, "A line nobody wrote in goes when one leaves it.").toHaveCount(4)
      await expect(card(page).getByRole("alert")).toHaveCount(0)
      await publish(page)
      expect((await stored(site, "tipps"))?.map(({ fields }) => fields.satz)).toEqual(["Schürze an", "Hände waschen", "Mehl sieben", "Wasser wiegen!"])

      // Emptying the last line and leaving it removes the entry, and a line that is too long says so at itself.
      await lines.last().fill("")
      await lines.last().blur()
      await expect(lines).toHaveCount(3)
      await lines.first().fill("Eine Schürze, die lang genug ist und hinten gebunden wird")
      await expect(tipps.getByRole("alert")).toContainText("Höchstens 40 Zeichen")
      await lines.first().fill("Schürze an")
      await tipps.getByRole("button", { name: "Satz 2 entfernen" }).click()
      await expect(gone(tipps)).toContainText("Satz „Hände waschen“ entfernt.")
      await publish(page)
      expect((await stored(site, "tipps"))?.map(({ fields }) => fields.satz)).toEqual(["Schürze an", "Mehl sieben"])
      expect(await site.check()).toEqual([])
    })

    test("a list calls its entries by the Schema's word, and one that was removed comes back from where it stood", async ({ page, site }) => {
      await team(site)
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/${TEAM}`)
      const groups = list(page, "Gruppen")
      await expect(groups.getByRole("button", { name: /hinzufügen/ })).toHaveText(["Gruppe hinzufügen"])
      await groups.getByRole("button", { name: "+ Person zu „Leute“ in „Verkauf“" }).click()
      const leute = list(page, "Leute")
      await expect(leute.locator(".li-name")).toHaveText(["Meike", "Person 2"])
      await expect(leute.getByLabel("Name (Pflichtfeld)")).toBeFocused()
      await expect(leute.getByRole("button", { name: /hinzufügen/ })).toHaveText(["Person hinzufügen"])
      await expect(card(page).getByRole("alert")).toHaveCount(0)
      await page.keyboard.type("Jorid")
      await shot(page, "person")

      await leute.getByRole("button", { name: "Person 1 entfernen" }).click()
      await expect(gone(leute)).toContainText("Person „Meike“ entfernt.")
      await expect(leute.locator(".lst-items > li").first(), "The message stands where the entry stood.").toContainText("entfernt")
      await expect(leute.getByRole("button", { name: "Rückgängig" })).toBeFocused()
      await shot(page, "person-entfernt")
      await page.keyboard.press("Enter")
      await expect(leute.locator(".li-name")).toHaveText(["Meike", "Jorid"])
      await expect(gone(leute)).toHaveCount(0)

      await leute.getByRole("button", { name: "Person 1 entfernen" }).click()
      await leute.getByRole("button", { name: "Jorid", exact: true }).click()
      await leute.getByLabel("Aufgabe").fill("Theke")
      await expect(gone(leute), "Rückgängig would take back something else by now.").toHaveCount(0)
      await publish(page)
    })

    test("a person moves to another group with one press each way, and takes the Translations along", async ({ page, site }) => {
      const [group, ines] = [item(1, {}).id, item(2, {}).id]
      await team(site, { translations: { en: { [`gruppen/${group}/leute/${ines}/aufgabe`]: { value: "Sourdough", source: "0123456789abcdef" } } } })
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/${TEAM}`)
      await list(page, "Gruppen").getByRole("button", { name: "Backstube", exact: true }).click()
      const leute = list(page, "Leute")
      await leute.getByRole("button", { name: "Ines", exact: true }).click()
      await leute.getByRole("button", { name: "Verschieben", exact: true }).click()
      await expect(page.getByRole("menuitem")).toHaveText(["Verkauf"])
      await shot(page, "verschieben")
      await page.keyboard.press("Enter")
      await expect(gone(leute)).toContainText("Person „Ines“ ist jetzt in „Verkauf“.")
      await expect(leute.locator(".li-name")).toHaveText(["Ole"])
      await expect(canvas(page).locator("ul").last()).toContainText("Ines, Sauerteig")
      await leute.getByRole("button", { name: "Rückgängig" }).click()
      await expect(leute.locator(".li-name")).toHaveText(["Ines", "Ole"])
      await page.keyboard.press("Control+Shift+Z")
      await expect(leute.locator(".li-name")).toHaveText(["Ole"])
      await publish(page)
      const page_ = JSON.parse(await site.read("content/team/page.json")) as { fields: { gruppen: ReadonlyArray<{ fields: { leute: ReadonlyArray<{ fields: { name: string } }> } }> }; translations: { en: Record<string, unknown> } }
      expect(page_.fields.gruppen.map(({ fields }) => fields.leute.map((person) => person.fields.name))).toEqual([["Ole"], ["Meike", "Ines"]])
      expect(page_.translations.en).toEqual({ [`gruppen/${item(4, {}).id}/leute/${ines}/aufgabe`]: { value: "Sourdough", source: expect.any(String) } })
    })

    test("a new logo is in front of the person with the cursor in its name, and only its own two buttons add one", async ({ page, site }) => {
      const logos = Array.from({ length: 8 }, (_, i) => item(i + 1, { name: `Partner ${i + 1}`, logo: PHOTO, ziel: null }))
      await onKurs(site, "Items::make('partner', 'Logos')->entry('Partner')->fields(Text::make('name', 'Name')->required(), Image::make('logo', 'Logo')->required(), Link::make('ziel', 'Website'))", { partner: logos })
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      const partner = list(page, "Logos")
      await expect(partner.locator(".lst-add")).toHaveText("Fotos hinzufügenAus den Fotos wählen")
      await partner.getByLabel("Fotos hinzufügen").setInputFiles(await site.photo("sommer.jpg", 600, 300))
      const name = partner.getByRole("group", { name: "Partner 9" }).getByLabel("Name (Pflichtfeld)")
      await expect(name).toBeFocused()
      await expect(name).toBeInViewport()
      await expect(card(page).getByRole("alert")).toHaveCount(0)
      await expect(partner.locator(".pt-cuts"), "How other places cut photos is no matter of a logo's name.").toHaveCount(0)
      await shot(page, "logo")
      await page.keyboard.type("Buchhandlung Sommer")
      await publish(page)
      expect((await stored(site, "partner"))?.at(-1)?.fields.name).toBe("Buchhandlung Sommer")
    })

    test("a list of links has one button, and says quietly which entry lacks the picture the others have", async ({ page, site }) => {
      const link = (n: number, logo: string | null) => item(n, { titel: `Link ${n}`, hinweis: null, ziel: "https://example.org", logo })
      await onKurs(site, "Items::make('links', 'Links')->entry('Link')->fields(Text::make('titel', 'Name')->required(), Text::make('hinweis', 'Kurzer Hinweis'), Link::make('ziel', 'Führt zu')->required(), Image::make('logo', 'Logo'))", {
        links: [link(1, PHOTO), link(2, PHOTO), link(3, PHOTO), link(4, null)],
      })
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      const links = list(page, "Links")
      await expect(links.locator(".lst-add")).toHaveText("Link hinzufügen")
      await expect(links.locator(".li-t")).toHaveText(["Link 1", "Link 2", "Link 3", "Link 4ohne Foto"])
      await links.getByRole("button", { name: "Link hinzufügen" }).click()
      const added = links.getByRole("group", { name: "Link 5" })
      await expect(added.getByLabel("Name (Pflichtfeld)")).toBeFocused()
      await expect(added.getByRole("group", { name: "Logo" }), "Three of four are not nearly all.").not.toContainText("Fast alle anderen")
      await links.getByRole("button", { name: "Link 5 entfernen" }).click()
      await links.getByRole("button", { name: /^Link 4/, expanded: false }).click()
      await expect(links.getByRole("group", { name: "Link 4" }).getByRole("group", { name: "Logo" })).toContainText("Fast alle anderen haben hier ein Foto.")
      await shot(page, "links")
    })

    test("photos in a list say what they need below themselves, and take it there", async ({ page, site }) => {
      await onKurs(site, "Items::make('bilder', 'Bilder')->fields(Image::make('bild', 'Bild')->required())")
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      const bilder = list(page, "Bilder")
      await bilder.getByLabel("Fotos hinzufügen").setInputFiles([await site.photo("eins.jpg", 900, 600), await site.photo("zwei.jpg", 600, 900)])
      const missing = bilder.getByRole("textbox", { name: "Beschreibung fehlt" })
      await expect(missing).toHaveCount(2)
      await expect(missing.first()).toBeFocused()
      await shot(page, "fotos")
      await page.keyboard.type("Zwei Laibe auf dem Brett")
      await expect(missing).toHaveCount(1)
      await missing.fill("Ein Laib im Ofen")
      await expect(bilder.locator(".li-fs"), "No photo had to be opened.").toHaveCount(0)
      await publish(page)
      const files = (await stored(site, "bilder"))?.map(({ fields }) => String(fields.bild)) ?? []
      const texts = await Promise.all(files.map(async (id) => (JSON.parse(await site.read(`media/${id}/media.json`)) as { fields: { alt: string } }).fields.alt))
      expect(texts).toEqual(["Zwei Laibe auf dem Brett", "Ein Laib im Ofen"])
    })
  })
}
