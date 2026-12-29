import { mkdir } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, go, KURS, leave, openPage, openSettings, PASSWORD, places, reportOf, type Site, test } from "./site.ts"

// The panel's frame: the start page, the Areas the Schema declares, the rail and the phone's tabs, and the way
// back from an open record. With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const BEN = "ben@backstube-moewe.test"
const BENS_PASSWORD = "Roggen und Dinkel 42"

const logIn = async (page: Page, site: Site, email = EMAIL, password = PASSWORD) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(email)
  await page.getByLabel("Passwort").fill(password)
  await page.getByRole("button", { name: "Anmelden" }).click()
  if (email === EMAIL) await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}

const shot = async (page: Page, name: string) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots === undefined) return
  const width = page.viewportSize()?.width
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme })
    await page.screenshot({ path: `${shots}/${name}-${width}-${colorScheme}.png` })
  }
  await page.emulateMedia({ colorScheme: null })
}

const main = (page: Page) => page.getByRole("main")
const list = (page: Page, name: string) => main(page).getByRole("list", { name, exact: true })
const card = (page: Page) => page.getByRole("region", { name: "Formular" })

/** A day some days from now, as Content stores it. */
const day = (ahead: number) => new Date(Date.now() + ahead * 86_400_000).toLocaleDateString("sv-SE", { timeZone: "Europe/Berlin" })

const event = async (site: Site, slug: string, letter: string, title: string, start: string, ende: string | null = null) => {
  await mkdir(join(site.root, "content/termine", slug), { recursive: true })
  await site.write(`content/termine/${slug}/page.json`, JSON.stringify({ format: 2, id: `pg_01JFQ9TERM00000000000000${letter}0`, template: "termin", status: "listed", fields: { title, start, ende } }))
}

/** How far the page can be scrolled sideways, and what a finger can press that is under 44 px high. */
const forAThumb = (page: Page) =>
  page.evaluate(() => ({
    sideways: document.documentElement.scrollWidth - window.innerWidth,
    small: [...document.querySelectorAll<HTMLElement>("main :is(a, button, summary, input:not([type=file])), nav :is(a, button)")]
      // A box is ticked by a press anywhere on its label.
      .map((element) => element.closest<HTMLElement>("label") ?? element)
      .filter((element) => element.checkVisibility() && element.getBoundingClientRect().height < 43.5)
      .map((element) => `${element.textContent?.trim() || element.getAttribute("aria-label")}: ${Math.round(element.getBoundingClientRect().height)}`),
  }))

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 }, ...(width === 390 ? { hasTouch: true, isMobile: true } : {}) })

    test.describe("on a Site with Areas", () => {
      test.use({ fixture: "starter" })

      test("one press starts a piece of news: its title waits for the first letter", async ({ page, site }) => {
        await logIn(page, site)
        await expect(main(page).getByRole("heading", { level: 1 })).toHaveText(/^Guten (Morgen|Tag|Abend)\. Was steht an\?$/)
        await shot(page, "start")
        await list(page, "Was steht an?").getByRole("link", { name: "Neuigkeit schreiben" }).click()
        await expect(page.getByRole("textbox", { name: "Titel" })).toBeFocused()
        await page.keyboard.type("Der Ofen ist repariert")
        await shot(page, "neue-neuigkeit")
        await page.keyboard.press("Enter")
        // On a phone the new Page opens in its first Section, and the bar alone says what it is called.
        await expect(page.getByRole("banner")).toContainText("Der Ofen ist repariert")

        // It is in its list, and on the start page of whoever comes back later.
        await leave(page)
        await expect(page).toHaveURL(/#\/bereich\/neuigkeit$/)
        await expect(list(page, "Aktuelles").getByRole("listitem").first()).toHaveText(/^Der Ofen ist repariert.*Entwurf$/)
        await page.goto(`${site.url}/panel/`)
        const waiting = list(page, "Noch nicht online").getByRole("link", { name: "Der Ofen ist repariert" })
        await expect(waiting).toContainText("Neuigkeit, von dir, heute")
        await waiting.click()
        await expect(card(page).getByRole("heading", { name: "Der Ofen ist repariert" })).toBeVisible()
      })

      test("the same event next year gets an address of its own, and nobody is asked for one", async ({ page, site }) => {
        await logIn(page, site)
        await list(page, "Was steht an?").getByRole("link", { name: "Neuer Termin" }).click()
        await expect(page.getByRole("textbox", { name: "Titel" })).toBeFocused()
        await page.keyboard.type("Hoffest")
        await page.keyboard.press("Enter")
        await expect(card(page).getByRole("heading", { name: "Hoffest" })).toBeVisible()
        await openSettings(page)
        await expect(card(page).getByRole("textbox", { name: "Adresse", exact: true })).toHaveValue("hoffest-2")
      })

      test("events to come stand first, the next one on top, and an event stays through its last day", async ({ page, site }) => {
        await event(site, "markt", "A", "Markt seit Wochen", `${day(-20)}T09:00`, day(0))
        await event(site, "gestern", "B", "Gestern war was", `${day(-1)}T09:00`)
        await event(site, "frueher", "C", "Backtag von früher", "2023-05-04T09:00")
        await event(site, "morgen", "D", "Morgen ist was", `${day(1)}T09:00`)
        await logIn(page, site)
        await expect(list(page, "Nächste Termine").getByRole("listitem").first()).toContainText("Markt seit Wochen")
        await go(page, "Termine")
        await expect(list(page, "Kommen noch").getByRole("listitem").nth(0)).toContainText("Markt seit Wochen")
        await expect(list(page, "Kommen noch").getByRole("listitem").nth(1)).toContainText("Morgen ist was")
        await expect(list(page, "Vorbei").getByRole("listitem")).toContainText(["Gestern war was", "Backtag von früher"])
        await shot(page, "termine")

        await main(page).getByRole("searchbox").fill("2023")
        await expect(main(page).getByRole("listitem")).toHaveText([/^4MaiBacktag von früherDo\., 4\. Mai 2023, 09:00 Uhr/])
      })

      test("the start page says who has what in work and who changed what, and a colleague's new Page opens as their draft", async ({ page, site, browser }) => {
        await site.createEditor(BEN, BENS_PASSWORD)
        const ben = await (await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: "de-DE" })).newPage()
        await logIn(ben, site, BEN, BENS_PASSWORD)
        await go(ben, "Aktuelles")
        await main(ben).getByRole("link", { name: "Neuigkeit schreiben" }).click()
        await expect(ben.getByRole("textbox", { name: "Titel" })).toBeFocused()
        await ben.keyboard.type("Bens Neuigkeit")
        await ben.keyboard.press("Enter")
        await expect(card(ben)).toBeVisible()
        await openPage(ben, "Termine", true)
        await card(ben).getByRole("textbox", { name: "Titel (Pflichtfeld)" }).fill("Termine und Feste")
        await ben.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
        await expect(ben.getByRole("button", { name: /^Letzte Änderung(en)? zurücknehmen$/ })).toBeVisible()
        await ben.context().close()

        await logIn(page, site)
        const waiting = list(page, "Noch nicht online").getByRole("listitem").filter({ hasText: "Bens Neuigkeit" })
        await expect(waiting).toContainText("Neuigkeit, ben@backstube-moewe.test schreibt gerade")
        const change = list(page, "Zuletzt geändert").getByRole("listitem").first()
        await expect(change).toContainText(/Termine und Feste.*Titel: „Termine und Feste“ statt „Termine“.*ben@backstube-moewe\.test, heute, \d{1,2}:\d\d/)
        await shot(page, "start-team")
        await change.getByRole("link").click()
        await expect(card(page).getByRole("heading", { name: "Termine und Feste" })).toBeVisible()

        await go(page, "Aktuelles")
        await main(page).getByRole("button", { name: "Entwürfe" }).click()
        await expect(list(page, "Aktuelles").getByRole("listitem")).toHaveText([/^Bens Neuigkeit.*Entwurf von ben@backstube-moewe.test$/])
        await list(page, "Aktuelles").getByRole("link", { name: "Bens Neuigkeit" }).click()
        await expect(main(page).getByRole("heading", { name: "Neue Seite von ben@backstube-moewe.test" })).toBeVisible()
      })

      test("Pages hardly anyone opens fold away, and a section starts a new Page in itself", async ({ page, site }) => {
        for (const [path, letter, title, status] of [["impressum", "A", "Impressum", "listed"], ["404", "B", "Nicht gefunden", "unlisted"], ["backstube", "C", "Backstube", "listed"], ["backstube/team", "D", "Team", "listed"]] as const) {
          await mkdir(join(site.root, "content", path), { recursive: true })
          await site.write(`content/${path}/page.json`, JSON.stringify({ format: 2, id: `pg_01JFQ9SE1TE0000000000000${letter}0`, template: "seite", status, fields: { title } }))
        }
        await logIn(page, site)
        await go(page, "Seiten")
        const tree = page.getByRole("navigation", { name: "Seiten" })
        await expect(tree.getByRole("link", { name: "Startseite" })).toBeVisible()
        await expect(tree.getByRole("link", { name: "Impressum" })).toBeHidden()
        await tree.getByText("Impressum und Hinweis bei falscher Adresse").click()
        await expect(tree.getByRole("link", { name: "Impressum" })).toBeVisible()
        await expect(tree.getByRole("link", { name: "Hinweis bei falscher Adresse Nicht gefunden" })).toBeVisible()
        await shot(page, "seiten")

        await tree.getByRole("button", { name: "in „Backstube“" }).click()
        await tree.getByRole("link", { name: "+ Neue Seite unter „Backstube“" }).click()
        await expect(page.getByRole("combobox", { name: "Liegt unter" })).toHaveValue("Backstube")
      })

      test("every place is one press away, by the names the Schema and the Site give", async ({ page, site }) => {
        await logIn(page, site)
        const brand = page.getByRole("link", { name: "Backstube Möwe" })
        await expect(brand.locator("img")).toHaveAttribute("src", /^\/assets\/icon\.[0-9a-f]+\.svg$/)
        await expect.poll(() => brand.locator("img").evaluate((img: HTMLImageElement) => img.naturalWidth)).toBeGreaterThan(0)
        for (const [name, heading] of [["Aktuelles", "Aktuelles"], ["Termine", "Termine"], ["Seiten", "Seiten"], ["Dokumente", "Dokumente"], ["Fotos", "Fotos"], ["Anfragen", "Anfragen"], ["Zugang", "Team und Zugang"]] as const) {
          await go(page, name)
          await expect(main(page).getByRole("heading", { level: 1, name: heading, exact: true })).toBeVisible()
          if (width === 390) expect(await forAThumb(page), name).toEqual({ sideways: 0, small: [] })
        }
        await go(page, "Name und Kontakt")
        await expect(card(page).getByRole("textbox", { name: "Telefon" })).toBeVisible()
      })

      if (width === 390)
        test("the tabs hold the first two Areas around one large plus, and go while a record is open", async ({ page, site }) => {
          await logIn(page, site)
          expect(await forAThumb(page)).toEqual({ sideways: 0, small: [] })
          await expect(places(page).getByRole("link")).toHaveText(["Start", "Termine", "", "Aktuelles"])
          await places(page).getByRole("link", { name: "Neuer Termin" }).tap()
          await expect(page.getByRole("textbox", { name: "Titel" })).toBeFocused()
          await openPage(page, "Startseite")
          await expect(card(page)).toBeVisible()
          await expect(places(page)).toHaveCount(0)
        })
    })

    test.describe("on a Site without Areas", () => {
      test("the start page leads to the Pages and to the home Page, and asks for nothing a small Site lacks", async ({ page, site }) => {
        await logIn(page, site)
        await expect(list(page, "Was steht an?").getByRole("link")).toHaveText(["Startseite ändern", "Dokument austauschen"])
        await expect(list(page, "Seiten").getByRole("listitem")).toContainText(["Startseite", "Neu in der Backstube", "Über die Backstube", "Kontakt", "Stollen", "Termine"])
        await expect(main(page).getByText("Alles ist online.")).toBeVisible()
        await expect(page.getByRole("link", { name: "Anfragen" }), "The Site has no form.").toHaveCount(0)
        await shot(page, "start-ohne-bereiche")
        await list(page, "Was steht an?").getByRole("link", { name: "Startseite ändern" }).click()
        await expect(card(page).getByRole("heading", { name: "Backstube Möwe – Brot & Kuchen" })).toBeVisible()
      })

      test("the addresses that mails and Assistants link to still open their screens", async ({ page, site }) => {
        await reportOf(site, {})
        await logIn(page, site)
        for (const [hash, heading] of [["medien", "Fotos"], ["nachrichten", "Anfragen"], ["geplant", "Geplante Änderungen"], ["seiten/neu", "Neue Seite"], ["konten", "Team"], ["server", "Technik"], ["anmeldung", "Team und Zugang"], ["passwort", "Team und Zugang"], ["assistenten", "KI-Assistenten"], [`seiten/${KURS}`, "Brotbackkurs"]] as const) {
          await page.goto(`${site.url}/panel/#/${hash}`)
          await expect(main(page).getByRole("heading", { level: 1, name: heading, exact: true })).toBeVisible()
        }
        await page.goto(`${site.url}/panel/#/passwort`)
        await expect(main(page).getByLabel("Bisheriges Passwort")).toBeVisible()
        await page.goto(`${site.url}/panel/#/anmeldung`)
        await expect(main(page).getByRole("heading", { name: "Code vom Handy" })).toBeVisible()
        await expect(main(page).getByLabel("Bisheriges Passwort")).toHaveCount(0)
      })
    })
  })
}

test("on a wide screen the bar stays while the page scrolls, and the card scrolls in itself", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  await expect(card(page)).toBeVisible()
  await page.setViewportSize({ width: 1440, height: 500 })
  await page.mouse.move(700, 400)
  await page.mouse.wheel(0, 400)
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(100)
  for (const name of ["Veröffentlichen", "Schritt zurück"]) await expect(page.getByRole("button", { name, exact: true })).toBeInViewport({ ratio: 1 })
  await expect(page.getByRole("link", { name: "Seiten" }).first()).toBeInViewport({ ratio: 1 })
  const last = card(page).getByRole("textbox", { name: "E-Mail", exact: true })
  await expect(last).not.toBeInViewport()
  const before = await page.evaluate(() => window.scrollY)
  await page.mouse.move(1300, 400)
  await page.mouse.wheel(0, 300)
  await expect.poll(() => page.locator(".ws-card").evaluate((element) => element.scrollTop)).toBeGreaterThan(100)
  expect(await page.evaluate(() => window.scrollY)).toBe(before)
})

test("while a Page is open on a narrower window, the rail keeps its icons and their names", async ({ page, site }) => {
  await page.setViewportSize({ width: 1100, height: 800 })
  await logIn(page, site)
  const seiten = places(page).getByRole("link", { name: "Seiten" })
  expect((await seiten.boundingBox())?.width).toBeGreaterThan(150)
  await openPage(page, "Kontakt")
  await expect(card(page)).toBeVisible()
  expect((await seiten.boundingBox())?.width).toBeLessThan(60)
  await seiten.click()
  await expect(page).toHaveURL(/#\/seiten$/)
})
