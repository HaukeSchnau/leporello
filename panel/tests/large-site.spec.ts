import type { Page } from "@playwright/test"
import { CLASS_7B, dayOf, makeLarge, NEWS } from "./large-site.ts"
import { EMAIL, expect, PASSWORD, type Site, test, unfold } from "./site.ts"

// The list of Pages on a Site with about 300 of them: folded away, searched, by date and by number.

test.use({ fixture: "starter" })

const rail = (page: Page) => page.getByRole("navigation", { name: "Seiten" })
const row = (page: Page, title: string) => rail(page).getByRole("link", { name: title, exact: true })
const folder = (page: Page, name: string) => rail(page).getByRole("button", { name: `in „${name}“` })
const search = (page: Page) => rail(page).getByRole("searchbox", { name: "Seite suchen" })
const links = (page: Page) => rail(page).locator('a[href^="#/seiten/pg_"]')
const card = (page: Page) => page.getByRole("region", { name: "Formular" })

const logIn = async (page: Page, site: Site) => {
  await makeLarge(site)
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(row(page, "Schule")).toBeVisible()
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("the list starts short, and every other entry is in reach", async ({ page, site }, info) => {
      await logIn(page, site)

      // The Site Fields, then the top level alone.
      await expect(links(page)).toHaveCount(5)
      await expect(folder(page, "Aktuelles")).toHaveAccessibleName("202 Seiten in „Aktuelles“")
      await expect(folder(page, "Aktuelles")).toHaveAttribute("aria-expanded", "false")
      await page.reload()
      const asked = Date.now()
      await expect(row(page, "Schule")).toBeVisible()
      const height = await page.evaluate(() => document.documentElement.scrollHeight)
      info.annotations.push({ type: "measured", description: `${width} px: the list ${Date.now() - asked} ms after the reload, the page ${height} px high` })
      expect(height).toBeLessThan(1200)

      // With 200 Pages open, what stands around the list is still there on a wide screen, and above it on a phone.
      await folder(page, "Aktuelles").click()
      await rail(page).getByRole("button", { name: "182 ältere zeigen" }).click()
      await expect(links(page)).toHaveCount(5 + 202)
      if (width === 390) await page.evaluate(() => window.scrollTo(0, 0))
      const around = ["Mediathek", "+ Neue Seite", ...(width === 1440 ? ["Konten", "Passwort ändern"] : [])]
      for (const name of around) await expect(rail(page).getByRole("link", { name })).toBeInViewport()
      await expect(search(page)).toBeInViewport()
    })

    test("a deep Page is one search away, and the list shows the way to it", async ({ page, site }) => {
      await logIn(page, site)
      await search(page).fill("7B klasse")
      const found = row(page, "Klasse 7b Schule › Jahrgänge › Jahrgang 7")
      await expect(rail(page).getByRole("status")).toHaveText("1 Seite gefunden")
      await expect(found).toBeVisible()
      await search(page).fill("jahrgang-7/klasse")
      await expect(rail(page).getByRole("status"), "The address counts too.").toHaveText("6 Seiten gefunden")
      await search(page).fill("Jahrgänge für Riesen")
      await expect(rail(page).getByRole("status")).toHaveText("Keine Seite gefunden.")
      await search(page).fill("jahrgange")
      await expect(links(page).filter({ hasText: "Jahrgänge" }).first()).toBeVisible()

      await search(page).fill("klasse 7b")
      await search(page).press("Enter")
      await expect(card(page).getByRole("heading", { name: "Klasse 7b" })).toBeVisible()
      await expect(page).toHaveURL(new RegExp(`${CLASS_7B}$`))

      if (width === 1440) {
        await expect(search(page)).toHaveValue("")
        const open = rail(page).locator('[aria-current="page"]')
        await expect(open).toHaveText(/^Klasse 7b/)
        await expect(open).toBeInViewport({ ratio: 1 })
        await expect(folder(page, "Jahrgang 7")).toHaveAttribute("aria-expanded", "true")
        await expect(folder(page, "Jahrgang 8")).toHaveAttribute("aria-expanded", "false")
      }
      // Whoever goes back finds their place again, and can fold it away.
      await page.getByRole("link", { name: "Leporello" }).click()
      await expect(row(page, "Klasse 7c")).toBeVisible()
      await folder(page, "Schule").click()
      await expect(row(page, "Klasse 7c")).toHaveCount(0)
    })

    test("news are found by the date the list shows, typed as a year, a month or a day", async ({ page, site }) => {
      await logIn(page, site)
      const days = Array.from({ length: NEWS }, (_, number) => dayOf(number))
      const [day = "", month = "", year = ""] = (days.find((date) => date.startsWith("2025-05-")) ?? "").split("-").toReversed()
      const found = rail(page).getByRole("status")

      await search(page).fill(year)
      await expect(found).toHaveText(`${days.filter((date) => date.startsWith(year)).length} Seiten gefunden`)
      await search(page).fill(`${month}.${year}`)
      await expect(found).toHaveText(`${days.filter((date) => date.startsWith(`${year}-${month}`)).length} Seiten gefunden`)
      await search(page).fill(`${day}.${month}.${year}`)
      await expect(found).toHaveText("1 Seite gefunden")
      await expect(links(page).filter({ hasText: `${day}.${month}.${year}` })).toHaveCount(1)
      if (process.env.LEPORELLO_SHOTS !== undefined) await page.screenshot({ path: `${process.env.LEPORELLO_SHOTS}/suche-datum-${width}.png` })
    })

    test("numbers count as a person counts, and the browser remembers an opened folder", async ({ page, site }) => {
      await logIn(page, site)
      await folder(page, "Schule").click()
      await folder(page, "Jahrgänge").click()
      const years = links(page).filter({ hasText: /^Jahrgang/ })
      await expect(years).toHaveText([5, 6, 7, 8, 9, 10, 11, 12, 13].map((year) => new RegExp(`^Jahrgang ${year}`)))

      await page.reload()
      await expect(years).toHaveCount(9)
      await folder(page, "Schule").click()
      await expect(years).toHaveCount(0)
      await page.reload()
      await expect(row(page, "Schule")).toBeVisible()
      await expect(years).toHaveCount(0)
    })

    test("news stand the newest first with their date, 20 at first and without handles", async ({ page, site }) => {
      await logIn(page, site)
      await unfold(page, "Aktuelles")
      const news = links(page).filter({ hasText: /\d\d\.\d\d\.\d{4}/ })
      await expect(news).toHaveCount(20)
      await expect(news.first()).toContainText("Meldung 0")
      await expect(news.first()).toContainText("27.12.2026")
      await expect(news.nth(1)).toContainText("20.12.2026")
      await expect(rail(page).getByRole("button", { name: /^Meldung \d+ verschieben$/ })).toHaveCount(0)

      // The open one shows though it is old.
      await search(page).fill("meldung 150")
      await search(page).press("Enter")
      await expect(card(page).getByRole("heading", { name: "Meldung 150" })).toBeVisible()
      if (width === 1440) await expect(news).toHaveCount(21)
    })

    test("an old piece of news with a draft shows, and the others stay folded", async ({ page, site }) => {
      await logIn(page, site)
      await search(page).fill("meldung 150")
      await search(page).press("Enter")
      await card(page).getByRole("textbox", { name: "Titel (Pflichtfeld)" }).fill("Meldung aus dem Archiv")
      await expect(page.getByText("Gespeichert")).toBeVisible()
      await page.getByRole("link", { name: "Leporello" }).click()
      await page.reload()
      await unfold(page, "Aktuelles")
      await expect(links(page).filter({ hasText: /^Meldung 150/ })).toContainText("Entwurf von heute")
      await expect(rail(page).getByRole("button", { name: "181 ältere zeigen" })).toBeVisible()
    })

    test("quick arrow keys each move a Page one place in a list that scrolls", async ({ page, site }) => {
      await logIn(page, site)
      await folder(page, "publikationen").click()
      const handle = rail(page).getByRole("button", { name: "Heft 25 verschieben", exact: true })
      await handle.focus()
      await page.keyboard.press("Space")
      await expect(page.getByText("„Heft 25“ ist jetzt an Stelle 25.", { exact: true })).toBeAttached()
      await page.waitForTimeout(100)
      for (let press = 0; press < 5; press++) await page.keyboard.press("ArrowUp", { delay: 20 })
      await expect(page.getByText("„Heft 25“ ist jetzt an Stelle 20.", { exact: true })).toBeAttached()
      // The drop counts the presses right before it too.
      for (const key of ["ArrowUp", "ArrowUp", "ArrowDown", "ArrowUp", "Space"]) await page.keyboard.press(key)
      await expect(rail(page).locator(".ri-moved")).toContainText("„Heft 25“ steht jetzt an Stelle 18.")
    })

    test("by keyboard alone a person opens folders, finds a Page and moves one", async ({ page, site }) => {
      await logIn(page, site)
      await search(page).focus()
      await page.keyboard.press("Tab")
      await expect(row(page, "Backstube Möwe")).toBeFocused()
      await page.keyboard.press("Tab")
      await page.keyboard.press("Tab")
      await expect(folder(page, "Aktuelles")).toBeFocused()

      await folder(page, "publikationen").focus()
      await page.keyboard.press("Enter")
      await expect(folder(page, "publikationen")).toBeFocused()
      const handle = rail(page).getByRole("button", { name: "Heft 2 verschieben", exact: true })
      await handle.focus()
      await page.keyboard.press("Space")
      await expect(page.getByText("„Heft 2“ ist jetzt an Stelle 2.", { exact: true })).toBeAttached()
      // dnd-kit hears no arrow key in the first milliseconds after the lift.
      await page.waitForTimeout(100)
      await page.keyboard.press("ArrowUp")
      await expect(page.getByText("„Heft 2“ ist jetzt an Stelle 1.", { exact: true })).toBeAttached()
      await page.keyboard.press("Space")
      await expect(rail(page).locator(".ri-moved")).toContainText("„Heft 2“ steht jetzt an Stelle 1.")
      await expect(links(page).filter({ hasText: /^Heft/ }).first()).toContainText("Heft 2")

      await search(page).fill("heft 30")
      await page.keyboard.press("Escape")
      await expect(search(page)).toHaveValue("")
      await expect(folder(page, "publikationen")).toBeVisible()
    })

    test("a folder without a Page has a name in the list and where a Page lies, and new Pages fit in it", async ({ page, site }) => {
      await logIn(page, site)
      await search(page).fill("heft 3")
      await row(page, "Heft 3 publikationen").click()
      const under = card(page).getByRole("combobox", { name: "Liegt unter" })
      await expect(under).toHaveValue("publikationen")

      await page.getByRole("link", { name: "Leporello" }).click()
      await page.getByRole("link", { name: "+ Neue Seite" }).click()
      await page.getByRole("combobox", { name: "Vorlage" }).selectOption({ label: "Seite" })
      await page.getByRole("textbox", { name: "Titel" }).fill("Heft 31")
      const place = page.getByRole("combobox", { name: "Liegt unter" })
      await place.focus()
      await expect(page.getByRole("option", { name: "Oberste Ebene" })).toBeVisible()
      await expect(page.getByRole("option", { name: /^Meldung/ }), "Nothing lies under a piece of news.").toHaveCount(0)
      await place.fill("jahrgang 1")
      const places = page.getByRole("listbox").getByRole("option")
      await expect(places).toHaveText([10, 11, 12, 13].map((year) => `Jahrgang ${year}Schule › Jahrgänge`))
      await place.fill("publi")
      await page.keyboard.press("ArrowDown")
      await page.keyboard.press("Enter")
      await expect(place).toHaveValue("publikationen")
      await expect(places).toHaveCount(0)
      await page.getByRole("button", { name: "Anlegen" }).click()
      await expect(card(page).getByRole("heading", { name: "Heft 31" })).toBeVisible()
      await expect(card(page).getByRole("combobox", { name: "Liegt unter" })).toHaveValue("publikationen")
    })
  })
}

test("the list works in a browser that keeps nothing", async ({ page, site }) => {
  await page.addInitScript(() => {
    Object.defineProperty(window, "localStorage", {
      get: () => {
        throw new DOMException("The operation is insecure.", "SecurityError")
      },
    })
  })
  await logIn(page, site)
  await folder(page, "Schule").click()
  await expect(row(page, "Jahrgänge")).toBeVisible()
  await folder(page, "Schule").click()
  await expect(row(page, "Jahrgänge")).toHaveCount(0)
})
