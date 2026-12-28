import type { Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test } from "./site.ts"

// Auf der Seite: Sections are inserted and moved on the page canvas, with controls the panel draws
// over it. The outline rail and the card follow. "Über die Backstube" holds three Sections.

const BACKSTUBE = "pg_01JFQ9ABSCHN1TTE0000000000"
const HERO = "inhalt/se_01JFQA0HER0000000000000000"
const ZEITEN = "inhalt/se_01JFQA0ZTS0000000000000000"
const TEXT = "inhalt/se_01JFQA0TXT0000000000000000"

const open = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(page.getByRole("navigation", { name: "Bereiche" })).toBeVisible()
  await page.goto(`${site.url}/panel/#/seiten/${BACKSTUBE}`)
  await expect(sections(page)).toHaveCount(3)
}

const canvas = (page: Page) => page.frameLocator('iframe[title="Vorschau der Seite"]')
const sections = (page: Page) => canvas(page).locator("section[data-section]")
const section = (page: Page, path: string) => canvas(page).locator(`[data-section="${path}"]`)
/** The Section paths the canvas shows, from top to bottom. */
const shown = (page: Page) => sections(page).evaluateAll((all) => all.map((one) => one.getAttribute("data-section")))
const outline = (page: Page) => page.getByRole("navigation", { name: "Abschnitte" })
const entries = (page: Page) => outline(page).getByRole("button", { name: /^Abschnitt \d+:/ })
const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const controls = (page: Page) => page.getByRole("group", { name: "Abschnitte auf der Seite" })
const insert = (page: Page, position: number) => controls(page).getByRole("button", { name: `Abschnitt an Stelle ${position} einfügen` })
const kit = (page: Page) => controls(page).getByRole("menu", { name: "Abschnitt einfügen" })
const handle = (page: Page, position: number) => controls(page).getByRole("button", { name: `Abschnitt ${position} verschieben` })
/** What dnd-kit's live region last told a screen reader. */
const announced = (page: Page, text: string) => expect(page.getByRole("status").filter({ hasText: text })).toBeAttached()

const boxOf = async (locator: ReturnType<typeof handle>) => {
  const box = await locator.boundingBox()
  if (box === null) throw new Error("It is not laid out")
  return box
}

test.describe("at 1440 px", () => {
  test("the control between two Sections opens the Kit with only the allowed types, and the new Section appears there, selected", async ({ page, site }) => {
    await open(page, site)
    // The mouse still rests where it clicked to log in, which can be on a Section.
    await page.mouse.move(0, 0)
    await expect(insert(page, 2)).toHaveCSS("opacity", "0")
    await section(page, ZEITEN).hover()
    await expect(insert(page, 2)).toHaveCSS("opacity", "1")

    await insert(page, 2).click()
    // The Kit holds "Zitat" too, which this Field does not allow.
    await expect(kit(page).getByRole("menuitem")).toHaveText([/^Titelbild/, /^Öffnungszeiten/, /^Text/])
    await kit(page).getByRole("menuitem", { name: /^Öffnungszeiten/ }).click()

    await expect(kit(page)).toHaveCount(0)
    await expect(entries(page)).toHaveText([/Titelbild/, /Öffnungszeiten/, /Öffnungszeiten/, /Text/])
    await expect(entries(page).nth(1)).toHaveAttribute("aria-current", "true")
    await expect(card(page)).toContainText("Abschnitt 2 von 4")
    await expect(sections(page)).toHaveCount(4)
    await expect(sections(page).nth(1)).toHaveAttribute("data-selected", "")
    expect((await shown(page)).toSpliced(1, 1)).toEqual([HERO, ZEITEN, TEXT])

    // The controls outlive the render that brought the new Section: the last one puts a Section at the end.
    await page.getByRole("group", { name: "Abschnitte auf der Seite" }).getByRole("button", { name: "Abschnitt hinzufügen" }).click()
    await kit(page).getByRole("menuitem", { name: /^Titelbild/ }).click()
    await expect(sections(page)).toHaveCount(5)
    await expect(sections(page).nth(4)).toHaveAttribute("data-selected", "")

    // Each insert is one undo step.
    await page.keyboard.press("ControlOrMeta+z")
    await expect(entries(page)).toHaveCount(4)
    await page.keyboard.press("ControlOrMeta+z")
    await expect(entries(page)).toHaveText([/Titelbild/, /Öffnungszeiten/, /Text/])
    await expect(status(page)).toHaveText("Online")
    await expect.poll(() => shown(page)).toEqual([HERO, ZEITEN, TEXT])
  })

  test("the Kit opens, closes and inserts by keyboard, and a press beside it closes it", async ({ page, site }) => {
    await open(page, site)
    await handle(page, 1).focus()
    await page.keyboard.press("Shift+Tab")
    await expect(insert(page, 1)).toBeFocused()
    await expect(insert(page, 1)).toHaveCSS("opacity", "1")
    await page.keyboard.press("Enter")
    await expect(kit(page).getByRole("menuitem", { name: /^Titelbild/ })).toBeFocused()
    await page.keyboard.press("Escape")
    await expect(kit(page)).toHaveCount(0)
    await expect(insert(page, 1)).toBeFocused()

    await page.keyboard.press("Enter")
    await canvas(page).getByText("Montags backen wir nur Brot.").click({ force: true })
    await expect(kit(page)).toHaveCount(0)
    await expect(entries(page)).toHaveCount(3)

    await insert(page, 1).focus()
    await page.keyboard.press("Enter")
    await page.keyboard.press("ArrowDown")
    await page.keyboard.press("Enter")
    await expect(entries(page)).toHaveText([/Öffnungszeiten/, /Titelbild/, /Öffnungszeiten/, /Text/])
    await expect(sections(page).first()).toHaveAttribute("data-selected", "")
  })

  test("dragging a Section by its handle reorders it, and the rail follows", async ({ page, site }) => {
    await open(page, site)
    await section(page, HERO).hover()
    const from = await boxOf(handle(page, 1))
    const last = await boxOf(section(page, TEXT))
    await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2)
    await page.mouse.down()
    await page.mouse.move(from.x, from.y + 40, { steps: 5 })
    await page.mouse.move(last.x + 200, last.y + last.height - 4, { steps: 15 })
    await announced(page, "Abschnitt 1 ist jetzt an Stelle 3.")
    await expect(controls(page).locator(".sc-line")).toBeVisible()
    await page.mouse.up()

    await expect(entries(page)).toHaveText([/Öffnungszeiten/, /Text/, /Titelbild/])
    await expect.poll(() => shown(page)).toEqual([ZEITEN, TEXT, HERO])
    await expect(status(page)).toContainText("Gespeichert: 1 Änderung")

    await page.getByRole("button", { name: "Schritt zurück" }).click()
    await expect(entries(page)).toHaveText([/Titelbild/, /Öffnungszeiten/, /Text/])
    await expect(status(page)).toHaveText("Online")
  })

  test("a Section moves by keyboard on the page, and a screen reader hears where it went", async ({ page, site }) => {
    await open(page, site)
    await handle(page, 3).focus()
    await page.keyboard.press("Space")
    await announced(page, "Abschnitt 3 ist jetzt an Stelle 3.")
    // dnd-kit hears no arrow key in the first milliseconds after the lift.
    await page.waitForTimeout(100)
    await page.keyboard.press("ArrowUp")
    await announced(page, "Abschnitt 3 ist jetzt an Stelle 2.")
    await page.keyboard.press("ArrowUp")
    await announced(page, "Abschnitt 3 ist jetzt an Stelle 1.")
    await page.keyboard.press("ArrowDown")
    await announced(page, "Abschnitt 3 ist jetzt an Stelle 2.")
    await page.keyboard.press("Space")
    await announced(page, "Abschnitt 3 an Stelle 2 abgelegt.")

    await expect(entries(page)).toHaveText([/Titelbild/, /Text/, /Öffnungszeiten/])
    await expect.poll(() => shown(page)).toEqual([HERO, TEXT, ZEITEN])
    // The focus stays on the Section that moved, so it can move on.
    await expect(handle(page, 2)).toBeFocused()

    await page.keyboard.press("ControlOrMeta+z")
    await expect(entries(page)).toHaveText([/Titelbild/, /Öffnungszeiten/, /Text/])
    await expect(status(page)).toHaveText("Online")
  })

  test("a new Section holds its place on the page until its required Fields are filled in, and the others still move", async ({ page, site }) => {
    await open(page, site)
    await insert(page, 2).focus()
    await page.keyboard.press("Enter")
    await kit(page).getByRole("menuitem", { name: /^Titelbild/ }).click()
    const added = sections(page).nth(1)
    await expect(added).toContainText("Er erscheint, sobald seine Pflichtfelder ausgefüllt sind.")
    await expect(added).toHaveAttribute("data-selected", "")

    // The draft can't be saved yet, and the page follows it all the same.
    await handle(page, 4).focus()
    await page.keyboard.press("Space")
    await announced(page, "Abschnitt 4 ist jetzt an Stelle 4.")
    // dnd-kit hears no arrow key in the first milliseconds after the lift, which only a test is fast enough to hit.
    await page.waitForTimeout(100)
    await page.keyboard.press("ArrowUp")
    await announced(page, "Abschnitt 4 ist jetzt an Stelle 3.")
    await page.keyboard.press("Space")
    await expect(entries(page)).toHaveText([/Titelbild/, /Titelbild/, /Text/, /Öffnungszeiten/])
    await expect.poll(async () => (await shown(page)).toSpliced(1, 1)).toEqual([HERO, TEXT, ZEITEN])

    // A render of another edit leaves the new Section out, and its place stays.
    await outline(page).getByRole("button", { name: "Seite" }).click()
    const rendered = page.waitForResponse((response) => response.url().endsWith("/preview"))
    await card(page).getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true }).fill("Unsere Backstube")
    await rendered
    await expect(canvas(page).getByRole("heading", { name: "Unsere Backstube" })).toBeVisible()
    await expect(added).toContainText("Neuer Abschnitt.")
    expect((await shown(page)).toSpliced(1, 1)).toEqual([HERO, TEXT, ZEITEN])

    await added.click()
    await card(page).getByRole("textbox", { name: "Überschrift (Pflichtfeld)", exact: true }).fill("Neu im Ofen")
    await expect(added.getByRole("heading", { name: "Neu im Ofen" })).toBeVisible()
    await expect(added).not.toContainText("Neuer Abschnitt.")
    await expect(status(page)).toContainText("Gespeichert")
    expect((await shown(page)).toSpliced(1, 1)).toEqual([HERO, TEXT, ZEITEN])
  })

  test("the English view inserts and moves nothing", async ({ page, site }) => {
    await open(page, site)
    await expect(controls(page)).toHaveCount(1)
    await page.getByRole("group", { name: "Sprache der Seite" }).getByRole("button", { name: "Englisch" }).click()
    await expect(canvas(page).locator("html")).toHaveAttribute("lang", "en")
    await expect(sections(page)).toHaveCount(3)
    await expect(controls(page)).toHaveCount(0)
  })
})

test.describe("at 390 px", () => {
  test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true })

  test("a tap inserts a Section, and its card opens under it", async ({ page, site }) => {
    await open(page, site)
    // Nothing hovers on a phone, so the controls show without it.
    await expect(insert(page, 3)).toHaveCSS("opacity", "1")
    await insert(page, 3).tap()
    await expect(kit(page).getByRole("menuitem")).toHaveCount(3)
    const menu = await boxOf(kit(page))
    expect(menu.x).toBeGreaterThanOrEqual(0)
    expect(menu.x + menu.width).toBeLessThanOrEqual(390)
    await kit(page).getByRole("menuitem", { name: /^Text/ }).tap()

    await expect(sections(page)).toHaveCount(4)
    await expect(sections(page).nth(2)).toHaveAttribute("data-selected", "")
    await expect(card(page)).toContainText("Abschnitt 3 von 4")
    await expect
      .poll(async () => {
        const above = await boxOf(sections(page).nth(2))
        const box = await boxOf(card(page))
        return Math.round(box.y - (above.y + above.height))
      })
      .toBeLessThan(24)
    // The control below the card still inserts.
    await insert(page, 4).tap()
    await kit(page).getByRole("menuitem", { name: /^Titelbild/ }).tap()
    await expect(card(page)).toContainText("Abschnitt 4 von 5")
  })

  test("the selected Section's handle drags by touch, without scrolling the page away", async ({ page, site }) => {
    await open(page, site)
    await section(page, ZEITEN).tap({ position: { x: 100, y: 8 } })
    await expect(card(page)).toContainText("Abschnitt 2 von 3")
    await handle(page, 2).scrollIntoViewIfNeeded()
    const from = await boxOf(handle(page, 2))
    const hero = await boxOf(section(page, HERO))
    const x = from.x + from.width / 2
    const y = from.y + from.height / 2
    const touch = await page.context().newCDPSession(page)
    await touch.send("Input.dispatchTouchEvent", { type: "touchStart", touchPoints: [{ x, y }] })
    for (let step = 1; step <= 10; step++) await touch.send("Input.dispatchTouchEvent", { type: "touchMove", touchPoints: [{ x, y: y + ((hero.y + 20 - y) * step) / 10 }] })
    await announced(page, "Abschnitt 2 ist jetzt an Stelle 1.")
    await touch.send("Input.dispatchTouchEvent", { type: "touchEnd", touchPoints: [] })

    await expect(entries(page)).toHaveText([/Öffnungszeiten/, /Titelbild/, /Text/])
    await expect.poll(() => shown(page)).toEqual([ZEITEN, HERO, TEXT])
  })
})
