import type { Browser, Page } from "@playwright/test"
import { EMAIL, expect, logOut, openPage, openOwn, PASSWORD, places, type Site, test } from "./site.ts"

const NEW_PASSWORD = "Dinkelbrot am Morgen"

const logIn = async (page: Page, site: Site, password: string) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort", { exact: true }).fill(password)
  await page.getByRole("button", { name: "Anmelden", exact: true }).click()
}


/** Another device of the same person: a fresh context, so no cookie is shared. */
const device = async (browser: Browser, width: number) => (await browser.newContext({ viewport: { width, height: 900 }, locale: "de-DE" })).newPage()

test("on a Site that sends no mail, the login says whom to ask, and offers no mail", async ({ page, site }) => {
  const config = "releases/test/site/config.php"
  await site.write(config, (await site.read(config)).replace(/'smtp' => \[[^\]]*\],/, ""))
  await page.goto(`${site.url}/panel/`)
  await page.getByRole("link", { name: "Passwort vergessen?" }).click()
  await expect(page.getByText("Frag jemanden, der bei euch die Zugänge verwaltet.")).toBeVisible()
  await expect(page.getByLabel("E-Mail-Adresse")).toHaveCount(0)
  await expect(page.getByText(EMAIL), "It names nobody who has an account.").toHaveCount(0)
  for (const width of [1440, 390]) {
    await page.setViewportSize({ width, height: 900 })
    for (const colorScheme of ["light", "dark"] as const) {
      await page.emulateMedia({ colorScheme })
      if (process.env.LEPORELLO_SHOTS !== undefined) await page.screenshot({ path: `${process.env.LEPORELLO_SHOTS}/passwort-vergessen-${width}-${colorScheme}.png` })
    }
  }
})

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
      await expect(page.getByRole("heading", { name: "Neues Passwort", exact: true })).toBeVisible()
      await page.getByLabel("Neues Passwort").fill(NEW_PASSWORD)
      await page.getByRole("button", { name: "Passwort speichern" }).click()
      // A new password is the password alone: Anna's code still follows it.
      await site.secondFactor(page)
      await expect(places(page)).toBeVisible()
      expect(new URL(page.url()).hash).not.toContain("neues-passwort")

      await logOut(page)
      await logIn(page, site, PASSWORD)
      await expect(page.getByRole("alert")).toContainText("E-Mail-Adresse oder Passwort stimmt nicht.")
      await page.getByLabel("Passwort", { exact: true }).fill(NEW_PASSWORD)
      await page.getByRole("button", { name: "Anmelden", exact: true }).click()
      await site.secondFactor(page)
      await expect(places(page)).toBeVisible()

      await page.goto(`${site.url}/panel/${link?.[1]}`)
      await expect(page.getByRole("alert")).toContainText("Dieser Link gilt nicht mehr")
    })

    test("changing the password while logged in ends the other device's session", async ({ browser, page, site }) => {
      await logIn(page, site, PASSWORD)
      await site.secondFactor(page)
      const phone = await device(browser, width)
      await logIn(phone, site, PASSWORD)
      await site.secondFactor(phone)
      await expect(places(phone)).toBeVisible()

      await openOwn(page, "Passwort ändern")
      await page.getByLabel("Bisheriges Passwort").fill("Ein falsches Passwort")
      await page.getByLabel("Neues Passwort").fill(NEW_PASSWORD)
      await page.getByRole("button", { name: "Passwort ändern" }).click()
      await expect(page.getByRole("alert")).toContainText("Dein bisheriges Passwort stimmt nicht.")
      expect((await phone.request.get(`${site.url}/panel/api/session`)).status(), "A refused change ends nothing.").toBe(200)

      await page.getByLabel("Bisheriges Passwort").fill(PASSWORD)
      await page.getByRole("button", { name: "Passwort ändern" }).click()
      await expect(page.getByRole("status").filter({ hasText: "Dein Passwort ist geändert." })).toBeVisible()

      expect((await phone.request.get(`${site.url}/panel/api/session`)).status()).toBe(401)
      // This device keeps working on its fresh session.
      await openPage(page, "Brotbackkurs")
      await page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true }).fill("Brotbackkurs am Hafen")
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("Veröffentlicht. Die Seite ist online.")
      await phone.context().close()
    })
  })
}
