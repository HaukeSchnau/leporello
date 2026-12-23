import { readFile } from "node:fs/promises"
import { expect, test } from "./site.ts"

// The Nachrichten screen of the starter Site, as the client's editor uses it: a message a visitor
// just sent, and an older one whose notification never went out. With LEPORELLO_SHOTS set to a
// folder, each run also saves the screen there.

test.use({ fixture: "starter" })

const BEN = "ben@backstube-moewe.test"
const BENS_PASSWORD = "Roggen und Dinkel 42"
const OLD = "fs_01A00000000000000000000000"

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("an editor reads, exports and deletes a form's submissions, and shortens how long they are kept", async ({ page, site }) => {
      await page.goto(`${site.url}/`)
      const kontakt = page.locator('form[data-form="kontakt"]')
      await kontakt.getByLabel("Name").fill("Jörg Müller")
      await kontakt.getByLabel("E-Mail").fill("joerg@example.org")
      await kontakt.getByLabel("Nachricht").fill("=1+1 Brötchen, bitte.")
      // A person takes longer than the Site's minimum fill time of 3 s.
      await page.waitForTimeout(3_000)
      await kontakt.getByRole("button", { name: "Senden" }).click()
      await expect(page.getByRole("status").filter({ hasText: "Vielen Dank!" })).toBeVisible()
      await site.mails(1)
      await site.write(
        `storage/forms/kontakt/${OLD}.json`,
        JSON.stringify({
          id: OLD,
          form: "kontakt",
          path: "/",
          receivedAt: `${new Date(Date.now() - 10 * 86_400_000).toISOString().slice(0, 19)}Z`,
          fields: { name: "Greta Lund", email: "greta@example.org", telefon: "0431 123456", nachricht: "Habt ihr am\nSonntag offen?" },
          notified: false,
        }),
      )

      await site.createEditor(BEN, BENS_PASSWORD)
      await page.goto(`${site.url}/panel/`)
      await page.getByLabel("E-Mail-Adresse").fill(BEN)
      await page.getByLabel("Passwort").fill(BENS_PASSWORD)
      await page.getByRole("button", { name: "Anmelden" }).click()
      await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: "Nachrichten" }).click()

      const form = page.getByRole("region", { name: "Kontaktformular" })
      const entries = form.getByRole("listitem")
      await expect(entries).toHaveCount(2)
      const [joerg, greta] = [entries.nth(0), entries.nth(1)]
      await expect(joerg).toContainText("Jörg Müller")
      await expect(joerg).not.toContainText("Nicht per Mail gesendet")
      await expect(greta).toContainText("Nicht per Mail gesendet")
      await expect(form).toContainText("1 Nachricht kam nicht per Mail bei dir an.")
      await greta.getByText("Greta Lund").first().click()
      await expect(greta).toContainText("Sonntag offen?")
      await expect(greta.getByRole("link", { name: "greta@example.org" })).toHaveAttribute("href", "mailto:greta@example.org")
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
      const shots = process.env.LEPORELLO_SHOTS
      if (shots !== undefined) await page.screenshot({ path: `${shots}/nachrichten-${width}.png`, fullPage: true })

      const downloading = page.waitForEvent("download")
      await form.getByRole("link", { name: "Als CSV herunterladen" }).click()
      const download = await downloading
      expect(download.suggestedFilename()).toMatch(/^kontakt-\d{4}-\d{2}-\d{2}\.csv$/)
      const csv = await readFile(await download.path(), "utf8")
      expect(csv.startsWith("\uFEFFEingegangen;Seite;Name;")).toBe(true)
      expect(csv).toContain(`"Jörg Müller";joerg@example.org;;"'=1+1 Brötchen, bitte.";gesendet`)

      // A shorter period says what it deletes before it does.
      const days = form.getByLabel("Aufbewahren für")
      await expect(days).toHaveValue("30")
      await days.fill("7")
      await form.getByRole("button", { name: "Speichern" }).click()
      await expect(form.getByRole("alert")).toContainText("1 Nachricht ist schon älter und wird sofort gelöscht.")
      await expect(entries).toHaveCount(2)
      if (shots !== undefined) await page.screenshot({ path: `${shots}/nachrichten-frist-${width}.png`, fullPage: true })
      await form.getByRole("button", { name: "Speichern und löschen" }).click()
      await expect(page.getByRole("status").filter({ hasText: "Leporello bewahrt Nachrichten jetzt 7 Tage auf." })).toBeVisible()
      await expect(entries).toHaveCount(1)

      await joerg.getByText("Jörg Müller").first().click()
      await joerg.getByRole("button", { name: "Löschen" }).click()
      await joerg.getByRole("button", { name: "Abbrechen" }).click()
      await expect(entries).toHaveCount(1)
      await joerg.getByRole("button", { name: "Löschen" }).click()
      await joerg.getByRole("button", { name: "Endgültig löschen" }).click()
      await expect(form).toContainText("Noch keine Nachricht")
      await page.reload()
      await expect(form).toContainText("Noch keine Nachricht")
      await expect(days).toHaveValue("7")
    })
  })
}
