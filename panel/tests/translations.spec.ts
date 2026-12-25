import { readdir } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test, unfold } from "./site.ts"

// Translating the starter Site in the panel: the language switch turns the card, the rail and the
// preview to English, every English Field says whether it is current, stale or missing, and each Page
// lists what is left. With LEPORELLO_SHOTS set to a folder, each run also saves screenshots there.

test.use({ fixture: "starter" })

const HOME = "content/home/page.json"
const KURS = "content/termine/brotbackkurs/page.json"
const ZEITEN = "se_01MACDHR2AHT9MT1KG066X7RWW"

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(page.getByRole("navigation", { name: "Seiten" })).toBeVisible()
}

const open = async (page: Page, site: Site, title: string) => {
  await logIn(page, site)
  await unfold(page)
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: title }).click()
  await expect(card(page)).toBeVisible()
}

const card = (page: Page) => page.getByRole("region", { name: "Formular" })
/** An English Field in the card, with its state and the German it is made from. */
const field = (page: Page, label: string) => card(page).getByRole("group", { name: label, exact: true })
const language = (page: Page, name: "Deutsch" | "Englisch") => page.getByRole("group", { name: "Sprache der Seite" }).getByRole("button", { name: new RegExp(`^${name}`) })
const list = (page: Page) => page.getByRole("region", { name: "Zu übersetzen" })
const preview = (page: Page) => page.frameLocator('iframe[title="Vorschau der Seite"]')
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const outline = (page: Page) => page.getByRole("navigation", { name: "Abschnitte" })

const publish = async (page: Page) => {
  await expect(status(page)).toContainText("Gespeichert")
  await page.getByRole("button", { name: "Veröffentlichen" }).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
}

const shot = async (page: Page, name: string, width: number) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots !== undefined) await page.screenshot({ path: `${shots}/${name}-${width}.png`, fullPage: true })
}

interface Record_ {
  readonly translations?: { readonly en?: Readonly<Record<string, { readonly value: unknown; readonly source: string }>> }
}
const english = async (site: Site, file: string) => (JSON.parse(await site.read(file)) as Record_).translations?.en ?? {}
const get = (site: Site, path: string) => fetch(`${site.url}${path}`, { redirect: "manual" })

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("each English Field shows whether it is current, stale or missing, and the Page lists what is left", async ({ page, site }) => {
      await open(page, site, "Brotbackkurs")
      await expect(language(page, "Englisch")).toContainText(/\d+ nicht übersetzt/)
      await language(page, "Englisch").click()

      // Nothing is translated yet: every Field with German text is missing and listed.
      await expect(field(page, "Titel")).toContainText("Fehlt")
      const rows = list(page).getByRole("listitem")
      const before = await rows.count()
      expect(before).toBeGreaterThan(3)
      await expect(rows.first()).toContainText("Titel")
      await expect(rows.first()).toContainText("Fehlt")
      await expect(page.getByText("Auf Englisch gibt es diese Seite noch nicht")).toBeVisible()
      // The preview is the English Page: German stands in where a Translation is missing.
      await expect(preview(page).locator("html")).toHaveAttribute("lang", "en")
      await expect(preview(page).locator("h1").first()).toHaveText("Brotbackkurs für Einsteiger")
      await shot(page, "missing", width)

      // Editing the English value makes it current.
      await field(page, "Titel").getByLabel("Titel (Englisch)").fill("Bread class for beginners")
      await expect(field(page, "Titel")).toContainText("Aktuell")
      await expect(rows).toHaveCount(before - 1)
      await expect(preview(page).locator("h1").first()).toHaveText("Bread class for beginners")
      await publish(page)
      expect((await english(site, KURS)).title?.value).toBe("Bread class for beginners")
      expect(await (await get(site, "/en/termine/brotbackkurs/")).text()).toContain("Bread class for beginners")

      // Editing the German makes it stale.
      await language(page, "Deutsch").click()
      await card(page).getByLabel("Titel (Pflichtfeld)").fill("Brotbackkurs für alle")
      await expect(language(page, "Englisch")).toContainText("1 veraltet")
      await language(page, "Englisch").click()
      await expect(field(page, "Titel")).toContainText("Veraltet")
      await expect(field(page, "Titel")).toContainText("Brotbackkurs für alle")
      await expect(rows.first()).toContainText("Veraltet")
      await shot(page, "stale", width)
      await publish(page)
      await expect(field(page, "Titel")).toContainText("Veraltet")
      expect(await site.check()).toEqual([])

      // Editing the English again makes it current, live too.
      await field(page, "Titel").getByLabel("Titel (Englisch)").fill("Bread class for everyone")
      await expect(field(page, "Titel")).toContainText("Aktuell")
      await publish(page)
      await expect(field(page, "Titel")).toContainText("Aktuell")
      expect((await english(site, KURS)).title?.value).toBe("Bread class for everyone")
    })

    test("an English slug set in the panel becomes the Page's English URL", async ({ page, site }) => {
      await open(page, site, "Brotbackkurs")
      await language(page, "Englisch").click()
      await field(page, "Titel").getByLabel("Titel (Englisch)").fill("Bread class")
      await card(page).getByLabel("Adresse auf Englisch").fill("bread-class")
      await publish(page)

      const live = await get(site, "/en/termine/bread-class/")
      expect(live.status).toBe(200)
      expect(await live.text()).toContain("Bread class")
      const old = await get(site, "/en/termine/brotbackkurs/")
      expect([old.status, old.headers.get("location")]).toEqual([302, "/en/termine/bread-class/"])
    })

    test("the list leads to a Field inside a Section, and a stale Translation that still fits is confirmed", async ({ page, site }) => {
      await open(page, site, "Backstube Möwe")
      await language(page, "Englisch").click()
      await list(page).getByRole("button", { name: /^Hinweis/ }).first().click()

      // The card now edits the Section, on every width, with the cursor in the Field.
      await expect(card(page).getByRole("heading", { name: /^Abschnitt \d+: Öffnungszeiten$/ })).toBeVisible()
      const hinweis = field(page, "Hinweis").getByLabel("Hinweis (Englisch)")
      await expect(hinweis).toBeFocused()
      await hinweis.fill("Closed on public holidays.")
      await expect(field(page, "Hinweis")).toContainText("Aktuell")
      await publish(page)
      await shot(page, "section", width)

      await language(page, "Deutsch").click()
      const german = card(page).getByLabel("Hinweis", { exact: true })
      await german.fill("An Feiertagen bleibt der Laden zu.")
      await publish(page)
      await language(page, "Englisch").click()
      await expect(field(page, "Hinweis")).toContainText("Veraltet")
      await field(page, "Hinweis").getByRole("button", { name: "Übersetzung passt noch" }).click()
      await expect(field(page, "Hinweis")).toContainText("Aktuell")
      await publish(page)
      expect((await english(site, HOME))[`inhalt/${ZEITEN}/hinweis`]?.value).toBe("Closed on public holidays.")
      expect(await site.check()).toEqual([])
    })

    test("in English, a click on a text on the page opens its Translation in the card and never edits the German", async ({ page, site }) => {
      await open(page, site, "Backstube Möwe")
      await language(page, "Englisch").click()
      const shown = preview(page).locator(`[data-leporello-field="inhalt/${ZEITEN}/hinweis"]`)
      const german = await shown.innerText()
      await shown.click()

      const hinweis = field(page, "Hinweis").getByLabel("Hinweis (Englisch)")
      await expect(hinweis).toBeFocused()
      await expect(preview(page).locator("[contenteditable]")).toHaveCount(0)
      await page.keyboard.type("Closed on public holidays.")
      await expect(shown).toHaveText("Closed on public holidays.")
      await language(page, "Deutsch").click()
      await expect(shown).toHaveText(german)
      await expect(card(page).getByLabel("Hinweis", { exact: true })).toHaveValue(german)
    })
  })
}

test("removing a list item takes its Translations along in the same Change set, and undo brings them back", async ({ page, site }) => {
  await open(page, site, "Backstube Möwe")
  await language(page, "Englisch").click()
  // The Sections are the same in every language, so English neither adds nor moves them.
  await expect(outline(page).getByRole("button", { name: "Abschnitt hinzufügen" })).toHaveCount(0)
  await outline(page).getByRole("button", { name: /Öffnungszeiten/ }).click()
  const days = card(page).getByRole("group", { name: "Eintrag 1", exact: true }).first().getByLabel("Tage (Englisch)")
  await days.fill("Mon–Fri")
  await publish(page)
  const [path] = Object.keys(await english(site, HOME))
  expect(path).toMatch(/^inhalt\/se_\w+\/zeiten\/it_\w+\/tage$/)

  await language(page, "Deutsch").click()
  await card(page).getByRole("group", { name: "Zeiten (Pflichtfeld)" }).getByRole("button", { name: "Eintrag 1 entfernen" }).click()
  await expect(status(page)).toContainText("2 Änderungen")
  await page.getByRole("button", { name: "Schritt zurück" }).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
  await language(page, "Englisch").click()
  await expect(days).toHaveValue("Mon–Fri")
  await language(page, "Deutsch").click()
  await card(page).getByRole("group", { name: "Zeiten (Pflichtfeld)" }).getByRole("button", { name: "Eintrag 1 entfernen" }).click()
  await publish(page)

  const log = "content/.changes/log/0000"
  const newest = (await readdir(join(site.root, log))).toSorted().at(-1)
  const entry = JSON.parse(await site.read(`${log}/${newest}`)) as { readonly changes: ReadonlyArray<{ readonly field: string; readonly lang?: string; readonly after: unknown }> }
  expect(entry.changes.find((change) => change.field === path)).toMatchObject({ lang: "en", after: null })
  expect(await english(site, HOME)).toEqual({})
  expect(await site.check()).toEqual([])
})

test("rich text is translated whole, and an unpublished Translation is there after a reload", async ({ page, site }) => {
  await open(page, site, "Brotbackkurs")
  await language(page, "Englisch").click()
  await outline(page).getByRole("button", { name: /^Abschnitt 1:/ }).click()
  const text = field(page, "Text").getByRole("textbox", { name: "Text (Englisch)" })
  await text.click()
  await page.keyboard.type("Two days of sourdough.")
  await expect(field(page, "Text")).toContainText("Aktuell")
  await expect(preview(page).getByText("Two days of sourdough.")).toBeVisible()
  await expect(status(page)).toContainText("Gespeichert")

  await page.reload()
  await expect(status(page)).toContainText("1 Änderung, nicht veröffentlicht")
  await language(page, "Englisch").click()
  await outline(page).getByRole("button", { name: /^Abschnitt 1:/ }).click()
  await expect(text).toHaveText("Two days of sourdough.")
  // Emptied, the Translation is gone and nothing is left to publish.
  // The editor puts its own cursor in just after it gets the focus, so select once it is there, as a person does.
  await text.click()
  await expect(text).toBeFocused()
  await page.keyboard.press("ControlOrMeta+a")
  await expect.poll(() => page.evaluate(() => getSelection()?.toString())).toBe("Two days of sourdough.")
  await page.keyboard.press("Delete")
  await expect(field(page, "Text")).toContainText("Fehlt")
  await expect(status(page)).toContainText("Alles ist veröffentlicht")
})

test.describe("on the fixture Site", () => {
  test.use({ fixture: "site" })

  test("a Translation of rich text holds Embeds of its own", async ({ page, site }) => {
    await open(page, site, "Neu in der Backstube")
    await language(page, "Englisch").click()
    await field(page, "Text").getByRole("textbox", { name: "Text (Englisch)" }).click()
    await page.keyboard.type("Fresh from Monday.")
    await field(page, "Text").getByRole("button", { name: "Einfügen" }).click()
    await field(page, "Text").getByRole("menuitem", { name: "Hinweis" }).click()
    const dialog = page.getByRole("dialog", { name: "Hinweis" })
    await dialog.getByLabel("Text (Pflichtfeld)").fill("Closed on Mondays")
    await dialog.getByRole("button", { name: "Fertig" }).click()
    await expect(field(page, "Text")).toContainText("Aktuell")
    await publish(page)

    expect((await english(site, "content/aktuelles/page.json")).text?.value).toMatchObject({
      type: "doc",
      content: [{ type: "paragraph" }, { type: "embed", attrs: { type: "hinweis", fields: { text: "Closed on Mondays", ziel: null } } }],
    })
    expect(await site.check()).toEqual([])
  })

  test("an English value a colleague changed meanwhile is decided like any Field", async ({ page, site }) => {
    const file = "content/kontakt/page.json"
    await open(page, site, "Kontakt")
    await language(page, "Englisch").click()
    await field(page, "Titel").getByLabel("Titel (Englisch)").fill("Contact us")
    // The state comes with the autosave's answer, so the set now holds the Field as it was.
    await expect(field(page, "Titel")).toContainText("Aktuell")
    const live = JSON.parse(await site.read(file)) as Record<string, unknown>
    await site.write(file, `${JSON.stringify({ ...live, translations: { en: { title: { value: "Get in touch", source: "0123456789abcdef" } } } }, null, 4)}\n`)
    await page.getByRole("button", { name: "Veröffentlichen" }).click()

    const warning = page.getByRole("region", { name: "Inzwischen online geändert" })
    const choice = warning.getByRole("radiogroup", { name: "Titel (en)" })
    await expect(choice.getByRole("radio", { name: /Get in touch/ })).toBeVisible()
    await choice.getByRole("radio", { name: /Contact us/ }).click()
    await warning.getByRole("button", { name: "Übernehmen" }).click()
    await publish(page)
    expect((await english(site, file)).title?.value).toBe("Contact us")
  })
})
