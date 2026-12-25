import type { Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test, unfold } from "./site.ts"

// A link leads to one Section of a Page: on the open Page by the number and name the outline shows, on
// another Page as a place on it. The published link lands there. The link Field and the rich text's
// dialog share the picker. The starter's start Page has a button in its hero and a Kontakt Section.

test.use({ fixture: "starter" })

const FILE = "content/home/page.json"
const KONTAKT = "se_01MACDHR2T47RA0VJ0VT8G076K"

const open = async (page: Page, site: Site, title: string) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await unfold(page)
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: title }).click()
  await expect(card(page)).toBeVisible()
}

const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const block = (page: Page, position: number) => page.getByRole("navigation", { name: "Abschnitte" }).getByRole("button", { name: new RegExp(`^Abschnitt ${position}:`) })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen" }).click()
  await expect(status(page)).toContainText("online.")
}
const homeId = async (site: Site): Promise<string> => JSON.parse(await site.read(FILE)).id

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 844 } })

    test("a button leads to a Section of its own Page, and a visitor lands there", async ({ page, site }) => {
      await open(page, site, "Backstube Möwe")
      await block(page, 1).click()
      const target = card(page).getByRole("group", { name: "Knopf führt zu" })
      await target.getByRole("combobox", { name: "Der Link führt zu" }).selectOption("Abschnitt auf dieser Seite")
      const section = target.getByRole("combobox", { name: "Abschnitt", exact: true })
      await expect(section.getByRole("option").nth(1)).toHaveText("Abschnitt 1: Titelbild")
      await section.selectOption({ label: "Abschnitt 9: Kontakt" })
      await publish(page)

      await expect(target.getByRole("combobox", { name: "Der Link führt zu" }).locator("option:checked")).toHaveText("Abschnitt auf dieser Seite")
      await expect(section.locator("option:checked")).toHaveText("Abschnitt 9: Kontakt")
      await page.goto(`${site.url}/`)
      await page.getByRole("link", { name: "Zum Brotbackkurs" }).click()
      await expect(page).toHaveURL(`${site.url}/#${KONTAKT}`)
      await expect(page.getByRole("heading", { name: "So erreichst du uns" })).toBeInViewport()
    })

    test("a link in rich text leads to a Section of another Page, by name", async ({ page, site }) => {
      await open(page, site, "Brotbackkurs für Einsteiger")
      await block(page, 1).click()
      const editor = card(page).getByRole("textbox", { name: "Text (Pflichtfeld)" })
      await editor.click()
      await page.keyboard.press("ControlOrMeta+End")
      await page.keyboard.press("Enter")
      await page.keyboard.press("ControlOrMeta+k")
      const dialog = page.getByRole("dialog", { name: "Wohin führt der Link?" })
      await dialog.getByRole("combobox", { name: "Der Link führt zu" }).selectOption("Seite dieser Website")
      await dialog.getByRole("combobox", { name: "Seite", exact: true }).selectOption({ label: "Backstube Möwe" })
      const place = dialog.getByRole("combobox", { name: "Stelle auf der Seite" })
      await expect(place.locator("option:checked")).toHaveText("Anfang der Seite")
      await place.selectOption({ label: "Kontakt" })
      await dialog.getByRole("button", { name: "Übernehmen" }).click()
      await expect(editor.getByRole("link", { name: "Kontakt" })).toBeVisible()
      await publish(page)

      expect(await (await fetch(`${site.url}/termine/brotbackkurs/`)).text()).toContain(`<a href="/#${KONTAKT}">Kontakt</a>`)
    })
  })
}

test("a link whose Section is gone says so, also once the draft takes it away", async ({ page, site }) => {
  const home = await homeId(site)
  const gone = `${home}#se_01MACDHR2T47RA0VJ0VT8G0GNE`
  await site.write(FILE, (await site.read(FILE)).replace(/"ziel": "[^"]*"/, `"ziel": "${gone}"`))
  await open(page, site, "Backstube Möwe")
  await block(page, 1).click()
  const target = card(page).getByRole("group", { name: "Knopf führt zu" })
  await expect(target.getByRole("alert")).toContainText("Den Abschnitt, zu dem dieser Link führte, gibt es auf der Seite nicht mehr. Wähl einen anderen.")
  await expect(target).not.toContainText("se_")
  await target.getByRole("combobox", { name: "Abschnitt", exact: true }).selectOption({ label: "Abschnitt 9: Kontakt" })
  await expect(target.getByRole("alert")).toHaveCount(0)

  // Taking the Section away in the draft is told at once.
  await page.getByRole("button", { name: "Abschnitt 9 entfernen" }).click()
  await expect(target.getByRole("alert")).toContainText("gibt es auf der Seite nicht mehr")
})

test("a link to a Section that is gone from another Page says so too, and a place the Site's templates set stays", async ({ page, site }) => {
  const home = await homeId(site)
  const kurs: string = JSON.parse(await site.read("content/termine/brotbackkurs/page.json")).id
  const leadTo = async (fragment: string) => site.write(FILE, (await site.read(FILE)).replace(/"ziel": "[^"]*"/, `"ziel": "${kurs}#${fragment}"`))
  await leadTo("se_01MACDHR2T47RA0VJ0VT8G0GNE")
  await open(page, site, "Backstube Möwe")
  await block(page, 1).click()
  const target = card(page).getByRole("group", { name: "Knopf führt zu" })
  const place = target.getByRole("combobox", { name: "Stelle auf der Seite" })
  await expect(target.getByRole("alert")).toContainText("Den Abschnitt, zu dem dieser Link führte, gibt es auf der Seite nicht mehr.")
  await expect(place.locator("option:checked")).toHaveText("Abschnitt nicht mehr da")
  await place.selectOption({ label: "Anfang der Seite" })
  await expect(target.getByRole("alert")).toHaveCount(0)
  await page.getByRole("button", { name: "Schritt zurück" }).click()
  await expect.poll(() => page.evaluate(async (id) => (await (await fetch(`/panel/api/pages/${id}`)).json()).changeSet, home)).toBeNull()

  await leadTo("anfahrt")
  await page.reload()
  await block(page, 1).click()
  await expect(place.locator("option:checked")).toHaveText("Stelle „anfahrt“")
  await expect(target.getByRole("alert")).toHaveCount(0)
})

test("two Sections of one type are told apart by what they say", async ({ page, site }) => {
  const home = JSON.parse(await site.read(FILE))
  const text = home.fields.inhalt.find((section: { readonly type: string }) => section.type === "text")
  home.fields.inhalt.push({ ...text, id: "se_01MAC74CGM9EDGDE6JMH6SS674", fields: { ...text.fields, titel: "Unsere Geschichte" } })
  await site.write(FILE, `${JSON.stringify(home, null, 4)}\n`)
  await open(page, site, "Backstube Möwe")
  await block(page, 1).click()
  const target = card(page).getByRole("group", { name: "Knopf führt zu" })
  await target.getByRole("combobox", { name: "Der Link führt zu" }).selectOption("Abschnitt auf dieser Seite")
  await expect(target.getByRole("combobox", { name: "Abschnitt", exact: true }).getByRole("option", { name: /Text/ })).toHaveText(["Abschnitt 3: Text „Unsere Backstube“", "Abschnitt 10: Text „Unsere Geschichte“"])
})
