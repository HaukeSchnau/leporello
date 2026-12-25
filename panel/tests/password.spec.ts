import type { Browser, Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test, unfold } from "./site.ts"

const NEW_PASSWORD = "Dinkelbrot am Morgen"

const logIn = async (page: Page, site: Site, password: string) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort", { exact: true }).fill(password)
  await page.getByRole("button", { name: "Anmelden" }).click()
}

const rail = (page: Page) => page.getByRole("navigation", { name: "Seiten" })

/** Another device of the same person: a fresh context, so no cookie is shared. */
const device = async (browser: Browser, width: number) => (await browser.newContext({ viewport: { width, height: 900 }, locale: "de-DE" })).newPage()

for (const width of [390, 1440]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("Passwort vergessen: the mailed link sets a new password and logs in", async ({ page, site }) => {
      await page.goto(`${site.url}/panel/`)
      await page.getByRole("link", { name: "Passwort vergessen?" }).click()
      await expect(page.getByRole("heading", { name: "Passwort vergessen" })).toBeVisible()
      await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
      await page.getByRole("button", { name: "Link anfordern" }).click()
      await expect(page.getByRole("status")).toContainText(`Wenn es für ${EMAIL} ein Konto gibt, ist eine E-Mail mit einem Link unterwegs.`)

      const [mail] = await site.mails(1)
      expect(mail?.to).toEqual([EMAIL])
      // The link names the Site's canonical host from its config, not the localhost the browser used.
      const link = /https:\/\/backstube-moewe\.test\/panel\/(#\/neues-passwort\/[A-Za-z0-9_-]{43})/.exec(mail?.text ?? "")
      expect(link, mail?.text).not.toBeNull()

      await page.goto(`${site.url}/panel/${link?.[1]}`)
      await expect(page.getByRole("heading", { name: "Neues Passwort" })).toBeVisible()
      await page.getByLabel("Neues Passwort").fill(NEW_PASSWORD)
      await page.getByRole("button", { name: "Passwort speichern" }).click()
      // A new password is the password alone: Anna's code still follows it.
      await site.secondFactor(page)
      await expect(rail(page).getByRole("link", { name: "Termine" })).toBeVisible()
      expect(new URL(page.url()).hash).not.toContain("neues-passwort")

      await rail(page).getByRole("button", { name: "Abmelden" }).click()
      await logIn(page, site, PASSWORD)
      await expect(page.getByRole("alert")).toContainText("E-Mail-Adresse oder Passwort stimmt nicht.")
      await page.getByLabel("Passwort", { exact: true }).fill(NEW_PASSWORD)
      await page.getByRole("button", { name: "Anmelden" }).click()
      await site.secondFactor(page)
      await expect(rail(page).getByRole("link", { name: "Termine" })).toBeVisible()

      await page.goto(`${site.url}/panel/${link?.[1]}`)
      await page.getByLabel("Neues Passwort").fill("Noch ein neues Passwort")
      await page.getByRole("button", { name: "Passwort speichern" }).click()
      await expect(page.getByRole("alert")).toContainText("Dieser Link gilt nicht mehr.")
    })

    test("changing the password while logged in ends the other device's session", async ({ browser, page, site }) => {
      await logIn(page, site, PASSWORD)
      await site.secondFactor(page)
      const phone = await device(browser, width)
      await logIn(phone, site, PASSWORD)
      await site.secondFactor(phone)
      await expect(rail(phone).getByRole("link", { name: "Termine" })).toBeVisible()

      await rail(page).getByRole("link", { name: "Passwort ändern" }).click()
      await expect(page.getByRole("heading", { name: "Passwort ändern" })).toBeVisible()
      await page.getByLabel("Bisheriges Passwort").fill("Ein falsches Passwort")
      await page.getByLabel("Neues Passwort").fill(NEW_PASSWORD)
      await page.getByRole("button", { name: "Passwort ändern" }).click()
      await expect(page.getByRole("alert")).toContainText("Dein bisheriges Passwort stimmt nicht.")
      expect((await phone.request.get(`${site.url}/panel/api/session`)).status(), "A refused change ends nothing.").toBe(200)

      await page.getByLabel("Bisheriges Passwort").fill(PASSWORD)
      await page.getByRole("button", { name: "Passwort ändern" }).click()
      await expect(page.getByRole("status").filter({ hasText: "Dein Passwort ist geändert." })).toBeVisible()

      expect((await phone.request.get(`${site.url}/panel/api/session`)).status()).toBe(401)
      // This device keeps working on its fresh session. A phone shows no rail beside a screen, so back goes through the bar.
      await page.getByRole("banner").getByRole("link", { name: "Leporello" }).click()
      await unfold(page)
      await rail(page).getByRole("link", { name: "Brotbackkurs" }).click()
      await page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true }).fill("Brotbackkurs am Hafen")
      await page.getByRole("button", { name: "Veröffentlichen" }).click()
      await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("Veröffentlicht. Die Seite ist online.")
      await phone.context().close()
    })
  })
}
