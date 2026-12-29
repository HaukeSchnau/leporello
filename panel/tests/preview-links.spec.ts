import type { Page } from "@playwright/test"
import { EMAIL, expect, openPage, PASSWORD, type Site, test } from "./site.ts"

// Preview links: Anna shares her draft of the Brotbackkurs in one press, and whoever opens the link sees the whole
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
    test.use({ viewport: { width, height: 900 }, permissions: ["clipboard-read", "clipboard-write"] })

    test("a shared link shows the whole Site with the draft applied, logged out, until it is revoked", async ({ page, site, browser }) => {
      await openKurs(page, site)
      await expect(share(page), "Without a draft there is nothing to share.").toHaveCount(0)

      await page.getByRole("region", { name: "Formular" }).getByLabel("Titel (Pflichtfeld)", { exact: true }).fill("Brotbackkurs am Hafen")
      await expect(status(page)).toContainText("Gespeichert")
      const show = share(page).getByRole("button", { name: "Jemandem zeigen" })
      await show.click()
      await expect(share(page)).toContainText(/Kopiert\. Wer den Link hat, liest den Entwurf ohne Anmeldung, immer so, wie er gerade ist, bis \d+\. [A-Zä][a-zä]+\./)
      await expect(share(page), "Nobody else is on the team who would find it without one.").not.toContainText("ohne Link")
      const copied = () => page.evaluate(() => navigator.clipboard.readText())
      const url = new URL(await copied())
      expect(url.pathname).toMatch(/^\/_leporello\/vorschau\/lpv_[A-Za-z0-9_-]{22}$/)
      // Whoever comes back to it hands out the same one, and a colleague is named.
      await site.createEditor("ben@backstube-moewe.test", "Roggen und Dinkel 42")
      await page.evaluate(() => navigator.clipboard.writeText(""))
      await page.reload()
      await show.click()
      await expect(share(page)).toContainText("Kopiert.")
      await expect(share(page)).toContainText("ben@backstube-moewe.test sieht ihn auch ohne Link, auf der Startseite.")
      expect(await copied()).toBe(url.href)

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

      await share(page).getByRole("button", { name: "Link beenden" }).click()
      await expect(share(page)).toContainText("Der Link gilt nicht mehr.")

      await tab.goto(`${site.url}/termine/brotbackkurs/`)
      await expect(tab.locator("h1")).toHaveText("Brotbackkurs")
      await expect(tab.getByText(BANNER)).toHaveCount(0)
      await visitor.close()
    })

    test("where the browser keeps the clipboard to itself, the link stands there to be copied by hand", async ({ page, site }) => {
      await page.addInitScript(() => {
        const refuse = () => Promise.reject(new DOMException("Write permission denied.", "NotAllowedError"))
        Object.assign(Clipboard.prototype, { write: refuse, writeText: refuse })
      })
      await openKurs(page, site)
      await page.getByRole("region", { name: "Formular" }).getByLabel("Titel (Pflichtfeld)", { exact: true }).fill("Brotbackkurs am Hafen")
      await expect(status(page)).toContainText("Gespeichert")
      await share(page).getByRole("button", { name: "Jemandem zeigen" }).click()

      await expect(share(page)).toContainText("Wer den Link hat, liest den Entwurf ohne Anmeldung")
      await expect(share(page)).not.toContainText("Kopiert.")
      const link = share(page).getByLabel("Der Browser lässt das Kopieren nicht zu. Kopier den Link von hier:")
      await expect(link).toHaveValue(/\/_leporello\/vorschau\/lpv_/)
      await expect(link).toBeFocused()
      expect(await link.evaluate((box: HTMLInputElement) => box.value.slice(box.selectionStart ?? 0, box.selectionEnd ?? 0))).toBe(await link.inputValue())
    })

    test("a draft that is about the Page's photo alone can be shown to someone, and the link shows it", async ({ page, site, browser }) => {
      await openKurs(page, site)
      await page.getByRole("region", { name: "Formular" }).getByRole("textbox", { name: /^Beschreibung/ }).fill("Bitte Korrektur lesen")
      await expect(status(page)).toContainText("Gespeichert")

      await share(page).getByRole("button", { name: "Jemandem zeigen" }).click()

      await expect(share(page)).toContainText("Wer den Link hat, liest den Entwurf ohne Anmeldung")
      const url = new URL(await page.evaluate(() => navigator.clipboard.readText()))
      const guest = await (await browser.newContext()).newPage()
      await guest.goto(`${site.url}${url.pathname}`)
      await expect(guest.getByText(BANNER)).toBeVisible()
      await guest.goto(`${site.url}/backstube/`)
      await expect(guest.getByAltText("Bitte Korrektur lesen")).toBeVisible()
    })
  })
}
