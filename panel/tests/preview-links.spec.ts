import type { Page } from "@playwright/test"
import { EMAIL, expect, openPage, PASSWORD, type Site, test } from "./site.ts"

// Preview links: Anna shares her draft of the Brotbackkurs, and whoever opens the link sees the whole
// Site with the draft applied, logged out and under a banner, until she revokes it.

const BANNER = "Vorschau, noch nicht veröffentlicht"

const openKurs = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await openPage(page, "Brotbackkurs")
}

const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const share = (page: Page) => page.getByRole("region", { name: "Jemandem zeigen" })

for (const width of [390, 1440]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("a shared link shows the whole Site with the draft applied, logged out, until it is revoked", async ({ page, site, browser }) => {
      await openKurs(page, site)
      await expect(share(page), "Without a draft there is nothing to share.").toHaveCount(0)

      await page.getByRole("region", { name: "Formular" }).getByLabel("Titel (Pflichtfeld)", { exact: true }).fill("Brotbackkurs am Hafen")
      await expect(status(page)).toContainText("Gespeichert")
      const show = share(page).getByRole("button", { name: "Jemandem zeigen" })
      await show.click()
      await expect(share(page), "Nobody else is on the team who would need none.").toContainText("Außer dir hat noch niemand einen Zugang.")
      await share(page).getByRole("button", { name: "Vorschau-Link für alle anderen erstellen" }).click()
      const link = share(page).getByLabel("Vorschau-Link für alle anderen")
      const url = new URL(await link.inputValue())
      expect(url.pathname).toMatch(/^\/_leporello\/vorschau\/lpv_[A-Za-z0-9_-]{22}$/)
      // The link stays as long as it lives, also for whoever comes back to it.
      await page.reload()
      await show.click()
      await expect(link).toHaveValue(url.href)

      // The boss opens the link in a browser that was never logged in.
      const visitor = await browser.newContext({ viewport: { width, height: 900 } })
      const tab = await visitor.newPage()
      await tab.goto(`${site.url}${url.pathname}`)
      await expect(tab).toHaveURL(`${site.url}/termine/brotbackkurs/`)
      await expect(tab.locator("h1")).toHaveText("Brotbackkurs am Hafen")
      await expect(tab.getByRole("status")).toContainText(BANNER)
      await expect(tab.getByRole("status")).toBeInViewport()
      await tab.getByRole("link", { name: "Kontakt" }).click()
      await expect(tab).toHaveURL(`${site.url}/kontakt/`)
      await expect(tab.getByRole("status")).toContainText(BANNER)

      await share(page).getByRole("button", { name: "Link ungültig machen" }).click()
      await expect(link).toHaveCount(0)

      await tab.goto(`${site.url}/termine/brotbackkurs/`)
      await expect(tab.locator("h1")).toHaveText("Brotbackkurs")
      await expect(tab.getByText(BANNER)).toHaveCount(0)
      await visitor.close()
    })
  })
}
