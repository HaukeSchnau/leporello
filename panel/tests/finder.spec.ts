import type { Page } from "@playwright/test"
import { makeLarge } from "./large-site.ts"
import { EMAIL, expect, openPage, PASSWORD, places, type Site, test } from "./site.ts"

// The panel's one search, on the starter Site with about 300 Pages: by keyboard and by thumb, from any screen. With
// LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

test.use({ fixture: "starter" })

const logIn = async (page: Page, site: Site) => {
  await makeLarge(site)
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}

const box = (page: Page) => page.getByRole("combobox", { name: "Suchen" })
const hits = (page: Page) => page.getByRole("dialog", { name: "Suchen" }).getByRole("option")
const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const shot = async (page: Page, name: string) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots === undefined) return
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme })
    await page.screenshot({ path: `${shots}/${name}-${page.viewportSize()?.width}-${colorScheme}.png` })
  }
  await page.emulateMedia({ colorScheme: null })
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 }, ...(width === 390 ? { hasTouch: true, isMobile: true } : {}) })

    /** One press: the keys on a computer, the tab on a phone. */
    const search = async (page: Page, words: string) => {
      if (width === 390) await places(page).getByRole("button", { name: "Suchen" }).tap()
      else await page.keyboard.press("Control+k")
      await expect(box(page)).toBeFocused()
      await page.keyboard.type(words)
    }

    test("a phone number, a document, an old piece of news and an action are each found in one go", async ({ page, site }) => {
      await logIn(page, site)
      // As someone reads it from a letter, not as it is stored.
      await search(page, "04651 / 00 00")
      await expect(hits(page)).toHaveText([/\+49 4651 000000.*Name und Kontakt › Telefon/])
      await shot(page, "suche-telefon")
      await hits(page).first().click()
      await expect(card(page).getByRole("textbox", { name: "Telefon" })).toBeFocused()

      await page.goto(`${site.url}/panel/#/`)
      await search(page, "kursprogramm")
      await expect(hits(page).first()).toContainText("Dokument, steht auf:")
      await shot(page, "suche-dokument")
      await page.keyboard.press("Enter")
      await expect(page).toHaveURL(/#\/medien\/md_/)

      await page.goto(`${site.url}/panel/#/`)
      await search(page, "meldung 2023")
      const old = hits(page).first()
      await expect(old).toContainText(/Meldung \d+Aktuelles, \d\d\.\d\d\.2023/)
      await shot(page, "suche-2023")
      const title = (await old.locator(".lk-t > span").textContent()) ?? ""
      await old.click()
      await expect(card(page).getByRole("heading", { name: title })).toBeVisible()

      await page.goto(`${site.url}/panel/#/`)
      await search(page, "termin")
      await expect(hits(page).filter({ hasText: "Neuer Termin" })).toBeVisible()
    })

    test("whoever needs help to get in is found by what happened to them", async ({ page, site }) => {
      await logIn(page, site)
      await search(page, "handy verloren")
      await hits(page).filter({ hasText: "Team" }).first().click()
      await expect(page.getByRole("heading", { level: 1, name: "Team", exact: true })).toBeVisible()

      await page.goto(`${site.url}/panel/#/`)
      await search(page, "kennwort")
      await hits(page).filter({ hasText: "Passwort ändern" }).click()
      await expect(page.getByLabel("Bisheriges Passwort")).toBeVisible()
    })

    test("the Page of exactly that name comes first, with where it lies, and the rest of a long group on request", async ({ page, site }) => {
      await logIn(page, site)
      await search(page, "Klasse 7b")
      await expect(hits(page).first()).toHaveText(/^Klasse 7bSeite unter Schule › Jahrgänge › Jahrgang 7$/)
      await box(page).fill("klasse")
      await expect(hits(page).filter({ hasText: /^Klasse/ })).toHaveCount(5)
      await hits(page).filter({ hasText: "49 weitere Treffer zeigen" }).click()
      await expect(hits(page).filter({ hasText: /^Klasse/ })).toHaveCount(50)
      await expect(page.getByRole("dialog").getByRole("status")).toHaveText("50 von 54. Tipp weiter, um sie einzugrenzen.")
      await box(page).fill("Quarkstrudel")
      await expect(page.getByRole("dialog").getByRole("status")).toHaveText("Nichts passt dazu.")
    })

    test("before anything is typed it offers what to start and what was open last", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Startseite")
      await expect(card(page)).toBeVisible()
      await page.goto(`${site.url}/panel/#/`)
      await search(page, "")
      await expect(hits(page)).toHaveText([/^Neuer Termin/, /^Neuigkeit schreiben/, /^Neue Seite/, /^Backstube Möwe/])
      await shot(page, "suche-leer")
      if (width === 390) {
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBe(0)
        for (const hit of await hits(page).all()) expect((await hit.boundingBox())?.height).toBeGreaterThanOrEqual(44)
        return page.getByRole("button", { name: "Schließen" }).tap()
      }
      // By keyboard alone: nothing is marked at first, then down to the last one, and in.
      await expect(page.getByRole("dialog").locator('[aria-selected="true"]')).toHaveCount(0)
      for (let press = 0; press < 4; press++) await page.keyboard.press("ArrowDown")
      await expect(hits(page).last()).toHaveAttribute("aria-selected", "true")
      await expect(box(page)).toHaveAttribute("aria-activedescendant", (await hits(page).last().getAttribute("id")) ?? "")
      await page.keyboard.press("Enter")
      await expect(card(page).getByRole("heading", { name: "Backstube Möwe" })).toBeVisible()
      await page.keyboard.press("Control+k")
      await page.keyboard.press("Escape")
      await expect(page.getByRole("dialog")).toHaveCount(0)
    })
  })
}
