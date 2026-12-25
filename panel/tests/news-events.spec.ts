import type { Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test } from "./site.ts"

// Events and news on the starter Site: an editor creates each as a Page of its Template, dates it, and
// the Sections `termine` and `aktuelles` list it once it is published. With LEPORELLO_SHOTS set to a
// folder, each run also saves screenshots there.

test.use({ fixture: "starter" })

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(page.getByRole("navigation", { name: "Seiten" })).toBeVisible()
}

/** Creates a Page of the Template under the Page `under` and leaves it open in the Formular. */
const create = async (page: Page, template: string, title: string, under: string) => {
  await page.getByRole("link", { name: "Leporello" }).click()
  await page.getByRole("link", { name: "+ Neue Seite" }).click()
  await page.getByRole("combobox", { name: "Vorlage" }).selectOption({ label: template })
  await page.getByRole("textbox", { name: "Titel" }).fill(title)
  // The Template says where its Pages lie, so there is nothing to choose.
  await expect(page.getByRole("textbox", { name: "Liegt unter" })).toHaveValue(under)
  await page.getByRole("button", { name: "Anlegen" }).click()
  const formular = page.getByRole("region", { name: "Formular" })
  await expect(formular.getByRole("heading", { name: title })).toBeVisible()
  return formular
}

const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen" }).click()
  await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("Veröffentlicht. Die Seite ist online.")
}

const shoot = async (page: Page, name: string) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots !== undefined) await page.screenshot({ path: `${shots}/${name}.png`, fullPage: true })
}

/** A day on the Site's calendar, some days from now, as a date input takes it and as a German Page prints it. */
const day = (ahead: number) => {
  const at = new Date(Date.now() + ahead * 86_400_000)
  return {
    value: at.toLocaleDateString("sv-SE", { timeZone: "Europe/Berlin" }),
    printed: at.toLocaleDateString("de-DE", { timeZone: "Europe/Berlin", day: "numeric", month: "long", year: "numeric" }),
  }
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("an editor creates an event, and it is in the list of upcoming events", async ({ page, site }) => {
      const [first, last] = [day(1), day(3)]
      const dates = `${first.printed}, 15:00 Uhr bis ${last.printed}`
      await logIn(page, site)

      const formular = await create(page, "Termin", "Plätzchen backen für Kinder", "Termine")
      await expect(page.getByRole("button", { name: "Veröffentlichen" })).toBeDisabled()
      await formular.getByLabel("Beginn (Pflichtfeld)").fill(`${first.value}T15:00`)
      await formular.getByLabel("Letzter Tag").fill(last.value)
      await formular.getByLabel("Kurztext").fill("Mit Ausstechern, Zuckerguss und viel Mehl.")
      await shoot(page, `termin-panel-${width}`)
      await publish(page)

      await page.goto(`${site.url}/termine/`)
      const entry = page.locator(".termine-eintrag").first()
      await expect(entry).toContainText(dates)
      await shoot(page, `termine-${width}`)
      await entry.getByRole("link", { name: "Plätzchen backen für Kinder" }).click()
      await expect(page).toHaveURL(`${site.url}/termine/plaetzchen-backen-fuer-kinder/`)
      await expect(page.locator(".seitenkopf-wann")).toHaveText(dates)
      await shoot(page, `termin-${width}`)
    })

    test("an editor creates a news item, and Aktuelles lists it first", async ({ page, site }) => {
      const today = day(0)
      await logIn(page, site)

      const formular = await create(page, "Neuigkeit", "Der Ofen ist repariert", "Aktuelles")
      await formular.getByLabel("Datum (Pflichtfeld)").fill(today.value)
      await shoot(page, `neuigkeit-panel-${width}`)
      await publish(page)

      for (const path of ["/", "/aktuelles/"]) {
        await page.goto(`${site.url}${path}`)
        const entry = page.locator(".aktuelles-eintrag").first()
        await expect(entry).toContainText(today.printed)
        await expect(entry.getByRole("link", { name: "Der Ofen ist repariert" })).toHaveAttribute("href", "/aktuelles/der-ofen-ist-repariert/")
      }
      await shoot(page, `aktuelles-${width}`)
    })
  })
}
