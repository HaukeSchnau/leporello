import type { Page } from "@playwright/test"
import { EMAIL, expect, go, KONTAKT, leave, newPage, openPage, PASSWORD, places, type Site, test, tree } from "./site.ts"

// Who sees a Page, what a new one starts with, and the way to what keeps a draft from going online.

const row = (page: Page, title: string) => tree(page).getByRole("link", { name: title })
const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const visibility = (page: Page) => card(page).getByRole("radiogroup", { name: "Sichtbarkeit" })
const publish = (page: Page) => page.getByRole("button", { name: "Veröffentlichen" })

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}

const home = leave
const answers = async (page: Page, site: Site, path: string) => (await page.request.get(`${site.url}${path}`, { maxRedirects: 0 })).status()

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("an editor takes a Page out of the menu, then offline, and back again", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Kontakt")
      await expect(visibility(page).getByRole("radio", { name: "Öffentlich", exact: true })).toBeChecked()
      await expect(visibility(page)).toContainText("Die Website kann die Seite im Menü, in Listen und in der Suche zeigen.")

      await visibility(page).getByRole("radio", { name: "Nur über Links" }).check()
      await expect(visibility(page)).toContainText("Besucher brauchen einen Link oder die Adresse.")
      await expect(status(page)).toContainText("1 Änderung, nicht veröffentlicht")
      await publish(page).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      expect(await answers(page, site, "/kontakt/")).toBe(200)
      expect(await (await page.request.get(`${site.url}/`)).text()).not.toContain('href="/kontakt/"')

      await visibility(page).getByRole("radio", { name: "Nur über Links" }).focus()
      await page.keyboard.press("ArrowRight")
      await expect(visibility(page).getByRole("radio", { name: "Nicht öffentlich" })).toBeChecked()
      await publish(page).click()
      await expect(status(page)).toContainText("Veröffentlicht. Besucher sehen die Seite nicht.")
      expect(await answers(page, site, "/kontakt/")).toBe(404)

      await page.getByRole("button", { name: "1 Änderung rückgängig machen" }).click()
      const asks = page.getByRole("dialog", { name: "Veröffentlichung zurücknehmen?" })
      await expect(asks.getByRole("listitem")).toHaveText(["Sichtbarkeit"])
      await asks.getByRole("button", { name: "Ja, zurücknehmen" }).click()
      await expect(status(page)).toContainText("Rückgängig gemacht.")
      expect(await answers(page, site, "/kontakt/")).toBe(200)
      await home(page)
      await expect(row(page, "Kontakt")).toContainText("Nur über Links")
    })

    test("where the Template lets the search find unlisted Pages, the choice says so", async ({ page, site }) => {
      const schema = "releases/test/site/schema.php"
      await site.write(schema, (await site.read(schema)).replace("Template::make('termin', 'Termin')->", "Template::make('termin', 'Termin')->search(unlisted: true)->"))
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      await visibility(page).getByRole("radio", { name: "Nur über Links" }).check()
      await expect(visibility(page)).toContainText("Die Seite ist online und die Suche findet sie, sie fehlt aber im Menü und in Listen.")

      await home(page)
      await openPage(page, "Kontakt")
      await visibility(page).getByRole("radio", { name: "Nur über Links" }).check()
      await expect(visibility(page)).toContainText("fehlt aber im Menü, in Listen und in der Suche")
    })

    test("the panel says that the Pages below stay online, and the start page has no choice", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Termine")
      await visibility(page).getByRole("radio", { name: "Nicht öffentlich" }).check()
      await expect(visibility(page)).toContainText("Die Seite darunter bleibt online.")
      await publish(page).click()
      await expect(status(page)).toContainText("Besucher sehen die Seite nicht.")
      expect([await answers(page, site, "/termine/"), await answers(page, site, "/termine/brotbackkurs/")]).toEqual([404, 200])
      await home(page)
      await expect(row(page, "Termine")).toContainText("Nicht öffentlich")

      await openPage(page, "Backstube Möwe")
      await expect(card(page)).toBeVisible()
      await expect(visibility(page)).toHaveCount(0)
    })

    test("a colleague's other choice shows both by name", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Kontakt")
      await visibility(page).getByRole("radio", { name: "Nicht öffentlich" }).check()
      await expect(status(page)).toContainText("Gespeichert")
      await site.publishAsColleague(KONTAKT, { $status: ["listed", "unlisted"] })
      await publish(page).click()

      const asks = page.getByRole("region", { name: "Inzwischen online geändert" })
      await expect(asks.getByRole("radiogroup", { name: "Sichtbarkeit" })).toContainText("Nur über Links")
      await expect(asks.getByRole("radiogroup", { name: "Sichtbarkeit" })).toContainText("Nicht öffentlich")
    })

    test("what is missing is named in the bar, and a press goes there, into a folded list entry too", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      const ablauf = card(page).getByRole("group", { name: "Ablauf" })
      const step = ablauf.getByRole("textbox", { name: "Schritt (Pflichtfeld)" }).nth(1)
      await step.fill("")
      await expect(publish(page)).toBeDisabled()
      await page.evaluate(() => window.scrollTo(0, 0))
      await card(page).getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true }).focus()

      await page.getByRole("button", { name: "„Ablauf, Eintrag 2: Schritt“ fehlt noch" }).click()
      await expect(step).toBeFocused()
      await expect(step).toBeInViewport({ ratio: 1 })
      await page.keyboard.type("Brote backen")
      await expect(publish(page)).toBeEnabled({ timeout: 10_000 })

      await card(page).getByRole("textbox", { name: "Adresse", exact: true }).fill("Brot kurs")
      await page.getByRole("button", { name: "„Adresse“ stimmt noch nicht" }).click()
      await expect(card(page).getByRole("textbox", { name: "Adresse", exact: true })).toBeFocused()
    })
  })

  test.describe(`on the starter Site at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 }, fixture: "starter" })

    test("a new piece of news lies where news lie and starts with today", async ({ page, site }) => {
      await logIn(page, site)
      await newPage(page)
      await expect(page.getByRole("combobox", { name: "Vorlage" }).getByRole("option"), "What has an Area starts there.").toHaveText(["Seite"])
      await go(page, "Aktuelles")
      await page.getByRole("main").getByRole("link", { name: "Neuigkeit schreiben" }).click()
      await expect(page.getByRole("textbox", { name: "Titel" })).toBeFocused()
      await page.keyboard.type("Hoffest")
      await page.keyboard.press("Enter")
      const today = new Intl.DateTimeFormat("sv-SE", { timeZone: "Europe/Berlin" }).format(new Date())
      await expect(card(page).getByLabel("Datum (Pflichtfeld)")).toHaveValue(today)
      await publish(page).click()
      await expect(status(page)).toContainText("Die Seite ist online.")
      expect(await answers(page, site, "/aktuelles/hoffest/")).toBe(200)
    })

    test("a new Page without Sections is sent to where the first one is added", async ({ page, site }) => {
      await logIn(page, site)
      await newPage(page)
      await page.getByRole("textbox", { name: "Titel" }).fill("Anfahrt")
      await page.getByRole("button", { name: "Anlegen" }).click()
      await page.getByRole("button", { name: "„Inhalt“ fehlt noch" }).click()
      await expect(page.getByRole("button", { name: "Abschnitt hinzufügen" })).toBeFocused()
      await page.keyboard.press("Enter")
      await page.getByRole("menuitem", { name: /^Text/ }).click()
      // The new Section's own required text is next.
      await page.getByRole("button", { name: /Text“ fehlt noch$/ }).click()
      await expect(card(page).locator('[contenteditable="true"]')).toBeFocused()
    })
  })
}

test.describe("on the starter Site", () => {
  test.use({ fixture: "starter" })

  test("a new Page keeps its Sections when it is left, opened again, changed and published", async ({ page, site }) => {
    await logIn(page, site)
    await page.getByRole("link", { name: "+ Neue Seite" }).click()
    await page.getByRole("textbox", { name: "Titel" }).fill("Anfahrt")
    await page.getByRole("button", { name: "Anlegen" }).click()
    await visibility(page).getByRole("radio", { name: "Nicht öffentlich" }).check()
    await page.getByRole("button", { name: "Abschnitt hinzufügen" }).click()
    await page.getByRole("menuitem", { name: /^Text/ }).click()
    await card(page).locator('[contenteditable="true"]').fill("Mit dem Bus bis zum Hafen.")
    await expect(status(page)).toContainText("Gespeichert")

    await home(page)
    await row(page, "Aktuelles").click()
    await expect(card(page).getByRole("heading", { name: "Aktuelles" })).toBeVisible()
    await home(page)
    await row(page, "Anfahrt").click()
    await visibility(page).getByRole("radio", { name: "Öffentlich", exact: true }).check()
    await expect(status(page)).toContainText("Gespeichert")
    await expect(page.frameLocator("iframe").first().getByText("Mit dem Bus bis zum Hafen.")).toBeVisible()
    await publish(page).click()

    await expect(status(page)).toContainText("Die Seite ist online.")
    expect(await (await page.request.get(`${site.url}/anfahrt/`)).text()).toContain("Mit dem Bus bis zum Hafen.")
  })
})
