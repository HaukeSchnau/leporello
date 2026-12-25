import type { Page } from "@playwright/test"
import { EMAIL, expect, KURS, PASSWORD, type Site, test } from "./site.ts"

// The admin's Server screen: the doctor check's findings, the host's pixel budget and the Site's
// warnings. PHP's built-in server stands in for the host, so the probes that need Apache fail there.

const BEN = "ben@backstube-moewe.test"
const BENS_PASSWORD = "Roggen und Dinkel 42"
const OVERDUE = "cs_01JFQC0VERDVE0000000000000"

const logIn = async (page: Page, site: Site, email: string, password: string) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(email)
  await page.getByLabel("Passwort").fill(password)
  await page.getByRole("button", { name: "Anmelden" }).click()
  if (email === EMAIL) await site.secondFactor(page)
}

const rail = (page: Page) => page.getByRole("navigation", { name: "Seiten" })

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("an admin sees the doctor's findings, the host's pixel budget and the Site's warnings; an editor sees none of it", async ({ browser, page, site }) => {
      // A scheduled change that came due and cannot go live: its title is over the 70 characters the Schema allows.
      await site.write(
        `content/.changes/pending/${OVERDUE}.json`,
        JSON.stringify({
          id: OVERDUE,
          status: "approved",
          format: 2,
          author: "user:ben",
          publishAt: "2026-01-05T07:00:00Z",
          changes: [{ page: KURS, field: "title", before: "Brotbackkurs", after: "x".repeat(71) }],
        }),
      )
      await logIn(page, site, EMAIL, PASSWORD)
      await rail(page).getByRole("link", { name: "Server" }).click()
      const screen = page.getByRole("region", { name: "Server" })
      await expect(screen).toContainText("Der Server wurde noch nicht geprüft.")
      const overdue = screen.getByRole("listitem").filter({ hasText: "Eine geplante Änderung sollte seit 2026-01-05T07:00:00Z online sein, lässt sich aber nicht veröffentlichen." })
      await expect(screen.getByRole("listitem")).toHaveCount(1)
      await expect(overdue).toContainText("Hinweis")

      await screen.getByRole("button", { name: "Jetzt prüfen" }).click()
      // PHP's built-in server answers one request at a time, so each probe waits out its timeout.
      await expect(screen.getByRole("definition").first()).toHaveText("19,6 Megapixel", { timeout: 60_000 })
      await expect(screen).toContainText("Zuletzt geprüft")
      await expect(screen.getByRole("listitem").filter({ hasText: "Geplante Änderungen:" })).toContainText("Unklar")
      await expect(overdue).toBeVisible()

      await site.createEditor(BEN, BENS_PASSWORD)
      const ben = await (await browser.newContext({ viewport: { width, height: 900 }, locale: "de-DE" })).newPage()
      await logIn(ben, site, BEN, BENS_PASSWORD)
      await expect(rail(ben).getByRole("link", { name: "Brotbackkurs" })).toBeVisible()
      await expect(rail(ben).getByRole("link", { name: "Server" })).toHaveCount(0)
      await ben.goto(`${site.url}/panel/#/server`)
      await expect(ben.getByText(/^(Wähl links eine Seite aus|Tipp auf die Seite), die du bearbeiten möchtest\.$/)).toBeVisible()
      await expect(ben.getByRole("region", { name: "Server" })).toHaveCount(0)
    })
  })
}
