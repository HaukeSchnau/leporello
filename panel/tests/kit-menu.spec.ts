import type { Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test } from "./site.ts"

// The Kit's menu fits the window wherever it opens, in the outline rail and on the page canvas, and
// scrolls inside. On the starter Site, whose Kit has more Section types than a window has room for.
// With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

test.use({ fixture: "starter" })

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: "Backstube Möwe" }).click()
  await expect(page.getByRole("region", { name: "Formular" })).toBeVisible()
}

const shot = async (page: Page, name: string, width: number) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots !== undefined) await page.screenshot({ path: `${shots}/${name}-${width}.png` })
}

/** The menu lies in the window, shows several types at once, and its last type can be reached. */
const fits = async (page: Page, name: string, height: number, width: number) => {
  const menu = page.getByRole("menu", { name })
  await expect(menu).toBeVisible()
  const inside = async () => {
    const box = await menu.boundingBox()
    if (box === null) throw new Error("The menu has no box.")
    expect(box.y).toBeGreaterThanOrEqual(0)
    expect(box.x).toBeGreaterThanOrEqual(0)
    expect(box.y + box.height).toBeLessThanOrEqual(height)
    expect(box.x + box.width).toBeLessThanOrEqual(width)
    expect(box.height).toBeGreaterThan(110)
  }
  await inside()
  const last = menu.getByRole("menuitem").last()
  await last.scrollIntoViewIfNeeded()
  await expect(last).toBeInViewport({ ratio: 0.95 })
  await inside()
}

for (const [width, height] of [
  [1440, 900],
  [1440, 520],
  [390, 844],
] as const) {
  test.describe(`at ${width} × ${height}`, () => {
    test.use({ viewport: { width, height } })

    test("the menu in the rail and the one on the page fit the window and scroll inside", async ({ page, site }) => {
      await logIn(page, site)
      const add = page.getByRole("button", { name: "Abschnitt hinzufügen" })
      // On a phone the rail is the minimap, and the whole outline opens over the page.
      const openOutline = async () => {
        if (width < 900) await page.getByRole("button", { name: "Alle Abschnitte" }).click()
      }
      await openOutline()
      await add.scrollIntoViewIfNeeded()
      await add.click()
      await fits(page, "Abschnitt hinzufügen", height, width)
      await shot(page, `kit-rail-${height}`, width)
      await page.keyboard.press("Escape")
      await expect(page.getByRole("menu")).toHaveCount(0)
      await expect(add).toBeFocused()
      if (width < 900) await page.getByRole("button", { name: "Schließen" }).click()

      for (const position of [1, 5, 10]) {
        const plus = page.getByRole("button", { name: `Abschnitt an Stelle ${position} einfügen` })
        await plus.scrollIntoViewIfNeeded()
        await plus.focus()
        await page.keyboard.press("Enter")
        await fits(page, "Abschnitt einfügen", height, width)
        if (position === 5) await shot(page, `kit-page-${height}`, width)
        await page.keyboard.press("Escape")
        await expect(plus).toBeFocused()
      }

      await openOutline()
      await add.scrollIntoViewIfNeeded()
      await add.click()
      const last = page.getByRole("menu").getByRole("menuitem").last()
      const label = (await last.innerText()).split("\n")[0] ?? ""
      await last.click()
      await expect(page.getByRole("region", { name: "Formular" }).getByRole("heading", { level: 1 })).toHaveText(label)
    })
  })
}
