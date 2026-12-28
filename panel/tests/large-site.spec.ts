import type { Page } from "@playwright/test"
import { CLASS_7B, dayOf, makeLarge, NEWS } from "./large-site.ts"
import { EMAIL, expect, go, leave, openSettings, PASSWORD, places, type Site, test, tree, unfold } from "./site.ts"

// The lists on a Site with about 300 Pages: folded away, searched, by date and by number.

test.use({ fixture: "starter" })

const rail = tree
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
  await expect(places(page)).toBeVisible()
}

/** Logs in and goes to the list of Pages. */
const toList = async (page: Page, site: Site) => {
  await logIn(page, site)
  await go(page, "Seiten")
  await expect(row(page, "Schule")).toBeVisible()
}

/** The starter's Schema without its Areas, so that events and news lie among the Pages. */
const withoutAreas = async (site: Site) => {
  const schema = "releases/test/site/schema.php"
  await site.write(schema, (await site.read(schema)).replaceAll(/->area\([^)]*\)/g, ""))
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("the list of Pages starts short and leaves out what has an Area", async ({ page, site }) => {
      await toList(page, site)
      await expect(links(page)).toHaveCount(4)
      await expect(folder(page, "Aktuelles")).toHaveCount(0)
      await expect(rail(page).getByRole("link", { name: "Zur Liste „Aktuelles“" }), "The Page that lists the news leads to their Area.").toHaveAttribute("href", "#/bereich/neuigkeit")
      expect(await page.evaluate(() => document.documentElement.scrollHeight)).toBeLessThan(1200)
    })

    test("202 pieces of news stand in one list, and a person who comes back finds their place in it", async ({ page, site }, info) => {
      await logIn(page, site)
      const news = page.getByRole("list", { name: "Aktuelles" }).getByRole("listitem")
      await go(page, "Aktuelles")
      await expect(news).toHaveCount(NEWS + 2)
      await expect(news.nth(1)).toContainText("Meldung 1")
      await expect(news.nth(1)).toContainText(dayOf(1).split("-").toReversed().join("."))

      await news.nth(150).scrollIntoViewIfNeeded()
      const at = await page.evaluate(() => window.scrollY)
      expect(at).toBeGreaterThan(3000)
      await news.nth(150).getByRole("link").click()
      await expect(card(page)).toBeVisible()
      expect(await page.evaluate(() => window.scrollY), "A Page opens at its top.").toBe(0)
      await leave(page)
      await expect(news.nth(150)).toBeInViewport()
      info.annotations.push({ type: "measured", description: `${width} px: back at ${await page.evaluate(() => window.scrollY)} px of ${at}` })
    })

    test("a deep Page is one search away, and the list shows the way to it", async ({ page, site }) => {
      await toList(page, site)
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

      // Whoever goes back finds their place again, and can fold it away.
      await leave(page)
      await expect(search(page)).toHaveValue("")
      await expect(row(page, "Klasse 7c")).toBeVisible()
      await expect(folder(page, "Jahrgang 7")).toHaveAttribute("aria-expanded", "true")
      await expect(folder(page, "Jahrgang 8")).toHaveAttribute("aria-expanded", "false")
      await folder(page, "Schule").click()
      await expect(row(page, "Klasse 7c")).toHaveCount(0)
    })

    test("news are found by the date the list shows, typed as a year, a month or a day", async ({ page, site }) => {
      await logIn(page, site)
      await go(page, "Aktuelles")
      const days = Array.from({ length: NEWS }, (_, number) => dayOf(number))
      const [day = "", month = "", year = ""] = (days.find((date) => date.startsWith("2025-05-")) ?? "").split("-").toReversed()
      const box = page.getByRole("searchbox", { name: "Aktuelles durchsuchen" })
      const found = page.getByRole("status").filter({ hasText: " von " })

      await box.fill(year)
      await expect(found).toHaveText(`${days.filter((date) => date.startsWith(year)).length} von ${NEWS + 2}`)
      await box.fill(`${month}.${year}`)
      await expect(found).toHaveText(`${days.filter((date) => date.startsWith(`${year}-${month}`)).length} von ${NEWS + 2}`)
      await box.fill(`${day}.${month}.${year}`)
      await expect(found).toHaveText(`1 von ${NEWS + 2}`)
      const only = page.getByRole("list", { name: "Aktuelles" }).getByRole("link")
      await expect(only).toContainText(`${day}.${month}.${year}`)
      await only.click()
      await expect(card(page)).toBeVisible()
      await leave(page)
      await expect(box, "What was looked for stays while a person looks through what was found.").toHaveValue(`${day}.${month}.${year}`)
    })

    test("numbers count as a person counts, and the browser remembers an opened folder", async ({ page, site }) => {
      await toList(page, site)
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

    test("an old piece of news with a draft is one press away", async ({ page, site }) => {
      await logIn(page, site)
      await go(page, "Aktuelles")
      await expect(page.getByRole("button", { name: "Entwürfe" })).toHaveCount(0)
      await page.getByRole("searchbox", { name: "Aktuelles durchsuchen" }).fill("meldung 150")
      await page.getByRole("link", { name: "Meldung 150" }).click()
      await card(page).getByRole("textbox", { name: "Titel (Pflichtfeld)" }).fill("Meldung aus dem Archiv")
      await expect(page.getByText("Gespeichert")).toBeVisible()
      await leave(page)
      await page.reload()
      await page.getByRole("button", { name: "Entwürfe" }).click()
      await expect(page.getByRole("list", { name: "Aktuelles" }).getByRole("listitem")).toHaveText([/^Meldung 150.*Geändert, noch nicht online$/])
    })

    test("without an Area, news stand among the Pages with their date, 20 at first and without handles", async ({ page, site }) => {
      await withoutAreas(site)
      await toList(page, site)
      await expect(folder(page, "Aktuelles")).toHaveAccessibleName("202 Seiten in „Aktuelles“")
      await unfold(page, "Aktuelles")
      const news = links(page).filter({ hasText: /\d\d\.\d\d\.\d{4}/ })
      await expect(news).toHaveCount(20)
      await expect(news.nth(1)).toContainText("20.12.2026")
      await expect(rail(page).getByRole("button", { name: /^Meldung \d+ verschieben$/ })).toHaveCount(0)

      // The one opened last shows though it is old.
      await search(page).fill("meldung 150")
      await search(page).press("Enter")
      await expect(card(page).getByRole("heading", { name: "Meldung 150" })).toBeVisible()
      await leave(page)
      await expect(news).toHaveCount(21)
      await rail(page).getByRole("button", { name: "181 ältere zeigen" }).click()
      await expect(news).toHaveCount(202)
    })

    test("quick arrow keys each move a Page one place in a list that scrolls", async ({ page, site }) => {
      await toList(page, site)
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
      await toList(page, site)
      await search(page).focus()
      await page.keyboard.press("Tab")
      await expect(row(page, "Startseite Backstube Möwe")).toBeFocused()
      await page.keyboard.press("Tab")
      await expect(row(page, "Aktuelles")).toBeFocused()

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
      await toList(page, site)
      await search(page).fill("heft 3")
      await row(page, "Heft 3 publikationen").click()
      await openSettings(page)
      const place = card(page).getByRole("combobox", { name: "Liegt unter" })
      await expect(place).toHaveValue("publikationen")

      // Beside an open Page a new one starts where that lies.
      await page.goto(`${site.url}/panel/#/seiten/neu/publikationen/heft-3`)
      await expect(page.getByRole("combobox", { name: "Liegt unter" })).toHaveValue("publikationen")
      await page.getByRole("textbox", { name: "Titel" }).fill("Heft 31")
      await page.getByRole("button", { name: "Weiter" }).click()
      // On a phone the new Page opens in its first Section, and the bar alone says what it is called.
      await expect(page.getByRole("banner")).toContainText("Heft 31")
      await openSettings(page)
      await place.focus()
      await expect(page.getByRole("option", { name: "Oberste Ebene" })).toBeVisible()
      await expect(page.getByRole("option", { name: /^Meldung/ }), "Nothing lies under a piece of news.").toHaveCount(0)
      await place.fill("jahrgang 1")
      const places = page.getByRole("listbox").getByRole("option")
      await expect(places).toHaveText([10, 11, 12, 13].map((year) => `Jahrgang ${year}Schule › Jahrgänge`))
      await place.fill("publi")
      await page.keyboard.press("ArrowDown")
      await page.keyboard.press("Enter")
      await expect(places).toHaveCount(0)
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
  await toList(page, site)
  await folder(page, "Schule").click()
  await expect(row(page, "Jahrgänge")).toBeVisible()
  await folder(page, "Schule").click()
  await expect(row(page, "Jahrgänge")).toHaveCount(0)
})
