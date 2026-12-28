import { readFile } from "node:fs/promises"
import { join } from "node:path"
import type { Browser, Page } from "@playwright/test"
import { EMAIL, expect, KURS, PASSWORD, places, type Site, test } from "./site.ts"
import { movedBy, settle, watch } from "./still.ts"

// Anna and Ben work on one Page in two browsers: each sees the other, takes over, publishes and takes back, and
// nothing either of them wrote is lost. With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const BEN = "ben@backstube-moewe.test"
const BENS_PASSWORD = "Roggen und Dinkel 42"
const FILE = "content/termine/brotbackkurs/page.json"

const logIn = async (page: Page, site: Site, email = EMAIL, password = PASSWORD) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(email)
  await page.getByLabel("Passwort").fill(password)
  await page.getByRole("button", { name: "Anmelden" }).click()
  if (email === EMAIL) await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}

/** Ben at his own computer. */
const benAt = async (browser: Browser, site: Site): Promise<Page> => {
  await site.createEditor(BEN, BENS_PASSWORD)
  const ben = await (await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: "de-DE" })).newPage()
  await logIn(ben, site, BEN, BENS_PASSWORD)
  return ben
}

const open = async (page: Page, site: Site, id = KURS) => {
  await page.goto(`${site.url}/panel/#/seiten/${id}`)
  await expect(titel(page)).toBeVisible()
}
const titel = (page: Page) => page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })
const raum = (page: Page) => page.getByRole("textbox", { name: "Raum", exact: true })
const status = (page: Page) => page.locator(".bar-status")
const saved = (page: Page, count = 1) => expect(status(page)).toContainText(`Gespeichert: ${count === 1 ? "1 Änderung" : `${count} Änderungen`}`)
const publish = async (page: Page) => {
  await page.locator(".bar").getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(status(page)).toContainText("Veröffentlicht.")
}
/** The panel looks again, as every 30 seconds and whenever its window comes back. */
const look = (page: Page) => page.evaluate(() => void window.dispatchEvent(new Event("focus")))
const line = (page: Page, text: string | RegExp) => page.getByRole("status").filter({ hasText: text })
const fields = async (site: Site): Promise<Record<string, unknown>> => JSON.parse(await readFile(join(site.root, FILE), "utf8")).fields

const shot = async (page: Page, name: string) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots === undefined) return
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme })
    await page.screenshot({ path: `${shots}/${name}-${page.viewportSize()?.width}-${colorScheme}.png` })
  }
  await page.emulateMedia({ colorScheme: null })
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 }, ...(width === 390 ? { hasTouch: true, isMobile: true } : {}) })

    test("that nobody else writes is said where a name would stand, and nothing moves when someone starts", async ({ page, site, browser }) => {
      await watch(page)
      await logIn(page, site)
      const formular = page.getByRole("region", { name: "Formular" })
      await open(page, site)
      await expect(page.getByText("Außer dir schreibt"), "There is nobody else who could.").toHaveCount(0)

      const ben = await benAt(browser, site)
      await page.reload()
      await expect(formular).toContainText("Außer dir schreibt hier gerade niemand.")
      await page.getByRole("button", { name: "Verlauf" }).click()
      await expect(page.getByRole("region", { name: "Verlauf" })).toContainText("Außer dir schreibt hier gerade niemand.")
      await page.goto(`${site.url}/panel/#/verlauf`)
      await expect(page.getByRole("main")).toContainText("Außer dir schreibt gerade niemand.")
      await page.goto(`${site.url}/panel/#/`)
      const start = page.getByRole("region", { name: "Noch nicht online" })
      await expect(start).toContainText("Alles ist online.Außer dir schreibt gerade niemand.")
      await shot(page, "nobody")

      await open(ben, site)
      await raum(ben).fill("Keller")
      await saved(ben)
      await settle(page)
      const moved = await movedBy(page, async () => {
        await look(page)
        await expect(start).toContainText("ben@backstube-moewe.test schreibt gerade an „Brotbackkurs“.")
      })
      expect(moved).toEqual([])
      await expect(start, "The list is as old as the screen, and still says nothing wrong.").toContainText("Alles andere ist online.")
      await start.getByRole("link", { name: "„Brotbackkurs“" }).click()
      await expect(formular).toContainText("ben@backstube-moewe.test schreibt gerade hier.")
      await shot(page, "somebody")
      await ben.context().close()
    })

    test("a colleague's open change says so where it is, shows what it would change, and is taken over in one press", async ({ page, site, browser }) => {
      await logIn(page, site)
      const ben = await benAt(browser, site)
      await open(ben, site)
      await titel(ben).fill("Brotbackkurs am Hafen")
      await saved(ben)

      await page.goto(`${site.url}/panel/#/`)
      await page.reload()
      const waiting = page.getByRole("list", { name: "Noch nicht online" }).getByRole("listitem")
      await expect(waiting).toContainText("Titel: „Brotbackkurs am Hafen“ statt „Brotbackkurs“")
      await expect(waiting).toContainText("ben@backstube-moewe.test schreibt gerade")
      await waiting.getByRole("link").click()
      await expect(line(page, "ben@backstube-moewe.test schreibt gerade hier.")).toBeVisible()
      await shot(page, "beside")
      await page.goto(`${site.url}/panel/#/seiten`)
      await expect(page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: /^Brotbackkurs/ })).toContainText("Geändert von ben@backstube-moewe.test, noch nicht online")
      await open(page, site)

      await line(page, "ben@backstube-moewe.test schreibt").getByRole("button", { name: "Ansehen" }).click()
      await expect(page.getByRole("heading", { name: "Entwurf von ben@backstube-moewe.test" })).toBeFocused()
      await expect(page.getByRole("list", { name: "Was sich ändern würde" }).getByRole("listitem")).toHaveText(["Titel: „Brotbackkurs am Hafen“ statt „Brotbackkurs“"])
      const heading = page.frameLocator('iframe[title="Die Seite mit dem Entwurf von ben@backstube-moewe.test"]').getByRole("heading", { level: 1 })
      await expect(heading.locator("ins")).toHaveText(" am Hafen")
      await shot(page, "draft")

      await page.getByRole("button", { name: "Entwurf übernehmen" }).click()
      await expect(line(page, "Der Entwurf von ben@backstube-moewe.test gehört jetzt dir. Online ist davon noch nichts.")).toBeVisible()
      await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")
      expect((await fields(site))["title"]).toBe("Brotbackkurs")
      await publish(page)
      expect((await fields(site))["title"]).toBe("Brotbackkurs am Hafen")
      await page.goto(`${site.url}/panel/#/verlauf`)
      await page.getByLabel("Von wem").selectOption({ label: "ben@backstube-moewe.test" })
      await expect(page.getByRole("list", { name: "Alle Änderungen" }).getByRole("listitem")).toContainText(/Geschrieben von ben@backstube-moewe.test, veröffentlicht von dir, heute/)
      await shot(page, "whose")
      await ben.context().close()
    })
  })
}

test("whoever publishes beside a colleague's draft is told so before, and the colleague sees it without losing a word", async ({ page, site, browser }) => {
  await logIn(page, site)
  const ben = await benAt(browser, site)
  await open(ben, site)
  await raum(ben).fill("Keller")
  await saved(ben)
  await open(page, site)
  await titel(page).fill("Brotbackkurs am Deich")

  await expect(status(page)).toContainText("Gespeichert: 1 Änderung, ohne die von ben@backstube-moewe.test")
  await look(ben)
  await expect(line(ben, "anna@backstube-moewe.test schreibt gerade hier.")).toBeVisible()
  await publish(page)
  expect(await fields(site)).toMatchObject({ title: "Brotbackkurs am Deich", raum: "Backstube" })

  await look(ben)
  await expect(line(ben, "anna@backstube-moewe.test schreibt")).toHaveCount(0)
  await publish(ben)
  expect(await fields(site)).toMatchObject({ title: "Brotbackkurs am Deich", raum: "Keller" })
  await ben.context().close()
})

test("two drafts become one, but for what both changed, which stays with the colleague", async ({ page, site, browser }) => {
  await logIn(page, site)
  const ben = await benAt(browser, site)
  await open(ben, site)
  await raum(ben).fill("Keller")
  await titel(ben).fill("Brotbackkurs am Hafen")
  await saved(ben, 2)
  await open(page, site)
  await titel(page).fill("Brotbackkurs am Deich")
  await saved(page)

  await line(page, "ben@backstube-moewe.test schreibt").getByRole("button", { name: "Ansehen" }).click()
  await page.getByRole("button", { name: "Entwurf übernehmen" }).click()

  await expect(line(page, "Eine Stelle habt ihr beide geändert: Hier steht deine Fassung, die von ben@backstube-moewe.test bleibt offen.")).toBeVisible()
  await expect(titel(page)).toHaveValue("Brotbackkurs am Deich")
  await expect(raum(page)).toHaveValue("Keller")
  await look(ben)
  await expect(ben.getByText("anna@backstube-moewe.test hat deinen Entwurf für „Brotbackkurs“ übernommen")).toBeVisible()
  await expect(titel(ben)).toHaveValue("Brotbackkurs am Hafen")
  await expect(raum(ben)).toHaveValue("Backstube")
  await ben.context().close()
})

test("what someone types while a colleague takes their draft over is offered back to them", async ({ page, site, browser }) => {
  await logIn(page, site)
  const ben = await benAt(browser, site)
  await open(ben, site)
  await titel(ben).fill("Brotbackkurs am Hafen")
  await saved(ben)
  await open(page, site)
  await line(page, "ben@backstube-moewe.test schreibt").getByRole("button", { name: "Ansehen" }).click()
  await page.getByRole("button", { name: "Entwurf übernehmen" }).click()
  await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")

  await raum(ben).fill("Keller")

  await expect(ben.getByText("anna@backstube-moewe.test hat deinen Entwurf für „Brotbackkurs“ übernommen")).toBeVisible()
  await expect(ben.getByRole("heading", { name: "Hier steht noch etwas, das nicht gespeichert ist" })).toBeVisible()
  await ben.getByRole("button", { name: "Meine Fassung einsetzen" }).click()
  await expect(raum(ben)).toHaveValue("Keller")
  await saved(ben)
  await look(page)
  await expect(line(page, "ben@backstube-moewe.test schreibt gerade hier.")).toBeVisible()
  await ben.context().close()
})

test("someone who only looks at a Page sees what a colleague publishes on it, at the next look by itself", async ({ page, site }) => {
  await page.clock.install()
  await logIn(page, site)
  await open(page, site)
  await site.publishAsColleague(KURS, { title: ["Brotbackkurs", "Kurs am Hafen"] })
  await page.clock.runFor(31_000)
  await expect(titel(page)).toHaveValue("Kurs am Hafen")
  await expect(line(page, "hat hier gerade etwas veröffentlicht. Du siehst schon den neuen Stand.")).toBeVisible()
})

test("a colleague's new Page opens as their draft, and is taken over from there", async ({ page, site, browser }) => {
  await logIn(page, site)
  const ben = await benAt(browser, site)
  await ben.goto(`${site.url}/panel/#/seiten/neu`)
  await ben.getByRole("textbox", { name: "Titel" }).fill("Hoffest")
  await ben.keyboard.press("Enter")
  await expect(titel(ben)).toHaveValue("Hoffest")
  const id = new URL(ben.url()).hash.slice("#/seiten/".length)

  await page.goto(`${site.url}/panel/#/`)
  await page.reload()
  await page.getByRole("list", { name: "Noch nicht online" }).getByRole("link", { name: "Hoffest" }).click()
  await expect(page.getByRole("heading", { name: "Neue Seite von ben@backstube-moewe.test" })).toBeVisible()
  await expect(page.frameLocator('iframe[title="Die Seite mit dem Entwurf von ben@backstube-moewe.test"]').getByRole("heading", { level: 1 })).toHaveText("Hoffest")
  await page.getByRole("button", { name: "Entwurf übernehmen" }).click()
  await expect(titel(page)).toHaveValue("Hoffest")
  await expect(page).toHaveURL(new RegExp(`#/seiten/${id}$`))
  await publish(page)

  // Nothing anyone wrote is at stake once it is online either.
  await expect(page.locator(".bar")).not.toContainText("zurücknehmen")
  await page.locator(".bar").getByRole("button", { name: "Von der Website nehmen" }).click()
  await page.getByRole("button", { name: "Jetzt von der Website nehmen" }).click()
  await expect(status(page)).toContainText("Nicht mehr online.")
  await expect(titel(page)).toHaveValue("Hoffest")
  await ben.context().close()
})
