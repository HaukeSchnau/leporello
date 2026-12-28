import type { Browser, Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test, unfold } from "./site.ts"

const BEN = "ben@backstube-moewe.test"
const BENS_PASSWORD = "Roggen und Dinkel 42"

const logIn = async (page: Page, site: Site, email: string, password: string) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(email)
  await page.getByLabel("Passwort").fill(password)
  await page.getByRole("button", { name: "Anmelden" }).click()
  if (email === EMAIL) await site.secondFactor(page)
}

/** A second person on their own device: a fresh context, so no cookie is shared with the first. */
const device = async (browser: Browser, width: number) => (await browser.newContext({ viewport: { width, height: 900 }, locale: "de-DE" })).newPage()

const openAccounts = async (page: Page) => {
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: "Konten" }).click()
  await expect(page.getByRole("heading", { name: "Konten" })).toBeVisible()
}

/** Creates Ben's account on the Konten screen and returns the one-time link the admin hands over. */
const invite = async (page: Page, email: string) => {
  await page.getByRole("textbox", { name: "E-Mail-Adresse" }).fill(email)
  await page.getByRole("button", { name: "Konto anlegen" }).click()
  const link = page.getByRole("textbox", { name: `Link für ${email}` })
  await expect(link).toBeVisible()
  return link.inputValue()
}

const row = (page: Page, email: string) => page.getByRole("listitem").filter({ hasText: email })
const titel = (page: Page) => page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("an admin creates an editor, who logs in and edits but sees no users, settings or tokens", async ({ browser, page, site }) => {
      await logIn(page, site, EMAIL, PASSWORD)
      await openAccounts(page)
      const link = await invite(page, BEN)
      expect(link).toMatch(new RegExp(`^${site.url}/panel/#/willkommen/[A-Za-z0-9_-]{43}$`))
      await expect(row(page, BEN)).toContainText("Eingeladen")
      await expect(page.getByText("Der Link gilt drei Tage und nur einmal.")).toBeVisible()

      const ben = await device(browser, width)
      await ben.goto(link)
      await expect(ben.getByRole("heading", { name: "Willkommen bei Leporello" })).toBeVisible()
      await ben.getByLabel("Neues Passwort").fill(BENS_PASSWORD)
      await ben.getByRole("button", { name: "Passwort speichern" }).click()

      const rail = ben.getByRole("navigation", { name: "Seiten" })
      await expect(rail.getByRole("link", { name: "Termine" })).toBeVisible()
      expect(new URL(ben.url()).hash).not.toContain("willkommen")
      await expect(rail.getByRole("link", { name: "Konten" })).toHaveCount(0)
      for (const word of [/Konten/, /Einstellungen/, /Token/i]) await expect(ben.getByText(word)).toHaveCount(0)

      // Typing the admin screen's address shows an editor nothing of it, and the API refuses its data.
      await ben.goto(`${site.url}/panel/#/konten`)
      await expect(ben.getByText(/^(Wähl links eine Seite aus|Tipp auf die Seite), die du bearbeiten möchtest\.$/)).toBeVisible()
      await expect(ben.getByRole("heading", { name: "Konten" })).toHaveCount(0)
      expect((await ben.request.get(`${site.url}/panel/api/accounts`)).status()).toBe(403)

      await unfold(ben)
      await rail.getByRole("link", { name: "Brotbackkurs" }).click()
      await titel(ben).fill("Brotbackkurs für Kinder")
      await ben.getByRole("button", { name: "Veröffentlichen" }).click()
      await expect(ben.getByRole("status").filter({ has: ben.locator(".dot") })).toContainText("Veröffentlicht. Die Seite ist online.")
      expect(await (await ben.request.get(`${site.url}/termine/brotbackkurs/`)).text()).toContain(">Brotbackkurs für Kinder</h1>")

      await page.reload()
      await expect(row(page, BEN)).toContainText("Aktiv")
      await ben.context().close()
    })

    test("a person says what they are called with their first password, and changes it later", async ({ browser, page, site }) => {
      await logIn(page, site, EMAIL, PASSWORD)
      await openAccounts(page)
      const ben = await device(browser, width)
      await ben.goto(await invite(page, BEN))
      await ben.getByLabel("Dein Name").fill("Ben Otto")
      await ben.getByLabel("Neues Passwort").fill(BENS_PASSWORD)
      await ben.getByRole("button", { name: "Passwort speichern" }).click()
      await ben.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: "Anmeldung" }).click()
      await expect(ben.getByLabel("Dein Name")).toHaveValue("Ben Otto")

      await ben.getByLabel("Dein Name").fill("Ben Krause")
      await ben.keyboard.press("Enter")
      await expect(ben.getByRole("status").filter({ hasText: "Du heißt hier jetzt „Ben Krause“." })).toBeVisible()

      await page.reload()
      await expect(row(page, BEN)).toContainText("Ben Krause")
      await ben.context().close()
    })

    test("disabling an account ends its open sessions at once", async ({ browser, page, site }) => {
      await logIn(page, site, EMAIL, PASSWORD)
      await openAccounts(page)
      const ben = await device(browser, width)
      await ben.goto(await invite(page, BEN))
      await ben.getByLabel("Neues Passwort").fill(BENS_PASSWORD)
      await ben.getByRole("button", { name: "Passwort speichern" }).click()
      await unfold(ben)
      await ben.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: "Brotbackkurs" }).click()
      await expect(titel(ben)).toBeVisible()

      await row(page, BEN).getByRole("button", { name: "Sperren" }).click()
      await expect(row(page, BEN)).toContainText("Gesperrt")
      await expect(page.getByRole("textbox", { name: `Link für ${BEN}` }), "Disabling voided the link, so the screen stops showing it.").toHaveCount(0)

      expect((await ben.request.get(`${site.url}/panel/api/session`)).status()).toBe(401)
      await titel(ben).fill("Brotbackkurs am Hafen")
      await expect(ben.getByRole("button", { name: "Anmelden" })).toBeVisible()
      await expect(ben.getByRole("alert")).toContainText("Melde dich bitte neu an.")

      await ben.getByLabel("E-Mail-Adresse").fill(BEN)
      await ben.getByLabel("Passwort").fill(BENS_PASSWORD)
      await ben.getByRole("button", { name: "Anmelden" }).click()
      await expect(ben.getByRole("alert")).toContainText("E-Mail-Adresse oder Passwort stimmt nicht.")

      await row(page, BEN).getByRole("button", { name: "Freischalten" }).click()
      await expect(row(page, BEN)).toContainText("Aktiv")
      await ben.getByRole("button", { name: "Anmelden" }).click()
      // The Page Ben had open opens again, with nothing of the edit the cut-off session tried to save.
      await expect(titel(ben)).toHaveValue("Brotbackkurs")
      await ben.context().close()
    })
  })
}

test("an admin cannot disable their own account, and a lapsed invitation gets a new link", async ({ page, site }) => {
  await logIn(page, site, EMAIL, PASSWORD)
  await openAccounts(page)
  await expect(row(page, EMAIL)).toContainText("Admin")
  await expect(row(page, EMAIL).getByRole("button", { name: "Sperren" })).toHaveCount(0)

  const first = await invite(page, BEN)
  await page.reload()
  await row(page, BEN).getByRole("button", { name: "Neuer Link" }).click()
  const second = await page.getByRole("textbox", { name: `Link für ${BEN}` }).inputValue()
  expect(second).not.toBe(first)

  await page.goto(first)
  await page.getByLabel("Neues Passwort").fill(BENS_PASSWORD)
  await page.getByRole("button", { name: "Passwort speichern" }).click()
  await expect(page.getByRole("alert")).toContainText("Dieser Link gilt nicht mehr.")
})
