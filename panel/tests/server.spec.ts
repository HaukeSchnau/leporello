import { mkdir } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, go, KURS, openSetting, PASSWORD, places, reportOf, type Site, test } from "./site.ts"

// The admin's Technik screen: whether everything is all right, what to do when it isn't, and the doctor
// check's findings behind one press. PHP's built-in server answers one request at a time, so the probes of a
// real run get no answer there; the other tests give the panel a report from today.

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

const screenOf = (page: Page) => page.getByRole("region", { name: "Technik" })
const details = (page: Page) => screenOf(page).getByRole("group")

const shot = async (page: Page, name: string) => {
  const folder = process.env.LEPORELLO_SHOTS
  if (folder === undefined) return
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme })
    await page.screenshot({ path: `${folder}/${name}-${page.viewportSize()?.width}-${colorScheme}.png`, fullPage: true, animations: "disabled" })
  }
  await page.emulateMedia({ colorScheme: "light" })
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("opening it checks by itself, and what got no answer is neither fine nor a reason to worry", async ({ browser, page, site }) => {
      await mkdir(join(site.root, "storage/state"), { recursive: true })
      await site.write("storage/state/backup.json", JSON.stringify({ storedAt: new Date().toISOString() }))
      await logIn(page, site, EMAIL, PASSWORD)
      await openSetting(page, "Technik")
      const verdict = screenOf(page).getByRole("status")
      // Each probe waits out its timeout here.
      await expect(verdict).toHaveText("Soweit prüfbar, ist alles in Ordnung", { timeout: 90_000 })
      await expect(screenOf(page)).toContainText("Du musst nichts tun.")
      await expect(screenOf(page)).toContainText("Geprüft: heute, ")
      await expect(screenOf(page).getByText("19,6 Megapixel")).toBeHidden()
      await shot(page, "technik-teils")
      await details(page).getByText("Einzelheiten für die Technik").click()
      await expect(details(page).getByRole("definition").first()).toHaveText("19,6 Megapixel")
      await expect(details(page).getByRole("list", { name: "Ließ sich nicht prüfen" })).toContainText("Schutz vertraulicher Daten")

      await site.createEditor(BEN, BENS_PASSWORD)
      const ben = await (await browser.newContext({ viewport: { width, height: 900 }, locale: "de-DE" })).newPage()
      await logIn(ben, site, BEN, BENS_PASSWORD)
      await expect(places(ben)).toBeVisible()
      await ben.goto(`${site.url}/panel/#/server`)
      await expect(ben.getByRole("heading", { name: "Was steht an?" })).toBeVisible()
      await expect(screenOf(ben)).toHaveCount(0)
    })

    test("one sentence says that all is well, and what the host only does in part stays behind one press", async ({ page, site }) => {
      await reportOf(site, { cache: { ok: true, servedBy: "php" }, webp: { ok: false, message: "GD kann kein WebP schreiben." } })
      await mkdir(join(site.root, "storage/state"), { recursive: true })
      await site.write("storage/state/backup.json", JSON.stringify({ storedAt: new Date().toISOString() }))
      await logIn(page, site, EMAIL, PASSWORD)
      await go(page, "Zugang")
      await expect(page.getByRole("link", { name: "Technik" })).toContainText("Alles in Ordnung")
      await page.getByRole("link", { name: "Technik" }).click()
      await expect(screenOf(page).getByRole("status")).toHaveText("Alles in Ordnung")
      await expect(screenOf(page)).toContainText("Letzte Sicherung: heute, ")
      await expect(screenOf(page).getByRole("button", { name: "Text kopieren" })).toHaveCount(0)
      await expect(screenOf(page).getByText("GD kann kein WebP schreiben.")).toBeHidden()
      await shot(page, "technik-gut")
      await details(page).getByText("Einzelheiten für die Technik").click()
      await expect(details(page).getByRole("list", { name: "Geht nur eingeschränkt" })).toContainText("GD kann kein WebP schreiben.")
      await shot(page, "technik-einzelheiten")
    })

    test("what needs help says what it means, whom to tell with which words, and what the admin can do themselves", async ({ page, site }) => {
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
      await reportOf(site, { htaccessDeny: { ok: false, message: "Der Webserver liefert Dateien aus storage/ aus." } })
      await logIn(page, site, EMAIL, PASSWORD)
      await openSetting(page, "Technik")
      const screen = screenOf(page)
      await expect(screen.getByRole("status")).toHaveText("Etwas braucht Hilfe")
      const help = screen.getByRole("list", { name: "Braucht Hilfe" }).first().getByRole("listitem")
      await expect(help).toHaveCount(3)
      await expect(help.first()).toContainText("Eine geplante Änderung sollte seit 5.1.2026, 8:00 Uhr online sein, lässt sich aber nicht veröffentlichen.")
      await expect(help.nth(1)).toContainText("Vertrauliches ist nicht geschützt")
      await expect(help.nth(1)).not.toContainText("storage/")
      await expect(help.last()).toContainText("Von einer Sicherung ist hier nichts bekannt")
      await shot(page, "technik-hilfe")

      await page.context().grantPermissions(["clipboard-read", "clipboard-write"])
      await screen.getByRole("button", { name: "Text kopieren" }).click()
      await expect(screen.getByRole("button", { name: "Text kopiert" })).toBeVisible()
      const letter = await page.evaluate(() => navigator.clipboard.readText())
      expect(letter).toContain("Der Webserver liefert Dateien aus storage/ aus.")
      expect(letter).toContain(new URL(site.url).host)

      await help.first().getByRole("link", { name: "Geplantes ansehen" }).click()
      await expect(page.getByRole("heading", { name: "Geplante Änderungen" })).toBeVisible()
    })

    test("no known backup is a question to ask, one that comes is named, and one that stays out needs help", async ({ page, site }) => {
      await reportOf(site, {})
      await logIn(page, site, EMAIL, PASSWORD)
      await openSetting(page, "Technik")
      await expect(screenOf(page).getByRole("status")).toHaveText("Gibt es eine Sicherung?")
      await expect(screenOf(page).getByRole("list", { name: "Zu klären" }).first()).toContainText("Frag, wer eure Website betreut, ob es eine gibt.")
      await expect(screenOf(page).getByRole("button", { name: "Text kopieren" })).toBeVisible()
      await shot(page, "technik-frage")

      await mkdir(join(site.root, "storage/state"), { recursive: true })
      await site.write("storage/state/backup.json", JSON.stringify({ storedAt: "2026-01-04T02:10:00Z" }))
      await page.reload()
      await expect(screenOf(page).getByRole("status")).toHaveText("Etwas braucht Hilfe")
      await expect(screenOf(page).getByRole("list", { name: "Braucht Hilfe" }).first()).toContainText("Die letzte Sicherung ist vom 4.1.2026. Seitdem kam keine mehr an.")
      await shot(page, "technik-sicherung")
    })
  })
}
