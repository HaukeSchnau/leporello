import type { Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test } from "./site.ts"

// The starter Site in a real browser at a phone's and a desktop's width: its Pages and the Kit
// preview fit the window, no text runs into other text, and no photo is stretched. With
// LEPORELLO_SHOTS set to a folder, each run also saves a full-page screenshot there.

test.use({ fixture: "starter" })

const WIDTHS = [1440, 390] as const
const PAGES = { home: "/", termine: "/termine/", termin: "/termine/brotbackkurs/", aktuelles: "/aktuelles/", neuigkeit: "/aktuelles/moewenkruste/", kit: "/panel/kit/" } as const

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(page.getByRole("navigation", { name: "Bereiche" })).toBeVisible()
}

interface Layout {
  readonly overflow: number
  /** Pairs of text boxes from different elements that cover each other, as their texts. */
  readonly overlaps: ReadonlyArray<readonly [string, string]>
  /** Photos drawn at another aspect ratio than their own without being cropped, as their sources. */
  readonly stretched: ReadonlyArray<string>
}

/** Measures the page as laid out: every line box of text, and every photo's box against its own size. */
const layout = (page: Page): Promise<Layout> =>
  page.evaluate(() => {
    const boxes: Array<{ rect: DOMRect; owner: Element; text: string }> = []
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT)
    for (let node = walker.nextNode(); node !== null; node = walker.nextNode()) {
      const text = node.textContent?.trim() ?? ""
      const owner = node.parentElement
      // The answers in a closed <details> keep their line boxes, but nothing draws them.
      if (text === "" || owner === null || !owner.checkVisibility({ visibilityProperty: true })) continue
      const range = document.createRange()
      range.selectNodeContents(node)
      for (const rect of range.getClientRects()) {
        if (rect.width > 0 && rect.height > 0) boxes.push({ rect, owner, text })
      }
    }
    // Line boxes of neighbouring lines touch; a pixel of slack keeps that from counting.
    const covers = (a: DOMRect, b: DOMRect) =>
      Math.min(a.right, b.right) - Math.max(a.left, b.left) > 1 && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 1
    const overlaps: Array<[string, string]> = []
    boxes.forEach((a, i) => {
      for (const b of boxes.slice(i + 1)) {
        if (a.owner !== b.owner && !a.owner.contains(b.owner) && !b.owner.contains(a.owner) && covers(a.rect, b.rect)) {
          overlaps.push([a.text, b.text])
        }
      }
    })
    const stretched = [...document.images]
      .filter((img) => {
        const box = img.getBoundingClientRect()
        if (box.width === 0 || img.naturalWidth === 0 || getComputedStyle(img).objectFit !== "fill") return false
        return Math.abs(box.width / box.height - img.naturalWidth / img.naturalHeight) > 0.02
      })
      .map((img) => img.currentSrc)
    return { overflow: document.documentElement.scrollWidth - window.innerWidth, overlaps, stretched }
  })

for (const width of WIDTHS) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    for (const [name, path] of Object.entries(PAGES)) {
      test(`${name} fits the window with no text over other text and no stretched photo`, async ({ page, site }) => {
        if (name === "kit") await logIn(page, site)
        const response = await page.goto(`${site.url}${path}`)
        expect(response?.status()).toBe(200)
        // Lazy photos load only near the window; loading them all first measures every photo.
        await page.evaluate(async () => {
          for (const img of document.images) img.loading = "eager"
          await Promise.all([...document.images].map((img) => img.decode().catch(() => undefined)))
        })
        await page.evaluate(() => document.fonts.ready)

        const measured = await layout(page)

        expect(measured.overflow, "horizontal overflow in px").toBeLessThanOrEqual(0)
        expect(measured.overlaps).toEqual([])
        expect(measured.stretched).toEqual([])
        const shots = process.env.LEPORELLO_SHOTS
        if (shots !== undefined) await page.screenshot({ path: `${shots}/${name}-${width}.png`, fullPage: true })
      })
    }
  })
}
