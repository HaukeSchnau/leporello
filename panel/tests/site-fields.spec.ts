import type { Page } from "@playwright/test"
import { EMAIL, expect, go, openPage, PASSWORD, places, type Site, test } from "./site.ts"

// The Site Fields, what every Page shows and none owns, on the starter Site: found under the name the Schema gives them, edited
// with the home Page as the preview, and reached by a click on one in any Page's preview. With
// LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const form = (page: Page) => page.getByRole("region", { name: "Formular" })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const preview = (page: Page) => page.frameLocator('iframe[title="Vorschau der Seite"]')
const phone = (page: Page) => form(page).getByRole("textbox", { name: "Telefon" })

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}

const shot = async (page: Page, name: string, width: number) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots !== undefined) await page.screenshot({ path: `${shots}/${name}-${width}.png` })
}

test.use({ fixture: "starter" })

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("the phone number has a place of its own, and once published every Page shows it", async ({ page, site }) => {
      await logIn(page, site)
      await shot(page, "site-rail", width)
      await go(page, "Name und Kontakt")

      await expect(form(page).getByRole("heading", { name: "Name und Kontakt" })).toBeVisible()
      await expect(form(page).getByLabel("Liegt unter")).toHaveCount(0)
      await expect(page.getByRole("button", { name: "Seite löschen" })).toHaveCount(0)
      await phone(page).fill("+49 4651 111111")
      await expect(status(page)).toContainText("Gespeichert: 1 Änderung")
      await expect(preview(page).locator("footer")).toContainText("+49 4651 111111")
      await expect(preview(page).getByRole("heading", { level: 1 })).toBeVisible()
      await shot(page, "site-draft", width)

      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status(page)).toContainText("Veröffentlicht. Alle Seiten zeigen es so.")
      for (const path of ["/", "/termine/", "/en/"]) expect(await (await page.request.get(`${site.url}${path}`)).text()).toContain("+49 4651 111111")

      await page.getByRole("button", { name: /^Letzte Änderung(en)? zurücknehmen$/ }).click()
      const asks = page.getByRole("dialog", { name: /^Letzte Änderung(en)? zurücknehmen\?$/ })
      await expect(asks).toContainText("Du hast „Name und Kontakt“ heute, ")
      await asks.getByRole("button", { name: "Ja, zurücknehmen" }).click()
      await expect(status(page)).toContainText("Zurückgenommen. Alle Seiten sind wieder wie vorher.")
      expect(await (await page.request.get(`${site.url}/termine/`)).text()).toContain("+49 4651 000000")
    })

    test("a click on one in a Page's preview says where it is kept, and leads there with the cursor in it", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Termine", true)
      await preview(page).locator("footer").getByText("+49 4651 000000").click()
      const note = page.getByRole("group", { name: "Woher dieser Text kommt" })
      await expect(note).toContainText("Steht in Name und Kontakt, für alle Seiten")
      await shot(page, "site-note", width)
      await note.getByRole("button", { name: "Dort ändern" }).click()

      await expect(form(page).getByRole("heading", { name: "Name und Kontakt" })).toBeVisible()
      await expect(phone(page)).toBeFocused()
      await expect(phone(page)).toBeInViewport()
      await shot(page, "site-clicked", width)
    })

    test("they are translated like a Page's texts, without an address", async ({ page, site }) => {
      await logIn(page, site)
      await go(page, "Name und Kontakt")
      await page.getByRole("group", { name: "Sprache der Seite" }).getByRole("button", { name: "Englisch" }).click()

      const address = form(page).getByRole("textbox", { name: "Adresse (Englisch)", exact: true })
      await expect(address).toHaveValue("Hafenstraße 12\n25980 Sylt\nGermany")
      await expect(form(page).getByLabel("Adresse auf Englisch")).toHaveCount(0)
      await address.fill("12 Harbour Street\n25980 Sylt")
      await expect(preview(page).locator("footer")).toContainText("12 Harbour Street")
      await shot(page, "site-english", width)
    })
  })
}
