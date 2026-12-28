import { readFile } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, KONTAKT, KURS, openSettings, PASSWORD, places, type Site, test } from "./site.ts"

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}

const open = async (page: Page, site: Site, id: string) => {
  await page.goto(`${site.url}/panel/#/seiten/${id}`)
  await expect(titel(page)).toBeVisible()
}

const titel = (page: Page) => page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })
const raum = (page: Page) => page.getByRole("textbox", { name: "Raum", exact: true })
const status = (page: Page) => page.locator(".bar-status")
const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(status(page)).toContainText("Veröffentlicht.")
}
const entry = (page: Page, text: string) => page.getByRole("region", { name: "Verlauf" }).getByRole("button").filter({ hasText: text })
const then = (page: Page) => page.frameLocator('iframe[title="Die Seite in dieser Fassung"]')
const bringBack = (page: Page) => page.getByRole("button", { name: "Diese Fassung zurückholen" })
const change = (page: Page) => page.getByRole("region", { name: "Diese Veröffentlichung" })
/** From what was brought back into the draft to the form. */
const goOn = (page: Page) => change(page).getByRole("button", { name: "Weiter bearbeiten" }).click()
const live = async (page: Page, site: Site, path: string) => (await page.request.get(`${site.url}${path}`)).text()

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("an editor sees who changed what, looks at an old version and brings it back into the draft", async ({ page, site }) => {
      await logIn(page, site)
      await open(page, site, KURS)
      await titel(page).fill("Brotbackkurs am Deich")
      await publish(page)

      await page.getByRole("button", { name: "Verlauf" }).click()
      await expect(page.getByRole("heading", { name: "Verlauf" })).toBeFocused()
      await expect(entry(page, "Titel: „Brotbackkurs am Deich“ statt „Brotbackkurs“")).toContainText("heute")
      await expect(entry(page, "Titel: „Brotbackkurs am Deich“ statt „Brotbackkurs“")).toContainText("anna")
      await expect(entry(page, "Titel: „Brotbackkurs am Deich“ statt „Brotbackkurs“")).toContainText("Jetzt online")

      await entry(page, "Älteste Fassung").click()
      const heading = then(page).getByRole("heading", { level: 1 })
      await expect(heading.locator("del")).toHaveText(" am Deich")
      await bringBack(page).click()

      await expect(change(page)).toContainText("Diese Fassung liegt jetzt in deinem Entwurf. Besucher sehen sie, sobald du veröffentlichst.")
      expect(await live(page, site, "/termine/brotbackkurs/"), "Nothing changes online until the person publishes.").toContain("am Deich")
      await change(page).getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status(page)).toContainText("Veröffentlicht.")
      if (width < 900) await page.getByRole("button", { name: "Zurück zum Verlauf" }).click()
      await expect(entry(page, "Jetzt online"), "The history goes on with it.").toContainText("Titel: „Brotbackkurs“ statt „Brotbackkurs am Deich“")
      expect(await live(page, site, "/termine/brotbackkurs/")).not.toContain("am Deich")
    })

    test("a draft is replaced only when the person says so, and comes back with a step", async ({ page, site }) => {
      await site.publishAsColleague(KURS, { title: ["Brotbackkurs", "Kurs"] })
      await logIn(page, site)
      await open(page, site, KURS)
      await raum(page).fill("Keller")
      await page.getByRole("button", { name: "Verlauf" }).click()
      await entry(page, "Älteste Fassung").click()

      await bringBack(page).click()
      const dialog = page.getByRole("dialog", { name: "Deinen Entwurf ersetzen?" })
      await dialog.getByRole("button", { name: "Abbrechen" }).click()
      await expect(status(page)).toContainText("1 Änderung")
      await bringBack(page).click()
      await dialog.getByRole("button", { name: "Entwurf ersetzen" }).click()
      await goOn(page)

      await expect(titel(page)).toHaveValue("Brotbackkurs")
      await expect(raum(page)).toHaveValue("Backstube")
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(titel(page)).toHaveValue("Kurs")
      await expect(raum(page)).toHaveValue("Keller")
    })

    test("an earlier change is undone where the history tells it, and what came after stays", async ({ page, site }) => {
      await logIn(page, site)
      await open(page, site, KURS)
      await titel(page).fill("Brotbackkurs FALSCH")
      await publish(page)
      await raum(page).fill("Keller")
      await publish(page)
      await page.getByRole("button", { name: "Verlauf" }).click()
      await entry(page, "FALSCH").click()
      await expect(then(page).getByRole("heading", { level: 1 })).toHaveText("Brotbackkurs FALSCH")

      await change(page).getByRole("button", { name: "Diese Änderung zurücknehmen" }).click()
      const dialog = page.getByRole("dialog", { name: "Diese Änderung zurücknehmen?" })
      await expect(dialog.getByRole("listitem")).toHaveText(["Titel: „Brotbackkurs“ statt „Brotbackkurs FALSCH“"])
      await dialog.getByRole("button", { name: "Ja, zurücknehmen" }).click()

      if (width < 900) await page.getByRole("button", { name: "Zurück zum Verlauf" }).click()
      await expect(entry(page, "Jetzt online")).toContainText("Veröffentlichung zurückgenommen. Titel: „Brotbackkurs“ statt „Brotbackkurs FALSCH“")
      const online = await live(page, site, "/termine/brotbackkurs/")
      expect(online).not.toContain("FALSCH")
      expect(await readFile(join(site.root, "content/termine/brotbackkurs/page.json"), "utf8")).toContain("Keller")
      await entry(page, "FALSCH“ statt").last().click()
      await expect(change(page)).toContainText("Das ist schon zurückgenommen.")
    })

    test("a deleted page lies in the trash and comes back from there", async ({ page, site }) => {
      await logIn(page, site)
      await open(page, site, KONTAKT)
      await openSettings(page)
      await page.getByRole("button", { name: "Seite löschen" }).click()
      await expect(page.getByRole("dialog", { name: "Seite „Kontakt“ löschen?" })).toContainText("Es liegt danach im Papierkorb, und du kannst es zurückholen.")
      await page.getByRole("dialog").getByRole("button", { name: "Seite löschen" }).click()
      await expect(page.getByText("„Kontakt“ ist gelöscht und liegt im Papierkorb.")).toBeVisible()
      expect((await page.request.get(`${site.url}/kontakt/`)).status()).toBe(410)

      await page.goto(`${site.url}/panel/#/papierkorb`)
      await expect(page.getByRole("listitem").filter({ hasText: "gelöscht von anna@backstube-moewe.test, heute" })).toContainText("Kontakt")
      await page.getByRole("button", { name: "„Kontakt“ zurückholen" }).click()

      await expect(page.getByRole("status").filter({ hasText: "„Kontakt“ ist wieder online." })).toBeVisible()
      await expect(page.getByText("Der Papierkorb ist leer.")).toBeVisible()
      await expect(page.getByText("ist gelöscht und liegt im Papierkorb."), "What was said before it came back is over.").toHaveCount(0)
      expect((await page.request.get(`${site.url}/kontakt/`)).status()).toBe(200)
    })
  })
}

test("what a colleague published after the old version was brought back conflicts, and overwrites nothing", async ({ page, site }) => {
  await site.publishAsColleague(KURS, { title: ["Brotbackkurs", "Kurs"] })
  await logIn(page, site)
  await open(page, site, KURS)
  await page.getByRole("button", { name: "Verlauf" }).click()
  await entry(page, "Älteste Fassung").click()
  await expect(bringBack(page)).toBeVisible()
  // While the person looks at the old version, which they compare with "Kurs".
  await site.publishAsColleague(KURS, { title: ["Kurs", "Kurs für Kinder"] })
  await bringBack(page).click()
  await goOn(page)

  await expect(status(page)).toContainText("inzwischen online geändert")
  await expect(page.getByRole("heading", { name: "Inzwischen online geändert" })).toBeVisible()
  expect(await live(page, site, "/termine/brotbackkurs/")).toContain("Kurs für Kinder")
})

test("the history works by keyboard alone", async ({ page, site }) => {
  await site.publishAsColleague(KURS, { title: ["Brotbackkurs", "Kurs"] })
  await logIn(page, site)
  await open(page, site, KURS)
  await page.getByRole("button", { name: "Verlauf" }).focus()
  await page.keyboard.press("Enter")
  await expect(page.getByRole("heading", { name: "Verlauf" })).toBeFocused()
  // The versions arrive after the heading has the focus.
  await expect(entry(page, "Älteste Fassung")).toBeVisible()
  for (let i = 0; i < 3; i++) await page.keyboard.press("Tab")
  await expect(entry(page, "Älteste Fassung")).toBeFocused()
  await page.keyboard.press("Enter")
  await expect(bringBack(page)).toBeVisible()
  await bringBack(page).focus()
  await page.keyboard.press("Enter")
  await change(page).getByRole("button", { name: "Weiter bearbeiten" }).focus()
  await page.keyboard.press("Enter")
  await expect(titel(page)).toHaveValue("Brotbackkurs")

  await page.getByRole("button", { name: "Verlauf" }).focus()
  await page.keyboard.press("Enter")
  await expect(page.getByRole("heading", { name: "Verlauf" })).toBeFocused()
  await page.keyboard.press("Tab")
  await page.keyboard.press("Enter")
  await expect(page.getByRole("button", { name: "Verlauf" })).toBeFocused()
})

test("a photo's description comes back from its own history", async ({ page, site }) => {
  await logIn(page, site)
  await page.goto(`${site.url}/panel/#/medien/md_01JFQB00000000000000000000`)
  const alt = page.getByRole("group", { name: "Deutsch" }).getByRole("textbox", { name: "Beschreibung" })
  const before = await alt.inputValue()
  await alt.fill("Brote im Ofen")
  await publish(page)
  await page.getByRole("button", { name: "Verlauf" }).click()
  await entry(page, "Älteste Fassung").click()
  await bringBack(page).click()
  await goOn(page)
  await expect(alt).toHaveValue(before)
})

test("a page whose page above is gone too says so, and comes back with it", async ({ page, site }) => {
  await logIn(page, site)
  for (const id of [KURS, "pg_01JFQ9TERM0000000000000000"]) {
    await open(page, site, id)
    await openSettings(page)
    await page.getByRole("button", { name: "Seite löschen" }).click()
    await page.getByRole("dialog").getByRole("button", { name: "Seite löschen" }).click()
    await expect(page.getByText("ist gelöscht und liegt im Papierkorb.")).toBeVisible()
  }
  await page.goto(`${site.url}/panel/#/papierkorb`)
  await page.getByRole("button", { name: "„Brotbackkurs“ zurückholen" }).click()

  const dialog = page.getByRole("dialog", { name: "„Brotbackkurs“ zurückholen" })
  await expect(dialog).toContainText("Die Seite darüber gibt es nicht mehr.")
  await dialog.getByRole("button", { name: "Zusammen mit „Termine“ zurückholen" }).click()

  await expect(page.getByRole("status").filter({ hasText: "Mit ihr kam 1 weitere Seite zurück." })).toBeVisible()
  expect((await page.request.get(`${site.url}/termine/brotbackkurs/`)).status()).toBe(200)
})

test("an admin deletes something for good after one question, and an editor can't", async ({ browser, page, site }) => {
  await logIn(page, site)
  await open(page, site, KONTAKT)
  await openSettings(page)
  await page.getByRole("button", { name: "Seite löschen" }).click()
  await page.getByRole("dialog").getByRole("button", { name: "Seite löschen" }).click()
  await expect(page.getByText("ist gelöscht und liegt im Papierkorb.")).toBeVisible()
  await site.createEditor("ben@backstube-moewe.test", "Roggen und Dinkel 42")
  const ben = await (await browser.newContext({ locale: "de-DE" })).newPage()
  await ben.goto(`${site.url}/panel/#/papierkorb`)
  await ben.getByLabel("E-Mail-Adresse").fill("ben@backstube-moewe.test")
  await ben.getByLabel("Passwort").fill("Roggen und Dinkel 42")
  await ben.getByRole("button", { name: "Anmelden" }).click()
  await expect(ben.getByRole("button", { name: "„Kontakt“ zurückholen" })).toBeVisible()
  await expect(ben.getByRole("button", { name: /endgültig löschen/i })).toHaveCount(0)
  await ben.context().close()

  await page.goto(`${site.url}/panel/#/papierkorb`)
  await page.getByRole("button", { name: "„Kontakt“ endgültig löschen" }).click()
  const dialog = page.getByRole("dialog", { name: "„Kontakt“ endgültig löschen?" })
  await dialog.getByRole("button", { name: "Abbrechen" }).click()
  await expect(page.getByRole("button", { name: "„Kontakt“ zurückholen" })).toBeVisible()
  await page.getByRole("button", { name: "„Kontakt“ endgültig löschen" }).click()
  await dialog.getByRole("button", { name: "Endgültig löschen" }).click()

  await expect(page.getByRole("status").filter({ hasText: "„Kontakt“ ist endgültig gelöscht." })).toBeVisible()
  await expect(page.getByText("Der Papierkorb ist leer.")).toBeVisible()
})

test.describe("on the starter", () => {
  test.use({ fixture: "starter" })

  test("what stands on every page has a history too", async ({ page, site }) => {
    await logIn(page, site)
    await page.goto(`${site.url}/panel/#/seiten/pg_0000000000000000000000S1TE`)
    const telefon = page.getByRole("textbox", { name: "Telefon" }).first()
    const before = await telefon.inputValue()
    await telefon.fill("04298 999999")
    await publish(page)
    await page.getByRole("button", { name: "Verlauf" }).click()
    await page.getByRole("region", { name: "Verlauf" }).getByRole("listitem").nth(1).getByRole("button").click()
    await bringBack(page).click()
    await goOn(page)
    await expect(telefon).toHaveValue(before)
  })
})

test("the whole website's history is there by person and by Page, and leads to the change on its Page", async ({ page, site }) => {
  await site.publishAsColleague(KURS, { title: ["Brotbackkurs", "Kurs"] })
  await logIn(page, site)
  await open(page, site, KONTAKT)
  await titel(page).fill("Kontakt und Anfahrt")
  await publish(page)
  await page.goto(`${site.url}/panel/`)
  await page.getByRole("region", { name: "Zuletzt geändert" }).getByRole("link", { name: "Alle" }).click()
  const lines = page.getByRole("list", { name: "Alle Änderungen" }).getByRole("listitem")
  await expect(lines).toHaveText([/Kontakt und Anfahrt.*Du, heute/, /Kurs.*Titel: „Kurs“ statt „Brotbackkurs“/])

  await page.getByRole("combobox", { name: "Von wem" }).selectOption({ label: "anna@backstube-moewe.test (du)" })
  await expect(lines).toHaveCount(1)
  await page.getByRole("combobox", { name: "Von wem" }).selectOption({ label: "Von allen" })
  await page.getByRole("combobox", { name: "Auf welcher Seite" }).selectOption({ label: "Kurs" })
  await expect(lines).toHaveCount(1)
  await lines.getByRole("link").click()

  await expect(page.getByRole("heading", { name: "Verlauf" })).toBeVisible()
  await expect(change(page).getByRole("listitem")).toHaveText(["Titel: „Kurs“ statt „Brotbackkurs“"])
})
