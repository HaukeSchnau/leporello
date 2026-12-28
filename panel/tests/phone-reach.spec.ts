import type { Page } from "@playwright/test"
import { EMAIL, expect, go, openPage, PASSWORD, places, type Site, test, tree } from "./site.ts"

// What a person needs stays within reach on a phone: publishing and undoing while the page scrolls,
// the format toolbar beside the text rather than on it, and the message after Publish. The starter's
// start Page is many screens long.

test.use({ fixture: "starter" })

const HEIGHT = 844

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}
const open = async (page: Page, site: Site) => {
  await logIn(page, site)
  await openPage(page, "Backstube Möwe")
  await expect(canvas(page).locator("h1").first()).toBeVisible()
}

const canvas = (page: Page) => page.frameLocator('iframe[title="Vorschau der Seite"]')
const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const minimap = (page: Page) => page.getByRole("navigation", { name: "Abschnitte" })
const block = (page: Page, position: number) => minimap(page).getByRole("button", { name: new RegExp(`^Abschnitt ${position}:`) })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const button = (page: Page, name: string) => page.getByRole("button", { name, exact: true })
const scrolled = (page: Page) => page.evaluate(() => window.scrollY)
const editHero = async (page: Page) => {
  await block(page, 1).click()
  await card(page).getByRole("textbox", { name: "Überschrift (Pflichtfeld)" }).fill("Frisch vom Hafen")
  await expect(status(page)).toContainText("Gespeichert")
}
const box = async (locator: ReturnType<Page["locator"]>) => {
  const found = await locator.boundingBox()
  if (found === null) throw new Error("Not laid out")
  return found
}

test.describe("on a phone", () => {
  test.use({ viewport: { width: 390, height: HEIGHT }, hasTouch: true, isMobile: true })

  test("publishing, the step back and the status stay on the screen far down the page, in little of it", async ({ page, site }) => {
    await open(page, site)
    await editHero(page)
    await block(page, 9).tap()
    await expect(card(page).getByRole("heading", { name: "Kontakt" })).toBeVisible()
    await expect.poll(() => scrolled(page)).toBeGreaterThan(HEIGHT)

    for (const shown of [button(page, "Schritt zurück"), button(page, "Veröffentlichen"), status(page)]) await expect(shown).toBeInViewport({ ratio: 1 })
    const publish = await box(button(page, "Veröffentlichen"))
    expect(publish.y + publish.height, "A tenth of the screen at most.").toBeLessThanOrEqual(HEIGHT / 10)
    // The outline rail starts below it, and so does a Section the person goes to.
    expect((await box(minimap(page))).y).toBeGreaterThanOrEqual(publish.y + publish.height)
    await block(page, 5).tap()
    await block(page, 5).tap()
    await expect.poll(async () => (await box(canvas(page).locator("[data-section]").nth(4))).y).toBeGreaterThanOrEqual(publish.y + publish.height)

    await button(page, "Schritt zurück").tap()
    await expect(status(page)).toHaveText("Online")
  })

  test("Seite in the outline rail shows the Page's card from anywhere", async ({ page, site }) => {
    await open(page, site)
    await block(page, 9).tap()
    await expect.poll(() => scrolled(page)).toBeGreaterThan(HEIGHT)

    await minimap(page).getByRole("button", { name: "Seite", exact: true }).tap()
    await expect(card(page).getByRole("heading", { name: "Backstube Möwe" })).toBeInViewport({ ratio: 1 })
    await expect(card(page).getByRole("textbox", { name: "Titel (Pflichtfeld)" })).toBeInViewport({ ratio: 1 })

    await block(page, 9).tap()
    await minimap(page).getByRole("button", { name: "Alle Abschnitte" }).tap()
    await page.getByRole("dialog", { name: "Abschnitte" }).getByRole("button", { name: "Seite", exact: true }).tap()
    await expect(card(page).getByRole("textbox", { name: "Titel (Pflichtfeld)" })).toBeInViewport({ ratio: 1 })
  })

  test("the format toolbar stands clear of the line being edited, with the keyboard open too", async ({ page, site }) => {
    await open(page, site)
    const text = canvas(page).locator("section.text [data-leporello-field$='/text']")
    // The text starts right under the screen's top, where the toolbar would lie on its first lines.
    await text.evaluate((element) => {
      const frame = element.ownerDocument.defaultView?.frameElement
      element.ownerDocument.defaultView?.parent.scrollBy(0, (frame?.getBoundingClientRect().top ?? 0) + element.getBoundingClientRect().top - 90)
    })
    await text.locator("p").first().tap({ position: { x: 150, y: 60 } })
    const toolbar = page.getByRole("toolbar", { name: "Text formatieren" }).first()
    await expect(toolbar).toBeVisible()
    // The line that was tapped. The page stays where it is, so the first ones may lie under the bar as when it scrolls.
    const clear = async () => {
      const tools = await box(toolbar)
      const caret = await text.evaluate((element) => {
        const at = element.ownerDocument.getSelection()?.getRangeAt(0).getClientRects()[0]?.top ?? Number.NEGATIVE_INFINITY
        return at + (element.ownerDocument.defaultView?.frameElement?.getBoundingClientRect().top ?? 0)
      })
      return caret - (tools.y + tools.height)
    }
    await expect.poll(clear).toBeGreaterThanOrEqual(0)

    await page.setViewportSize({ width: 390, height: HEIGHT - 390 })
    await expect.poll(clear).toBeGreaterThanOrEqual(0)
    await expect(toolbar).toBeInViewport({ ratio: 1 })
    await expect(button(page, "Veröffentlichen")).toBeInViewport({ ratio: 1 })
    await toolbar.getByRole("button", { name: "Fett" }).tap()
    await expect(canvas(page).locator("[contenteditable=true]"), "The toolbar keeps the text open.").toBeFocused()
  })

  test("after Publish the page stays where it was, and the message is on the screen", async ({ page, site }) => {
    await open(page, site)
    await editHero(page)
    await block(page, 5).tap()
    await expect(card(page).getByRole("heading", { name: "Sortiment" })).toBeVisible()
    await page.waitForTimeout(300)
    expect(await scrolled(page)).toBeGreaterThan(HEIGHT)
    /**
     * How far the page moved on the screen at most, frame by frame, until two seconds later. An
     * IntersectionObserver gives the places the browser is about to paint. A timer may run between a change and
     * the panel's answer to it, which come in one frame, and sees a jump nobody else does.
     */
    const moved = page.locator("iframe").evaluate(async (frame: HTMLIFrameElement) => {
      const painted = (element: Element) =>
        new Promise<number>((done) =>
          new IntersectionObserver(([entry], observer) => {
            observer.disconnect()
            done(entry?.boundingClientRect.top ?? Number.POSITIVE_INFINITY)
          }).observe(element),
        )
      const top = async () => {
        await new Promise(requestAnimationFrame)
        const section = frame.contentDocument?.querySelectorAll("[data-section]")[4]
        if (!frame.isConnected || section === undefined) return Number.POSITIVE_INFINITY
        const [outer, inner] = await Promise.all([painted(frame), painted(section)])
        return outer + inner
      }
      const [from, until] = [await top(), performance.now() + 2000]
      let most = 0
      while (performance.now() < until) most = Math.max(most, Math.abs((await top()) - from))
      return most
    })
    const sortiment = canvas(page).locator("[data-section]").nth(4)
    const place = (await box(sortiment)).y

    await button(page, "Veröffentlichen").tap()
    await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
    await expect(status(page)).toBeInViewport({ ratio: 1 })
    await expect(button(page, "Veröffentlichung zurücknehmen")).toBeInViewport({ ratio: 1 })
    expect(await moved).toBeLessThanOrEqual(2)
    await expect(block(page, 5)).toHaveAttribute("aria-current", "true")

    // Taking it back shows the old page again, in the same place.
    await button(page, "Veröffentlichung zurücknehmen").tap()
    await page.getByRole("button", { name: "Ja, zurücknehmen" }).tap()
    await expect(status(page)).toContainText("Zurückgenommen.")
    await expect(canvas(page).locator("section.hero")).toContainText("Brot wie früher, frisch vom Hafen")
    // The hero above it may be a line shorter or longer.
    expect(Math.abs((await box(sortiment)).y - place)).toBeLessThanOrEqual(60)
  })

  test("a Publish that needs a decision brings the question onto the screen", async ({ page, site }) => {
    await open(page, site)
    await editHero(page)
    await block(page, 9).tap()
    const { id, fields } = JSON.parse(await site.read("content/home/page.json"))
    await site.publishAsColleague(id, { [`inhalt/${fields.inhalt[0].id}/titel`]: [fields.inhalt[0].fields.titel, "Moin"] })

    await button(page, "Veröffentlichen").tap()
    await expect(page.getByRole("region", { name: "Inzwischen online geändert" }).getByRole("heading").first()).toBeInViewport({ ratio: 1 })
  })

  test("the start page says what to do, and the list of Pages names what is not translated once", async ({ page, site }) => {
    await logIn(page, site)
    /** The smallest text on the screen, in px, but for the names under the tabs' icons. */
    const smallest = () =>
      page.locator("#root").evaluate((root) => {
        const words = document.createTreeWalker(root, NodeFilter.SHOW_TEXT)
        const sizes: Array<number> = []
        while (words.nextNode() !== null) {
          const holder = words.currentNode.parentElement
          if (holder !== null && words.currentNode.textContent?.trim() !== "" && holder.checkVisibility() && holder.closest(".problem-mk, .tabs") === null) sizes.push(Number.parseFloat(getComputedStyle(holder).fontSize))
        }
        return Math.min(...sizes)
      })
    await expect(page.getByRole("list", { name: "Was steht an?" }).getByRole("link", { name: "Neuer Termin" })).toBeInViewport({ ratio: 1 })
    expect(await smallest()).toBeGreaterThanOrEqual(14)
    await go(page, "Seiten")
    await expect(tree(page).getByText(/nicht übersetzt/)).toHaveCount(0)
    const translations = page.getByRole("button", { name: /^Englisch: 8 Seiten nicht fertig übersetzt/ })
    await translations.tap()
    await expect(tree(page).getByText(/^\W*\d+ nicht übersetzt$/)).toHaveCount(8)
    await translations.tap()
    await expect(tree(page).getByText(/nicht übersetzt$/)).toHaveCount(0)

    expect(await smallest()).toBeGreaterThanOrEqual(14)
    await openPage(page, "Backstube Möwe")
    await expect(canvas(page).locator("h1").first()).toBeVisible()
    await block(page, 1).tap()
    expect(await smallest()).toBeGreaterThanOrEqual(14)
  })
})

test("on a wide screen Publish keeps the page in place too, and the list of Pages is as it was", async ({ page, site }) => {
  await logIn(page, site)
  await go(page, "Seiten")
  await page.getByRole("button", { name: /^Englisch: 8 Seiten nicht fertig übersetzt/ }).click()
  await expect(tree(page).getByText(/^\W*\d+ nicht übersetzt$/)).toHaveCount(8)
  await openPage(page, "Backstube Möwe")
  await expect(canvas(page).locator("h1").first()).toBeVisible()
  await editHero(page)
  await canvas(page).locator("html").evaluate((root) => Object.assign(root.ownerDocument, { stays: true }))
  await button(page, "Veröffentlichen").click()
  await expect(button(page, "Veröffentlichung zurücknehmen")).toBeVisible()
  expect(await canvas(page).locator("html").evaluate((root) => "stays" in root.ownerDocument), "The preview is not loaded again.").toBe(true)
})
