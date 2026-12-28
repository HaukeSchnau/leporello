import type { Page } from "@playwright/test"
import { ARTIKEL, EMAIL, expect, KURS, PASSWORD, type Site, test } from "./site.ts"

// Where the fields card sits, and what the outline rail is on a narrow screen. Below 900 px the card
// opens in the flow under its Section and the outline is a minimap; on a wide screen the dock button
// moves the card between the inspector on the right and that same place under the Section.

const BACKSTUBE = "pg_01JFQ9ABSCHN1TTE0000000000"
const HERO = "inhalt/se_01JFQA0HER0000000000000000"
const ZEITEN = "inhalt/se_01JFQA0ZTS0000000000000000"
const TEXT = "inhalt/se_01JFQA0TXT0000000000000000"

const open = async (page: Page, site: Site, id = BACKSTUBE) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(page.getByRole("navigation", { name: "Bereiche" })).toBeVisible()
  await page.goto(`${site.url}/panel/#/seiten/${id}`)
  await expect(canvas(page).locator("h1")).toBeVisible()
}

const canvas = (page: Page) => page.frameLocator('iframe[title="Vorschau der Seite"]')
const section = (page: Page, path: string) => canvas(page).locator(`[data-section="${path}"]`)
const shows = (page: Page, path: string) => canvas(page).locator(`[data-leporello-field="${path}"]`)
const edited = (page: Page) => canvas(page).locator("[contenteditable]:not([contenteditable=false])")
const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const minimap = (page: Page) => page.getByRole("navigation", { name: "Abschnitte" })
const block = (page: Page, position: number) => minimap(page).getByRole("button", { name: new RegExp(`^Abschnitt ${position}:`) })
const outline = (page: Page) => page.getByRole("dialog", { name: "Abschnitte" })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })

/** The Sections the minimap's frame lies around, by position: what the screen shows of the page. */
const framed = (page: Page) =>
  minimap(page).evaluate((rail) => {
    const view = rail.querySelector(".mm-view")?.getBoundingClientRect()
    return [...rail.querySelectorAll(".mm-b")].flatMap((block, index) => {
      const at = block.getBoundingClientRect()
      return view !== undefined && view.height > 0 && view.top < at.bottom - 2 && view.bottom > at.top + 2 ? [index + 1] : []
    })
  })

const box = async (locator: ReturnType<Page["locator"]>) => {
  const found = await locator.boundingBox()
  if (found === null) throw new Error("Not laid out")
  return found
}

/** Whether the card sits right under its Section and covers nothing of the next one. */
const underSection = async (page: Page, path: string, next: string | null) => {
  const [above, here] = [await box(section(page, path)), await box(card(page))]
  const gap = here.y - (above.y + above.height)
  return gap >= -1 && gap < 60 && (next === null || (await box(section(page, next))).y >= here.y + here.height - 1)
}

test.describe("on a phone", () => {
  test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true })

  test("tapping a Section opens the card under it, and the outline is a minimap rail beside the page", async ({ page, site }) => {
    await open(page, site)

    await section(page, ZEITEN).tap({ position: { x: 3, y: 3 } })

    await expect(card(page).getByRole("heading", { name: "Öffnungszeiten" })).toBeVisible()
    await expect.poll(() => underSection(page, ZEITEN, TEXT)).toBe(true)
    await expect(block(page, 2)).toHaveAttribute("aria-current", "true")

    // The rail is narrow, stands beside the page, and leaves the page at least 320 px on this phone.
    const frame = await box(page.locator("iframe"))
    const rail = await box(minimap(page))
    expect(rail.width).toBeLessThanOrEqual(52)
    expect(rail.x + rail.width).toBeLessThanOrEqual(frame.x + 1)
    expect(frame.width).toBeGreaterThanOrEqual(320)
    expect(await page.evaluate(() => document.documentElement.scrollWidth), "Nothing scrolls sideways.").toBeLessThanOrEqual(390)

    // It stays in view at the end of the page, and marks what the screen shows.
    await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight))
    await expect(block(page, 3)).toBeInViewport({ ratio: 1 })
    await block(page, 1).tap()
    await expect(card(page).getByRole("heading", { name: "Titelbild" })).toBeVisible()
    await expect(section(page, HERO)).toBeInViewport()
    await expect.poll(() => underSection(page, HERO, ZEITEN)).toBe(true)
  })

  test("a text on the page and a Field in the card are edited by touch", async ({ page, site }) => {
    await open(page, site)

    await shows(page, `${HERO}/titel`).tap()
    await expect(edited(page)).toBeFocused()
    await page.keyboard.press("End")
    await page.keyboard.type(" und Deich")
    await expect(shows(page, `${HERO}/titel`)).toHaveText("Brot vom Hafen und Deich")

    const titel = card(page).getByRole("textbox", { name: "Überschrift (Pflichtfeld)", exact: true })
    await expect(titel).toHaveValue("Brot vom Hafen und Deich")
    await titel.tap()
    await expect(titel).toBeFocused()
    await titel.fill("Frisch vom Deich")
    await expect(shows(page, `${HERO}/titel`)).toHaveText("Frisch vom Deich")
    await expect(status(page)).toContainText("Gespeichert: 1 Änderung")
    await expect(status(page)).toContainText("Gespeichert")
  })

  test("what a rich text can insert is a fingertip high and lies in the window", async ({ page, site }) => {
    await open(page, site, ARTIKEL)
    await card(page).getByRole("button", { name: "Einfügen" }).tap()
    const items = card(page).getByRole("menu", { name: "Einfügen" }).getByRole("menuitem")
    await expect(items).toHaveCount(4)
    for (const item of await items.all()) {
      await expect(item).toBeInViewport({ ratio: 1 })
      expect(Math.round((await box(item)).height)).toBeGreaterThanOrEqual(44)
    }
    const shots = process.env.LEPORELLO_SHOTS
    if (shots !== undefined) await page.screenshot({ path: `${shots}/einfuegen-390.png`, animations: "disabled" })

    await items.filter({ hasText: "Hinweis" }).tap()
    await expect(page.getByRole("dialog", { name: "Hinweis" })).toBeVisible()
  })

  test("what a finger works in the workspace is at least 44 px high and wide, and no input makes iOS zoom in", async ({ page, site }) => {
    await open(page, site)
    await shows(page, `${ZEITEN}/titel`).tap()
    await expect(card(page).getByRole("heading", { name: "Öffnungszeiten" })).toBeVisible()
    /** The controls smaller than a fingertip, as "name width×height". */
    const small = () =>
      page.locator(".ws, .bar, dialog[open]").evaluateAll((roots) =>
        roots
          .flatMap((root) => [...root.querySelectorAll<HTMLElement>("button, input, select, textarea, label:has(input)")])
          // An input inside its label or over its control is worked through that.
          .filter((control) => control.checkVisibility() && getComputedStyle(control).pointerEvents !== "none" && (control.nodeName === "LABEL" || control.closest("label") === null))
          .map((control) => {
            const at = control.getBoundingClientRect()
            // A small control on the page takes taps around it too, through its ::before.
            const around = getComputedStyle(control, "::before")
            const grown = around.position === "absolute" && around.content !== "none"
            const [width, height] = grown ? [Number.parseFloat(around.width), Number.parseFloat(around.height)] : [0, 0]
            return { name: control.getAttribute("aria-label") ?? control.textContent ?? "", at: { width: Math.max(at.width, width), height: Math.max(at.height, height) } }
          })
          .filter(({ at }) => at.width > 0 && (at.width < 43.5 || at.height < 43.5))
          .map(({ name, at }) => `${name} ${Math.round(at.width)}×${Math.round(at.height)}`),
      )
    expect(await small()).toEqual([])
    await canvas(page).getByText("Sauerteig").tap()
    await expect(page.getByRole("toolbar", { name: "Text formatieren" }).first()).toBeVisible()
    expect(await small()).toEqual([])
    await minimap(page).getByRole("button", { name: "Alle Abschnitte" }).tap()
    await expect(outline(page)).toBeVisible()
    expect(await small()).toEqual([])
    // iOS zooms into an input with a font under 16 px, and the page stays zoomed after it.
    const fonts = await page.locator("input:not([type=radio], [type=checkbox], [type=file]), select, textarea, .rt-body [contenteditable]").evaluateAll((inputs) => inputs.map((input) => Number.parseFloat(getComputedStyle(input).fontSize)))
    expect(Math.min(...fonts)).toBeGreaterThanOrEqual(16)
  })

  test("the text being edited stays above the on-screen keyboard", async ({ page, site }) => {
    await open(page, site)
    const titel = shows(page, `${TEXT}/text`)
    // The text stands in the lower part of the screen, where the keyboard comes up.
    await titel.evaluate((element) => {
      const panel = element.ownerDocument.defaultView?.parent
      const frame = element.ownerDocument.defaultView?.frameElement
      if (panel === undefined || frame === null || frame === undefined) return
      document.documentElement.style.minHeight = "2000px"
      panel.document.body.style.paddingBottom = "900px"
      panel.scrollTo(0, panel.scrollY + frame.getBoundingClientRect().top + element.getBoundingClientRect().top - 640)
    })
    await titel.tap({ position: { x: 20, y: 12 } })
    await expect(edited(page)).toBeFocused()

    await page.setViewportSize({ width: 390, height: 844 - 336 })

    const caret = () =>
      edited(page).evaluate((element) => {
        const range = element.ownerDocument.getSelection()?.getRangeAt(0).cloneRange()
        const at = range?.getClientRects()[0] ?? element.getBoundingClientRect()
        return at.bottom + (element.ownerDocument.defaultView?.frameElement?.getBoundingClientRect().top ?? 0)
      })
    await expect.poll(caret).toBeLessThan(844 - 336)
    expect(await caret()).toBeGreaterThan(0)
  })

  test("the minimap opens the whole outline, where Sections are added and moved, by touch and by keyboard", async ({ page, site }) => {
    await open(page, site)
    const all = minimap(page).getByRole("button", { name: "Alle Abschnitte" })
    await all.tap()

    await outline(page).getByRole("button", { name: "Abschnitt hinzufügen" }).tap()
    await outline(page).getByRole("menuitem", { name: /Text/ }).tap()
    // Choosing closes it, and the new Section is selected.
    await expect(outline(page)).toHaveCount(0)
    await expect(block(page, 4)).toHaveAttribute("aria-current", "true")
    await expect(card(page)).toContainText("Abschnitt 4 von 4")

    // The keyboard reaches every block, and Escape puts the outline away and gives the focus back.
    await all.focus()
    await page.keyboard.press("Enter")
    await expect(outline(page)).toBeVisible()
    await outline(page).getByRole("button", { name: "Abschnitt 1 verschieben" }).focus()
    await page.keyboard.press("Space")
    await expect(page.getByRole("status").filter({ hasText: "Abschnitt 1 ist jetzt an Stelle 1." })).toBeAttached()
    // dnd-kit hears no arrow key in the first milliseconds after the lift, which only a test is fast enough to hit.
    await page.waitForTimeout(100)
    await page.keyboard.press("ArrowDown")
    await expect(page.getByRole("status").filter({ hasText: "Abschnitt 1 ist jetzt an Stelle 2." })).toBeAttached()
    // Escape first only puts the Section back.
    await page.keyboard.press("Escape")
    await expect(outline(page)).toBeVisible()
    await page.keyboard.press("Escape")
    await expect(outline(page)).toHaveCount(0)
    await expect(all).toBeFocused()
    for (const position of [1, 2]) {
      await page.keyboard.press("Tab")
      if (position === 1) await page.keyboard.press("Tab")
      await expect(block(page, position)).toBeFocused()
    }
    await page.keyboard.press("Enter")
    await expect(block(page, 2)).toHaveAttribute("aria-current", "true")
    await expect(card(page).getByRole("heading", { name: "Öffnungszeiten" })).toBeVisible()
  })

  test("the card of a Section taller than the screen comes into view, from the minimap and from a tap on the page", async ({ page, site }) => {
    const file = "releases/test/site/layout.php"
    await site.write(file, (await site.read(file)).replace("<?= $stylesheet ?>", "<?= $stylesheet ?><style>[data-section] { min-height: 1100px }</style>"))
    await open(page, site)
    const inView = async () => (await box(card(page).getByRole("heading").first())).y < 844 - 100 && (await box(card(page).getByRole("heading").first())).y > 0

    await block(page, 2).tap()
    await expect(card(page).getByRole("heading", { name: "Öffnungszeiten" })).toBeVisible()
    await expect.poll(inView).toBe(true)

    // The template's own word for an empty time leads to the entry whose time it is.
    await canvas(page).getByText("geschlossen", { exact: true }).tap()
    await expect(card(page).locator(".fe[data-selected]").first()).toBeInViewport()
    await section(page, HERO).tap({ position: { x: 40, y: 700 } })
    await expect(card(page).getByRole("heading", { name: "Titelbild" })).toBeVisible()
    await expect.poll(inView).toBe(true)

    // The image is chosen in the card, so its Field comes there.
    await canvas(page).locator("picture img").tap()
    await expect(card(page).locator(".fe[data-selected]")).toContainText("Foto hochladen")
    await expect(card(page).locator(".fe[data-selected]")).toBeInViewport()

    // A text is edited where it stands, so the page stays.
    const titel = shows(page, `${HERO}/titel`)
    await block(page, 1).tap()
    await expect(titel, "The current block goes back to its Section.").toBeInViewport()
    const before = (await box(titel)).y
    await titel.tap()
    await expect(edited(page)).toBeFocused()
    await page.waitForTimeout(600)
    expect(Math.abs((await box(titel)).y - before)).toBeLessThanOrEqual(2)
  })

  test("the minimap draws the Sections to scale and frames what the screen shows, in each language", async ({ page, site }) => {
    const file = "releases/test/site/layout.php"
    await site.write(file, (await site.read(file)).replace("<?= $stylesheet ?>", "<?= $stylesheet ?><style>[data-section] { box-sizing: border-box; min-height: 900px } html[lang=en] [data-section]:nth-of-type(2) { min-height: 1800px }</style>"))
    await open(page, site)
    const height = async (position: number) => Math.round((await box(block(page, position))).height)
    const to = (path: string) => section(page, path).evaluate((element) => element.scrollIntoView())
    await expect.poll(async () => (await height(2)) - (await height(1))).toBe(0)
    expect(await height(1)).toBeGreaterThan(80)
    await to(ZEITEN)
    await expect.poll(() => framed(page)).toEqual([2])
    await to(TEXT)
    await expect.poll(() => framed(page)).toEqual([3])

    await page.getByRole("button", { name: /^Englisch/ }).tap()
    await expect(canvas(page).locator("html")).toHaveAttribute("lang", "en")
    await expect.poll(async () => (await height(2)) / (await height(1))).toBeGreaterThan(1.8)
    await to(ZEITEN)
    await expect.poll(() => framed(page)).toEqual([2])
  })

  test("a tap beside the text being edited works what the finger touched, however late its click comes", async ({ page, site }) => {
    await open(page, site)
    await canvas(page).getByText("Sauerteig").tap()
    await expect(page.locator(".bar").getByRole("toolbar", { name: "Text formatieren" })).toBeVisible()
    const all = minimap(page).getByRole("button", { name: "Alle Abschnitte" })
    // The rail goes below the toolbar with the frame after it.
    await expect.poll(async () => (await box(all)).y).toBeGreaterThan(100)

    // A finger's click comes in a later task than its release, and the outline rail must not move in between.
    // All of it runs in the page, since the panel waits only so long for the click.
    const [before, after] = await all.evaluate(async (button: HTMLElement) => {
      const top = () => button.getBoundingClientRect().top
      const before = top()
      for (const type of ["pointerdown", "pointerup"]) button.dispatchEvent(new PointerEvent(type, { bubbles: true, pointerType: "touch" }))
      await new Promise((resolve) => setTimeout(resolve, 100))
      const after = top()
      button.click()
      return [before, after]
    })
    expect(after).toBe(before)
    await expect(outline(page)).toBeVisible()
    await expect(edited(page)).toHaveCount(0)
  })

  test("the bar and the format toolbar stay on the screen when iOS moves it down the window for its keyboard", async ({ page, site }) => {
    // Playwright's browsers have no on-screen keyboard, so this one says what Safari says.
    await page.addInitScript(() => {
      const screen = Object.assign(new EventTarget(), { offsetTop: 0, height: window.innerHeight, scale: 1 })
      Object.defineProperty(window, "visualViewport", { value: screen })
    })
    await open(page, site)
    await canvas(page).getByText("Sauerteig").tap()
    const bold = page.locator(".bar").getByRole("button", { name: "Fett" })
    await expect(bold).toBeVisible()
    await page.evaluate(() => window.scrollBy({ top: 400, behavior: "instant" }))
    const pan = (offsetTop: number, height: number, scale = 1) =>
      page.evaluate((now) => {
        Object.assign(window.visualViewport ?? {}, now)
        window.visualViewport?.dispatchEvent(new Event("scroll"))
      }, { offsetTop, height, scale })
    const publish = page.getByRole("button", { name: "Veröffentlichen", exact: true })
    const top = async () => (await box(publish)).y
    await expect.poll(top).toBeLessThan(20)
    const before = await top()
    const toolbar = (await box(bold)).y

    await pan(77, 480)
    await expect.poll(top).toBe(before + 77)
    expect((await box(bold)).y).toBe(toolbar + 77)
    await pan(77, 480, 2)
    await expect.poll(top, "A page someone zoomed into keeps its bar in place.").toBe(before)
    await pan(0, 844)
    await expect.poll(top).toBe(before)
  })

  test("a small text on the page has 16 px while it takes the focus, so iOS does not zoom in, and its own size before and after", async ({ page, site }) => {
    const file = "releases/test/site/layout.php"
    await site.write(file, (await site.read(file)).replace("<?= $stylesheet ?>", "<?= $stylesheet ?><style>[data-section] :is(h2, p, div) { font-size: 12px }</style>"))
    await open(page, site)
    // Chromium and Playwright's WebKit never zoom, so this reads what iOS decides by: the size once the task that focused the text is over.
    // The listener is the panel's, since a frame without scripts calls none of its own.
    await page.locator("iframe").evaluate((frame: HTMLIFrameElement) => {
      frame.contentDocument?.addEventListener("focusin", (event) => {
        queueMicrotask(() => {
          const size = frame.contentWindow?.getComputedStyle(event.target as Element).fontSize ?? ""
          frame.dataset["sizes"] = `${frame.dataset["sizes"] ?? ""} ${size}`.trim()
        })
      })
    })
    const sizes = async () => (await page.locator("iframe").getAttribute("data-sizes"))?.split(" ") ?? []

    await shows(page, `${HERO}/titel`).tap()
    await expect(edited(page)).toBeFocused()
    expect(await sizes()).toEqual(["16px"])
    await expect(edited(page)).toHaveCSS("font-size", "12px")

    await canvas(page).getByText("Sauerteig").tap()
    await expect(page.getByRole("toolbar", { name: "Text formatieren" }).first()).toBeVisible()
    await expect(edited(page)).toBeFocused()
    expect(await sizes()).toEqual(["16px", "16px"])
    await expect(edited(page).getByText("Montags")).toHaveCSS("font-size", "12px")
  })

  test("the login's inputs have 16 px too", async ({ page, site }) => {
    await page.goto(`${site.url}/panel/`)
    for (const label of ["E-Mail-Adresse", "Passwort"]) await expect(page.getByLabel(label)).toHaveCSS("font-size", "16px")
    await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
    await page.getByLabel("Passwort").fill(PASSWORD)
    await page.getByRole("button", { name: "Anmelden" }).tap()
    await expect(page.getByLabel("Code aus der App auf deinem Handy")).toHaveCSS("font-size", "16px")
  })

  test("a Page without Sections has no minimap", async ({ page, site }) => {
    await open(page, site, KURS)
    await expect(card(page)).toBeVisible()
    await expect(minimap(page)).toHaveCount(0)
  })
})

test.describe("on a wide screen", () => {
  test("the dock button switches between the docked inspector and the card under its Section, and the browser remembers it", async ({ page, site }) => {
    await open(page, site)
    await block(page, 2).click()
    await expect(card(page).getByRole("heading", { name: "Öffnungszeiten" })).toBeVisible()
    const beside = async () => (await box(card(page))).x >= (await box(page.locator("iframe"))).x + (await box(page.locator("iframe"))).width
    expect(await beside()).toBe(true)

    await page.getByRole("button", { name: "Unter den Abschnitt" }).click()

    await expect.poll(() => underSection(page, ZEITEN, TEXT)).toBe(true)
    // The same button stays under the keyboard's hand, now the way back.
    await expect(page.getByRole("button", { name: "Neben die Seite" })).toBeFocused()
    await expect(page.getByRole("button", { name: "Neben die Seite" })).toBeInViewport()
    // The page takes the inspector's room, and the card follows the selection.
    expect((await box(page.locator("iframe"))).width).toBeGreaterThan(900)
    await block(page, 1).click()
    await expect.poll(() => underSection(page, HERO, ZEITEN)).toBe(true)

    await page.reload()
    await block(page, 2).click()
    await expect.poll(() => underSection(page, ZEITEN, TEXT)).toBe(true)

    await page.getByRole("button", { name: "Neben die Seite" }).click()
    await expect.poll(beside).toBe(true)
    await expect(page.getByRole("button", { name: "Unter den Abschnitt" })).toBeFocused()
  })

  test("a narrow window has no dock button and keeps the choice for the wide one", async ({ page, site }) => {
    await open(page, site)
    await block(page, 2).click()
    await page.setViewportSize({ width: 390, height: 844 })
    await expect.poll(() => underSection(page, ZEITEN, TEXT)).toBe(true)
    await expect(page.getByRole("button", { name: /^(Neben die Seite|Unter den Abschnitt)$/ })).toHaveCount(0)
    await page.setViewportSize({ width: 1440, height: 900 })
    await expect(page.getByRole("button", { name: "Unter den Abschnitt" })).toBeVisible()
  })
})
