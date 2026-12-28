import type { Page } from "@playwright/test"
import { EMAIL, expect, openPage, PASSWORD, type Site, test } from "./site.ts"

// Abschnitte: the outline rail, the page preview with the draft applied, and the fields card, which
// share one selection and one undo history. The fixture's "Über die Backstube" holds three Sections.

const HERO = "se_01JFQA0HER0000000000000000"
const ZEITEN = "se_01JFQA0ZTS0000000000000000"
const TEXT = "se_01JFQA0TXT0000000000000000"
const ZEITEN_ITEMS = ["it_01JFQA0Z1T0000000000000000", "it_01JFQA0Z2T0000000000000000"]
const ULID = "[0-9A-HJKMNP-TV-Z]{26}"

const openBackstube = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await openPage(page, "Über die Backstube")
  await expect(previewSections(page)).toHaveCount(3)
}

const outline = (page: Page) => page.getByRole("navigation", { name: "Abschnitte" })
/** The outline's entry that selects the Section at `position`. */
const entry = (page: Page, position: number) => outline(page).getByRole("button", { name: new RegExp(`^Abschnitt ${position}:`) })
const entries = (page: Page) => outline(page).getByRole("button", { name: /^Abschnitt \d+:/ })
const preview = (page: Page) => page.frameLocator('iframe[title="Vorschau der Seite"]')
const previewSections = (page: Page) => preview(page).locator("section[data-section]")
const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const saved = (page: Page) => expect(status(page)).toContainText("Gespeichert")

/** The Section paths the preview shows, in order. */
const shown = (page: Page) =>
  previewSections(page)
    .evaluateAll((sections) => sections.map((section) => section.getAttribute("data-section")))
    // The preview reloads after each autosave; a read in between asks again.
    .catch(() => "reloading")

/** What dnd-kit's live region last told a screen reader. */
const announced = (page: Page, text: string) => expect(page.getByRole("status").filter({ hasText: text })).toBeAttached()

const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
}

interface Change {
  readonly page: string
  readonly field: string
  readonly before: unknown
  readonly after: unknown
}

const logEntry = async (site: Site, seq: number): Promise<{ readonly changes: ReadonlyArray<Change> }> =>
  JSON.parse(await site.read(`content/.changes/log/0000/${String(seq).padStart(8, "0")}.json`))

const liveSections = async (site: Site): Promise<ReadonlyArray<{ readonly id: string; readonly type: string; readonly fields: Record<string, unknown> }>> =>
  JSON.parse(await site.read("content/backstube/page.json")).fields.inhalt

for (const width of [1440, 390]) {
  test.describe(`a Page with fixed parts at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("says so where another has the button for a Section, and leads to a new Page beside it", async ({ page, site }) => {
      await openBackstube(page, site)
      const says = page.getByText("Diese Seite hat feste Teile, neue Abschnitte gehen hier nicht.")
      await expect(says).toHaveCount(0)

      await openPage(page, "Brotbackkurs")
      await expect(says, "At the end of the form, and below the page.").toHaveCount(2)
      await expect(says.last()).toBeVisible()
      await says.last().getByRole("link", { name: "neue Seite" }).click()
      await expect(page).toHaveURL(/#\/seiten\/neu\/termine$/)
    })
  })
}

test.describe("at 1440 px", () => {
  test("Sections are added, moved, removed and duplicated from the rail; the preview follows, and Publish writes $order and whole-Section changes", async ({ page, site }) => {
    await openBackstube(page, site)
    await expect(entries(page)).toHaveText([/Titelbild/, /Öffnungszeiten/, /Text/])
    expect(await shown(page)).toEqual([`inhalt/${HERO}`, `inhalt/${ZEITEN}`, `inhalt/${TEXT}`])

    // Add: only the types the sections Field allows, and the new Section is selected.
    await outline(page).getByRole("button", { name: "Abschnitt hinzufügen" }).click()
    const kit = page.getByRole("menu", { name: "Abschnitt hinzufügen" })
    await expect(kit.getByRole("menuitem")).toHaveText([/Titelbild/, /Öffnungszeiten/, /Text/])
    await kit.getByRole("menuitem", { name: /Öffnungszeiten/ }).click()
    await expect(entries(page)).toHaveCount(4)
    await expect(entry(page, 4)).toHaveAttribute("aria-current", "true")
    await card(page).getByRole("textbox", { name: "Überschrift", exact: true }).fill("Feiertage")
    await expect(previewSections(page)).toHaveCount(4)
    await expect(previewSections(page).nth(3)).toContainText("Feiertage")

    // Remove the text Section.
    await outline(page).getByRole("button", { name: "Abschnitt 3 entfernen" }).click()
    await expect(entries(page)).toHaveText([/Titelbild/, /Öffnungszeiten/, /Öffnungszeiten/])
    await expect(previewSections(page)).toHaveCount(3)
    await expect(preview(page).locator(`[data-section="inhalt/${TEXT}"]`)).toHaveCount(0)

    // Move the new Section to the top by dragging its handle.
    const handle = outline(page).getByRole("button", { name: "Abschnitt 3 verschieben" })
    const target = await entry(page, 1).boundingBox()
    const from = await handle.boundingBox()
    if (target === null || from === null) throw new Error("The outline is not laid out")
    await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2)
    await page.mouse.down()
    await page.mouse.move(from.x + from.width / 2, from.y - 10, { steps: 4 })
    await page.mouse.move(target.x + target.width / 2, target.y + 2, { steps: 12 })
    await page.mouse.up()
    await expect(entries(page)).toHaveText([/Öffnungszeiten/, /Titelbild/, /Öffnungszeiten/])
    await expect(previewSections(page).first()).toContainText("Feiertage")

    // Duplicate the hero.
    await outline(page).getByRole("button", { name: "Abschnitt 2 duplizieren" }).click()
    await expect(entries(page)).toHaveText([/Öffnungszeiten/, /Titelbild/, /Titelbild/, /Öffnungszeiten/])
    await expect(entry(page, 3)).toHaveAttribute("aria-current", "true")
    await expect(previewSections(page)).toHaveCount(4)
    await saved(page)

    await publish(page)

    const after = await liveSections(site)
    const [added, , copy] = after
    expect(after.map((section) => section.type)).toEqual(["oeffnungszeiten", "hero", "hero", "oeffnungszeiten"])
    expect(after.map((section) => section.id)).toEqual([added?.id, HERO, copy?.id, ZEITEN])
    expect(copy?.fields).toEqual({ titel: "Brot vom Hafen", bild: "md_01JFQB00000000000000000000" })
    const { changes } = await logEntry(site, 1)
    expect(changes.map((change) => [change.field, change.before === null ? "null" : "value", change.after === null ? "null" : "value"]).toSorted()).toEqual(
      [
        [`inhalt/${added?.id}`, "null", "value"],
        [`inhalt/${copy?.id}`, "null", "value"],
        [`inhalt/${TEXT}`, "value", "null"],
        ["inhalt/$order", "value", "value"],
      ].toSorted(),
    )
    expect(changes.find((change) => change.field === "inhalt/$order")?.after).toEqual(after.map((section) => section.id))
    // The live page renders the new order too.
    const html = await (await fetch(`${site.url}/backstube/`)).text()
    expect(html.indexOf("Feiertage")).toBeLessThan(html.indexOf("Brot vom Hafen"))
  })

  test("a Section moves by keyboard, and a screen reader hears where it went", async ({ page, site }) => {
    await openBackstube(page, site)

    // dnd-kit's keyboard sorting: Space lifts, the arrows move, Space drops, and each step is announced.
    await outline(page).getByRole("button", { name: "Abschnitt 1 verschieben" }).focus()
    await page.keyboard.press("Space")
    await announced(page, "Abschnitt 1 ist jetzt an Stelle 1.")
    // dnd-kit hears no arrow key in the first milliseconds after the lift, which only a test is fast enough to hit.
    await page.waitForTimeout(100)
    await page.keyboard.press("ArrowDown")
    await announced(page, "Abschnitt 1 ist jetzt an Stelle 2.")
    await page.keyboard.press("Space")

    await announced(page, "Abschnitt 1 an Stelle 2 abgelegt.")
    await expect(entries(page)).toHaveText([/Öffnungszeiten/, /Titelbild/, /Text/])
    await expect.poll(() => shown(page)).toEqual([`inhalt/${ZEITEN}`, `inhalt/${HERO}`, `inhalt/${TEXT}`])
    await expect(status(page)).toContainText("Gespeichert: 1 Änderung")
  })

  test("a click on a Section in the preview selects it in the rail and the card, and a click in the rail selects it on the page", async ({ page, site }) => {
    await openBackstube(page, site)

    await preview(page).getByText("Montags backen wir nur Brot.").click()

    await expect(entry(page, 3)).toHaveAttribute("aria-current", "true")
    await expect(card(page).getByRole("heading", { name: "Text" })).toBeVisible()
    await expect(card(page)).toContainText("Abschnitt 3 von 3")
    await expect(preview(page).locator(`[data-section="inhalt/${TEXT}"]`)).toHaveAttribute("data-selected", "")

    await entry(page, 2).click()

    await expect(card(page).getByRole("heading", { name: "Öffnungszeiten" })).toBeVisible()
    await expect(card(page).getByRole("textbox", { name: "Überschrift", exact: true })).toHaveValue("Öffnungszeiten")
    await expect(preview(page).locator(`[data-section="inhalt/${ZEITEN}"]`)).toHaveAttribute("data-selected", "")
    await expect(preview(page).locator("[data-selected]")).toHaveCount(1)

    // Outside every Section, the page itself is selected, with its own Fields.
    await preview(page).locator("h1").click()
    await expect(outline(page).getByRole("button", { name: "Seite" })).toHaveAttribute("aria-current", "true")
    await expect(card(page).getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })).toHaveValue("Über die Backstube")
    await expect(preview(page).locator("[data-selected]")).toHaveCount(0)
  })

  test("undo steps back the last Section move, then the last Field edit, and the count follows", async ({ page, site }) => {
    await openBackstube(page, site)
    await entry(page, 1).click()
    const titel = card(page).getByRole("textbox", { name: "Überschrift (Pflichtfeld)", exact: true })
    await titel.fill("Brot vom Deich")
    await titel.blur()
    await expect(status(page)).toContainText("Gespeichert: 1 Änderung")
    await outline(page).getByRole("button", { name: "Abschnitt 3 verschieben" }).focus()
    await page.keyboard.press("Space")
    await announced(page, "Abschnitt 3 ist jetzt an Stelle 3.")
    // dnd-kit hears no arrow key in the first milliseconds after the lift, which only a test is fast enough to hit.
    await page.waitForTimeout(100)
    await page.keyboard.press("ArrowUp")
    await announced(page, "Abschnitt 3 ist jetzt an Stelle 2.")
    await page.keyboard.press("Space")
    await expect(entries(page)).toHaveText([/Titelbild/, /Text/, /Öffnungszeiten/])
    await expect(status(page)).toContainText("Gespeichert: 2 Änderungen")

    await page.keyboard.press("Control+z")

    await expect(entries(page)).toHaveText([/Titelbild/, /Öffnungszeiten/, /Text/])
    await expect(status(page)).toContainText("Gespeichert: 1 Änderung")
    await expect(entry(page, 1)).toHaveAttribute("aria-current", "true")
    await expect(titel).toHaveValue("Brot vom Deich")
    await expect(previewSections(page).first()).toContainText("Brot vom Deich")

    await page.getByRole("button", { name: "Schritt zurück" }).click()

    await expect(titel).toHaveValue("Brot vom Hafen")
    await expect(status(page)).toHaveText("Online")
    await expect(previewSections(page).first()).toContainText("Brot vom Hafen")
  })

  test("a duplicated Section and its list items get new ULIDs", async ({ page, site }) => {
    await openBackstube(page, site)

    await outline(page).getByRole("button", { name: "Abschnitt 2 duplizieren" }).click()
    await expect(entries(page)).toHaveText([/Titelbild/, /Öffnungszeiten/, /Öffnungszeiten/, /Text/])
    await saved(page)
    await publish(page)

    const [, original, copy] = await liveSections(site)
    expect(original?.id).toBe(ZEITEN)
    expect(copy?.id).toMatch(new RegExp(`^se_${ULID}$`))
    expect(copy?.id).not.toBe(ZEITEN)
    const items = copy?.fields.zeiten
    if (!Array.isArray(items)) throw new Error("The copy holds no list")
    expect(items.map((item) => item.fields)).toEqual([
      { tage: "Mo–Fr", zeit: "7–18 Uhr" },
      { tage: "So", zeit: null },
    ])
    for (const item of items) {
      expect(item.id).toMatch(new RegExp(`^it_${ULID}$`))
      expect(ZEITEN_ITEMS).not.toContain(item.id)
    }
    expect(new Set(items.map((item) => item.id)).size).toBe(2)
  })
})

test.describe("at 390 px", () => {
  test.use({ viewport: { width: 390, height: 844 } })

  test("the card opens in the flow under the Section it edits", async ({ page, site }) => {
    await openBackstube(page, site)

    await preview(page).getByText("Öffnungszeiten").first().click()

    await expect(card(page).getByRole("heading", { name: "Öffnungszeiten" })).toBeVisible()
    // The card sits right under its Section, and the next Section moves down to make room: the card covers nothing.
    const layout = async () => {
      const section = await previewSections(page).nth(1).boundingBox()
      const next = await previewSections(page).nth(2).boundingBox()
      const box = await card(page).boundingBox()
      if (section === null || next === null || box === null) return "not laid out"
      const bottom = section.y + section.height
      return { underSection: box.y >= bottom - 1 && box.y < bottom + 24, clearOfNext: next.y >= box.y + box.height - 1 }
    }
    await expect.poll(layout).toEqual({ underSection: true, clearOfNext: true })
  })
})
