import { execFile } from "node:child_process"
import { join, resolve } from "node:path"
import { promisify } from "node:util"
import type { Page } from "@playwright/test"
import * as Schema from "effect/Schema"
import { EMAIL, expect, openPage, PASSWORD, removeEntry, type Site, test } from "./site.ts"

// A list that each language has of its own (perLanguage() in the Schema): English starts as a copy of the
// German list, then holds other entries in another order. With LEPORELLO_SHOTS set to a folder, each run
// saves screenshots there.

const run = promisify(execFile)
const leporello = resolve(import.meta.dirname, "../../bin/leporello")
const PAGE = "pg_01JFQ9ABSCHN1TTE0000000000"
const FILE = "content/backstube/page.json"
const LIST = "inhalt/se_01JFQA0ZTS0000000000000000/zeiten"
const [MO_FR, SO] = ["it_01JFQA0Z1T0000000000000000", "it_01JFQA0Z2T0000000000000000"]
const PHOTO = "md_01JFQB00000000000000000000"

const Proposed = Schema.Struct({ reviewUrl: Schema.String })

const formular = (page: Page) => page.getByRole("region", { name: "Formular" })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const language = (page: Page, name: "Deutsch" | "Englisch") => page.getByRole("group", { name: "Sprache der Seite" }).getByRole("button", { name: new RegExp(`^${name}`) })
const preview = (page: Page) => page.frameLocator('iframe[title="Vorschau der Seite"]')
const saved = (page: Page) => expect(status(page)).toContainText("Gespeichert")
const days = (page: Page) => preview(page).locator("dt")

const publish = async (page: Page) => {
  await saved(page)
  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(status(page)).toContainText("Veröffentlicht")
}

const open = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await openPage(page, "Über die Backstube")
  await expect(formular(page)).toBeVisible()
}

/** Changes the Schema as a new release does. */
const release = async (site: Site, before: string, after: string) => {
  const schema = "releases/test/site/schema.php"
  const php = await site.read(schema)
  expect(php.split(before)).toHaveLength(2)
  await site.write(schema, php.replace(before, () => after))
  await run(process.env.PHP ?? "php", [leporello, "build"], { cwd: site.root })
}

interface Stored {
  readonly translations?: { readonly en?: Readonly<Record<string, { readonly value: ReadonlyArray<{ readonly id: string; readonly fields: Readonly<Record<string, unknown>> }> }>> }
}
const english = async (site: Site) => (JSON.parse(await site.read(FILE)) as Stored).translations?.en ?? {}

const shot = async (page: Page, name: string, width: number) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots === undefined) return
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme })
    await page.screenshot({ path: join(shots, `${name}-${width}-${colorScheme}.png`) })
  }
  await page.emulateMedia({ colorScheme: null })
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("English starts with a copy of the German list and then has entries and an order of its own", async ({ page, site }) => {
      await release(site, "Items::make('zeiten', 'Zeiten')->", "Items::make('zeiten', 'Zeiten')->perLanguage()->")
      // One entry was translated before each language had its own list.
      const before = JSON.parse(await site.read(FILE))
      await site.write(FILE, JSON.stringify({ ...before, translations: { en: { [`${LIST}/${MO_FR}/tage`]: { value: "Weekdays", source: "0000000000000000" } } } }))
      await open(page, site)
      await language(page, "Englisch").click()
      await expect(days(page)).toHaveText(["Weekdays", "So"])

      // A click on the list in the English page leads to what starts the own list.
      await days(page).last().click()
      const list = formular(page).getByRole("group", { name: "Zeiten", exact: true })
      await expect(list).toContainText("Fehlt")
      await expect(list.getByRole("button", { name: "Eigene Liste anlegen" })).toBeFocused()
      await shot(page, "own-list-none", width)
      await list.getByRole("button", { name: "Eigene Liste anlegen" }).click()

      const item = (position: number) => list.getByRole("group", { name: `Eintrag ${position}`, exact: true })
      await expect(item(1).getByLabel("Tage")).toHaveValue("Weekdays")
      await expect(item(2).getByLabel("Tage")).toHaveValue("So")
      await expect(list).toContainText("Aktuell")
      await item(2).getByLabel("Tage").fill("Sundays")

      // Another order, an entry less and one of its own.
      await item(2).getByRole("button", { name: "Eintrag 2 verschieben" }).focus()
      await page.keyboard.press("Space")
      await expect(page.getByText("Eintrag 2 ist jetzt an Stelle 2.")).toBeAttached()
      // dnd-kit hears no arrow key in the first milliseconds after the lift, which only a test is fast enough to hit.
      await page.waitForTimeout(100)
      await page.keyboard.press("ArrowUp")
      await expect(page.getByText("Eintrag 2 ist jetzt an Stelle 1.")).toBeAttached()
      await page.keyboard.press("Space")
      await expect(item(1).getByLabel("Tage")).toHaveValue("Sundays")
      await expect(days(page)).toHaveText(["Sundays", "Weekdays"])
      await removeEntry(formular(page).getByRole("group", { name: "Zeiten", exact: true }), "Eintrag 2")
      await list.getByRole("button", { name: "Zu „Zeiten (Englisch)“ hinzufügen" }).click()
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(page.getByRole("button", { name: /Tage.* fehlt noch/ })).toBeVisible()
      await item(2).getByLabel("Tage").fill("Holidays")
      await expect(days(page)).toHaveText(["Sundays", "Holidays"])

      // What only the German list has can come over at any time, and goes again with one step back.
      const absent = list.getByRole("listitem").filter({ hasText: "Hinzufügen" })
      await expect(absent).toHaveText(["Mo–FrHinzufügen"])
      await absent.getByRole("button", { name: "Hinzufügen" }).click()
      await expect(item(3).getByLabel("Tage")).toHaveValue("Mo–Fr")
      await expect(absent).toHaveCount(0)
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(item(3)).toHaveCount(0)
      await shot(page, "own-list", width)
      await publish(page)

      const stored = await english(site)
      expect(Object.keys(stored)).toEqual([LIST])
      expect(stored[LIST]?.value.map(({ fields }) => fields.tage)).toEqual(["Sundays", "Holidays"])
      expect(stored[LIST]?.value[0]?.id).toBe(SO)
      expect(await site.check()).toEqual([])
      const daysOn = async (path: string) => [...(await (await fetch(`${site.url}${path}`)).text()).matchAll(/<dt[^>]*>([^<]*)</g)].map((match) => match[1])
      expect(await daysOn("/en/backstube/")).toEqual(["Sundays", "Holidays"])
      expect(await daysOn("/backstube/")).toEqual(["Mo–Fr", "So"])

      // A colleague changes the German list: the English one stays, and says so until someone looks.
      const german = JSON.parse(await site.read(FILE)).fields.inhalt[1].fields.zeiten
      await site.publishAsColleague(PAGE, { [LIST]: [german, [...german, { id: "it_01JFQA0Z3T0000000000000000", fields: { tage: "Feiertags", zeit: null } }]] })
      await page.reload()
      await language(page, "Englisch").click()
      await days(page).last().click()
      // The click opened the very entry of the English list.
      await expect(item(2).getByLabel("Tage")).toBeFocused()
      await expect(list).toContainText("Veraltet")
      await expect(absent).toHaveText(["Mo–FrHinzufügen", "FeiertagsHinzufügen"])
      await shot(page, "own-list-stale", width)
      await list.getByRole("button", { name: "Liste passt noch" }).click()
      await expect(list).toContainText("Aktuell")

      await list.getByRole("button", { name: "Wieder die deutsche Liste zeigen" }).click()
      await expect(days(page)).toHaveText(["Mo–Fr", "So", "Feiertags"])
      await publish(page)
      expect(await english(site)).toEqual({})
    })

    test("an English list whose German one was emptied is not asked whether it still fits, and stays editable", async ({ page, site }) => {
      await release(site, "Items::make('zeiten', 'Zeiten')->", "Items::make('zeiten', 'Zeiten')->perLanguage()->")
      const before = JSON.parse(await site.read(FILE))
      const zeiten = before.fields.inhalt[1].fields.zeiten
      before.fields.inhalt[1].fields.zeiten = null
      await site.write(FILE, JSON.stringify({ ...before, translations: { en: { [LIST]: { value: zeiten, source: "0000000000000000" } } } }))
      await open(page, site)
      await language(page, "Englisch").click()
      await days(page).last().click()
      const list = formular(page).getByRole("group", { name: "Zeiten", exact: true })
      await expect(list).toContainText("Die deutsche Liste ist leer.")
      await expect(list.getByRole("button", { name: "Liste passt noch" })).toHaveCount(0)
      await shot(page, "own-list-alone", width)
      await list.getByRole("group", { name: "Eintrag 1", exact: true }).getByLabel("Tage").fill("Weekdays")
      await publish(page)
      expect((await english(site))[LIST]?.value.map(({ fields }) => fields.tage)).toEqual(["Weekdays", "So"])
      expect(await site.check()).toEqual([])
    })

    test("a person reviews the English list an Assistant proposes, entry by entry", async ({ page, site }) => {
      await release(site, "Items::make('zeiten', 'Zeiten')->", "Items::make('zeiten', 'Zeiten')->perLanguage()->")
      const value = [{ fields: { tage: "Saturdays", zeit: "8–12" } }, { id: MO_FR, fields: { tage: "Mon–Fri", zeit: "7–18" } }]
      const { reviewUrl } = Schema.decodeUnknownSync(Proposed)(await site.assistant("propose_change", { note: "Englische Zeiten", changes: [{ op: "set", page: "backstube", field: LIST, lang: "en", value }] }))
      await page.goto(`${site.url}${new URL(reviewUrl).pathname}`)
      await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
      await page.getByLabel("Passwort").fill(PASSWORD)
      await page.getByRole("button", { name: "Anmelden" }).click()
      await site.secondFactor(page)

      await expect(page.getByText("Zeiten (Englisch)")).toBeVisible()
      await expect(page.getByText("Saturdays").first()).toBeVisible()
      await shot(page, "own-list-proposal", width)
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect.poll(async () => (await english(site))[LIST]?.value.map(({ fields }) => fields.tage)).toEqual(["Saturdays", "Mon–Fri"])
    })

    test("pictures of the own list are the grid of the German one, and what the server refuses shows at its entry", async ({ page, site }) => {
      await release(site, "Text::make('titel', 'Überschrift')->required()->maxLength(70),", "Text::make('titel', 'Überschrift')->required()->maxLength(70), Items::make('logos', 'Logos')->perLanguage()->fields(Image::make('bild', 'Logo')->required()->requireAlt(), Text::make('name', 'Name')->maxLength(20)),")
      const before = JSON.parse(await site.read(FILE))
      before.fields.inhalt[0].fields.logos = [
        { id: MO_FR, fields: { bild: PHOTO, name: "Hafenbäcker" } },
        { id: SO, fields: { bild: PHOTO, name: null } },
      ]
      await site.write(FILE, JSON.stringify(before))
      await open(page, site)
      await language(page, "Englisch").click()
      await preview(page).getByRole("heading", { name: "Brot vom Hafen" }).click()
      const list = formular(page).getByRole("group", { name: "Logos", exact: true })
      await list.getByRole("button", { name: "Eigene Liste anlegen" }).click()

      await expect(list.locator(".lst-grid > li")).toHaveCount(2)
      await list.getByRole("button", { name: "Hafenbäcker" }).first().click()
      const first = list.getByRole("group", { name: "Eintrag 1", exact: true })
      await first.getByLabel("Name").fill("Harbour bakers since 1987")
      await expect(first).toContainText("Höchstens 20 Zeichen")
      await expect(page.locator(".bar-why")).toHaveText("„Abschnitt 1: Titelbild, Logos, Eintrag 1: Name (en)“ stimmt noch nicht")
      await shot(page, "own-pictures", width)
      await first.getByLabel("Name").fill("Harbour bakers")
      const [photo] = [await site.photo("logo.jpg", 400, 300)]
      await list.getByLabel("Fotos hochladen").first().setInputFiles(photo)
      await expect(list.locator(".lst-grid > li")).toHaveCount(3)
      // The new photo has no alt text yet, which the Schema asks for: the bar leads to its entry.
      await page.locator(".bar-why").click()
      await expect(list.getByRole("group", { name: "Eintrag 3", exact: true }).getByRole("button", { name: "Aus den Fotos wählen" })).toBeVisible()
      await removeEntry(list, "Eintrag 3")
      await publish(page)

      const stored = Object.values(await english(site))
      expect(stored.map(({ value }) => value.map(({ fields }) => fields.name))).toEqual([["Harbour bakers", null]])
      expect(await site.check()).toEqual([])
    })
  })
}
