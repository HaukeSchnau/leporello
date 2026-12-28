import { readdir } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, go, logOut, PASSWORD, places, type Site, test } from "./site.ts"

// Scheduling on the starter Site: a draft gets a start and an end, a Field that changed since warns at
// approval, a conflict at the start shows at the next login and mails its author, and the end can be
// cancelled. With LEPORELLO_SHOTS set to a folder, the runs save screenshots there.

test.use({ fixture: "starter" })

const KURS = "pg_01MAC74CGM9KQD1MBMR9VNNMZP"
const TITLE = "Brotbackkurs für Einsteiger"
// Always ahead of the real clock the Site is served on.
const year = new Date().getFullYear() + 1
const START = `${year}-12-20T00:00`
const END = `${year + 1}-01-02T00:00`
// Midnight in Berlin, where the starter's clock runs, is 23:00 UTC in winter.
const START_UTC = `${year}-12-19T23:00:00Z`
const END_UTC = `${year + 1}-01-01T23:00:00Z`

const logIn = async (page: Page, site: Site, hash = "") => {
  await page.goto(`${site.url}/panel/${hash}`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
}

const titel = (page: Page) => page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const planning = (page: Page) => page.getByRole("region", { name: "Später veröffentlichen" })
const onPage = (page: Page) => page.getByRole("region", { name: "Auf dieser Seite geplant" })

/** Opens the Brotbackkurs, renames it, and asks to schedule that. */
const rename = async (page: Page, site: Site, title: string) => {
  await logIn(page, site, `#/seiten/${KURS}`)
  await titel(page).fill(title)
  await titel(page).blur()
  await expect(status(page)).toContainText("Gespeichert")
  await page.getByRole("button", { name: "Später veröffentlichen", exact: true }).click()
  await expect(planning(page)).toBeVisible()
}

const schedule = async (page: Page, start: string, end: string) => {
  await planning(page).getByLabel("Online ab").fill(start)
  await planning(page).getByLabel("Wieder zurück am").fill(end)
  await planning(page).getByRole("button", { name: "Später veröffentlichen", exact: true }).click()
}

const pending = async (site: Site): Promise<ReadonlyArray<Record<string, unknown>>> => {
  const folder = "content/.changes/pending"
  const files = (await readdir(join(site.root, folder))).filter((name) => name.endsWith(".json"))
  return Promise.all(files.map(async (name) => JSON.parse(await site.read(`${folder}/${name}`))))
}
const liveTitle = async (site: Site) => JSON.parse(await site.read("content/termine/brotbackkurs/page.json")).fields.title

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    const shot = async (page: Page, name: string) => {
      const shots = process.env.LEPORELLO_SHOTS
      if (shots !== undefined) await page.screenshot({ path: `${shots}/${name}-${width}.png`, fullPage: true, animations: "disabled" })
      expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), "horizontal overflow in px").toBeLessThanOrEqual(0)
    }

    test("a start and an end approve the draft in UTC, its times can change, and it goes back to a draft", async ({ page, site }) => {
      await rename(page, site, "Brotbackkurs im Advent")
      await schedule(page, END, START)
      await expect(planning(page).getByRole("alert")).toContainText("Das Ende muss nach dem Beginn liegen.")
      await shot(page, "einplanen")

      await schedule(page, START, END)

      await expect(onPage(page)).toContainText(`Geht am 20.12.${year}, 00:00 Uhr online und wird am 02.01.${year + 1}, 00:00 Uhr wieder zurückgenommen.`)
      await expect(onPage(page).getByText("Geplant", { exact: true })).toBeVisible()
      await expect(titel(page)).toHaveValue(TITLE)
      const [set] = await pending(site)
      expect(set).toMatchObject({ status: "approved", publishAt: START_UTC, revertAt: END_UTC, author: set?.approvedBy })
      expect(await liveTitle(site)).toBe(TITLE)
      await shot(page, "geplant-seite")

      await onPage(page).getByRole("button", { name: "Zeiten ändern" }).click()
      await onPage(page).getByLabel("Wieder zurück am").fill("")
      await onPage(page).getByRole("button", { name: "Zeiten speichern" }).click()
      await expect(onPage(page)).toContainText("online und bleibt es.")
      expect((await pending(site))[0]).not.toHaveProperty("revertAt")

      await onPage(page).getByRole("button", { name: "Zurück in den Entwurf" }).click()
      await expect(titel(page)).toHaveValue("Brotbackkurs im Advent")
      await expect(status(page)).toContainText("Gespeichert: 1 Änderung")
      await expect(onPage(page)).toHaveCount(0)
      expect((await pending(site))[0]).toMatchObject({ status: "editing" })
    })

    test("nothing is scheduled while the last edit is not saved, and the form says why", async ({ page, site }) => {
      await rename(page, site, "Brotbackkurs im Advent")
      await page.route("**/panel/api/pages/*/change-set", (route) => (route.request().method() === "PUT" ? route.abort("failed") : route.fallback()))
      await titel(page).fill("Brotbackkurs im Winter")
      await schedule(page, START, END)

      await expect(planning(page).getByRole("alert")).toContainText("Noch nicht geplant. Deine letzten Änderungen ließen sich gerade nicht speichern.")
      expect(await pending(site)).toEqual([expect.objectContaining({ status: "editing" })])
      await shot(page, "einplanen-nicht-gespeichert")
    })

    test("scheduling over a Field that changed since warns at approval and schedules nothing", async ({ page, site }) => {
      await rename(page, site, "Brotbackkurs im Advent")
      await site.publishAsColleague(KURS, { title: [TITLE, "Ausgebucht"] })

      await schedule(page, START, END)

      const warning = page.getByRole("region", { name: "Inzwischen online geändert" })
      await expect(warning).toBeVisible()
      await expect(planning(page).getByRole("alert")).toContainText("Entscheide zuerst, welche Fassung gilt.")
      expect((await pending(site)).map((set) => set.status)).toEqual(["editing"])
      await shot(page, "warnung")

      await warning.getByRole("radio", { name: "Meine Fassung behalten" }).click()
      await warning.getByRole("button", { name: "Weiter mit dieser Auswahl" }).click()
      await expect(warning).toHaveCount(0)
      await planning(page).getByRole("button", { name: "Später veröffentlichen", exact: true }).click()
      await expect(onPage(page)).toBeVisible()
      expect((await pending(site)).map((set) => set.status)).toEqual(["approved"])
    })

    test("a conflict at the start shows a marker and a label at the next login, mails its author, and is resolved in the draft", async ({ page, site }) => {
      await rename(page, site, "Brotbackkurs im Advent")
      await schedule(page, START, END)
      await expect(onPage(page)).toBeVisible()
      await site.publishAsColleague(KURS, { title: [TITLE, "Ausgebucht"] })
      await page.goto(`${site.url}/panel/`)
      await go(page, "Start")
      await expect(page.getByRole("list", { name: "Noch nicht online" }).getByRole("link", { name: "Ausgebucht" })).toContainText("Braucht dich")
      if (page.viewportSize()?.width === 1440) await expect(places(page).getByRole("link", { name: /Geplante Änderungen/ })).toContainText("1 braucht dich")
      await logOut(page)

      await site.wakeUpAt(START_UTC)
      const [mail] = await site.mails(1)
      expect(mail?.to).toEqual([EMAIL])
      expect(mail?.text).toContain("ist nichts davon online gegangen")
      expect(await liveTitle(site)).toBe("Ausgebucht")
      await logIn(page, site)

      const notice = page.getByRole("status").filter({ hasText: "„Ausgebucht“" })
      await expect(notice.getByText("Konflikt", { exact: true })).toBeVisible()
      await expect(notice.locator(".gpl-mk")).toBeVisible()
      await shot(page, "konflikt-anmeldung")
      await notice.getByRole("link", { name: "Ansehen" }).click()
      const list = page.getByRole("region", { name: "Geplante Änderungen" })
      await expect(list).toContainText("deshalb ist nichts davon online gegangen")
      await shot(page, "geplante-aenderungen")

      await list.getByRole("button", { name: "Zurück in den Entwurf" }).click()

      await page.getByRole("radio", { name: "Meine Fassung behalten" }).click()
      await page.getByRole("button", { name: "Weiter mit dieser Auswahl" }).click()
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status(page)).toContainText("Veröffentlicht.")
      expect(await liveTitle(site)).toBe("Brotbackkurs im Advent")
      await expect(notice).toHaveCount(0)
    })

    test("a change that missed its time says why, and takes a new one", async ({ page, site }) => {
      await rename(page, site, "Brotbackkurs im Advent")
      await schedule(page, START, "")
      await expect(onPage(page)).toBeVisible()
      // What a rollback past its start leaves (tests/RollbackTest.php).
      const [set] = await pending(site)
      await site.write(`content/.changes/pending/${String(set?.id)}.json`, JSON.stringify({ ...set, status: "conflicted", publishAt: "2025-12-19T23:00:00Z", conflicts: [] }))

      await page.goto(`${site.url}/panel/#/geplant`)
      await page.reload()

      const list = page.getByRole("region", { name: "Geplante Änderungen" })
      await expect(list).toContainText("Sollte am 20.12.2025, 00:00 Uhr online gehen. Zu der Zeit wurde an der Technik der Website gearbeitet, deshalb ist nichts davon online gegangen.")
      await expect(list).not.toContainText("Jemand hat dieselben Felder")
      await shot(page, "zeit-verpasst")
      await list.getByRole("button", { name: "Zeiten ändern" }).click()
      await list.getByLabel("Online ab").fill(START)
      await list.getByRole("button", { name: "Zeiten speichern" }).click()
      await expect(list).toContainText("Geht am 20.12.")
      expect((await pending(site)).map((entry) => entry.status)).toEqual(["approved"])
    })

    test("cancelling the end of a live change deletes its scheduled revert", async ({ page, site }) => {
      await rename(page, site, "Brotbackkurs im Advent")
      await schedule(page, START, END)
      await expect(onPage(page)).toBeVisible()
      await site.wakeUpAt(START_UTC)
      expect((await pending(site)).map((set) => set.id)).toEqual([expect.stringMatching(/^rv_/)])
      await page.reload()

      await expect(onPage(page)).toContainText(`Ist online und wird am 02.01.${year + 1}, 00:00 Uhr wieder zurückgenommen.`)
      await shot(page, "ende")
      await onPage(page).getByRole("button", { name: "Ende aufheben" }).click()

      await expect(onPage(page)).toHaveCount(0)
      expect(await pending(site)).toEqual([])
      expect(await liveTitle(site)).toBe("Brotbackkurs im Advent")
    })
  })
}
