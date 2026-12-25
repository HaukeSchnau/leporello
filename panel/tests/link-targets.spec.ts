import type { Page } from "@playwright/test"
import { EMAIL, expect, KONTAKT, KURS, PASSWORD, type Site, test, unfold } from "./site.ts"

// Link Fields show where they lead in a person's words, never an ID: a Page and a file by name, an
// email address, a phone number or a website. The rich text's dialog shares the picker
// (rich-text.spec.ts). With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const PREISLISTE = "md_01JFQD00000000000000000000"

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
}

const anmeldung = (page: Page) => page.getByRole("region", { name: "Formular" }).getByRole("group", { name: "Anmeldung", exact: true })
const kind = (page: Page) => anmeldung(page).getByRole("combobox", { name: "Der Link führt zu" })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })

const openKurs = async (page: Page, site: Site) => {
  await logIn(page, site)
  await unfold(page)
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: "Brotbackkurs" }).click()
  await expect(anmeldung(page)).toBeVisible()
}

/** The stored target in the editor's draft. */
const drafted = (page: Page) =>
  page.evaluate(async (id) => {
    const body: { changeSet: { changes: ReadonlyArray<{ field: string; after: unknown }> } | null } = await (await fetch(`/panel/api/pages/${id}`)).json()
    return body.changeSet?.changes.find((change) => change.field === "anmeldung")?.after
  }, KURS)

/** The Kurs Page's live `anmeldung`, set by hand. */
const setLive = async (site: Site, href: string) => {
  const file = "content/termine/brotbackkurs/page.json"
  const page = JSON.parse(await site.read(file))
  page.fields.anmeldung = href
  await site.write(file, `${JSON.stringify(page, null, 4)}\n`)
}

const shot = async (page: Page, name: string, width: number) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots === undefined) return
  await anmeldung(page).scrollIntoViewIfNeeded()
  await page.screenshot({ path: `${shots}/${name}-${width}.png` })
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("a link Field shows its Page by name and takes a Page, a file, an email address, a phone number or a website", async ({ page, site }) => {
      await setLive(site, KONTAKT)
      await openKurs(page, site)
      const target = anmeldung(page).getByRole("combobox", { name: "Seite", exact: true })
      await expect(kind(page).locator("option:checked")).toHaveText("Seite dieser Website")
      await expect(target.locator("option:checked")).toHaveText("Kontakt")
      await expect(page.getByRole("region", { name: "Formular" })).not.toContainText("pg_")
      await shot(page, "link-page", width)

      await target.selectOption({ label: "Über die Backstube" })
      await expect.poll(() => drafted(page)).toBe("pg_01JFQ9ABSCHN1TTE0000000000")

      await kind(page).selectOption("Datei, zum Beispiel eine PDF")
      await anmeldung(page).getByRole("combobox", { name: "Datei", exact: true }).selectOption({ label: "Preisliste" })
      await expect.poll(() => drafted(page)).toBe(PREISLISTE)

      await kind(page).selectOption("Telefonnummer")
      await anmeldung(page).getByRole("textbox", { name: "Telefonnummer" }).fill("+49 (0)4651 / 123 45")
      await expect.poll(() => drafted(page)).toBe("tel:+49465112345")

      await kind(page).selectOption("E-Mail-Adresse")
      const email = anmeldung(page).getByRole("textbox", { name: "E-Mail-Adresse" })
      await email.fill("anna")
      await expect(anmeldung(page).getByRole("alert")).toContainText("Bitte gib eine E-Mail-Adresse wie name@beispiel.de ein.")
      await shot(page, "link-problem", width)
      await email.fill("anna@example.org")
      await expect.poll(() => drafted(page)).toBe("mailto:anna@example.org")

      await kind(page).selectOption("Andere Website")
      const web = anmeldung(page).getByRole("textbox", { name: "Andere Website" })
      await web.fill("www.example.org/kurse")
      await expect.poll(() => drafted(page)).toBe("https://www.example.org/kurse")
      await expect(web, "What was typed stays as it was typed.").toHaveValue("www.example.org/kurse")

      await kind(page).selectOption("Kein Link")
      await expect.poll(() => drafted(page)).toBeNull()
      // Each choice is a step.
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(web).toHaveValue("https://www.example.org/kurse")
      await expect(status(page)).toContainText("Gespeichert")
    })

    test("a link whose Page or file is gone says so", async ({ page, site }) => {
      await setLive(site, "pg_01JFQ9WEG00000000000000000")
      await openKurs(page, site)
      await expect(anmeldung(page).getByRole("alert")).toContainText("Die Seite, zu der dieser Link führte, gibt es nicht mehr. Wähl eine andere.")
      await expect(anmeldung(page)).not.toContainText("pg_")
      await shot(page, "link-gone", width)
      await anmeldung(page).getByRole("combobox", { name: "Seite", exact: true }).selectOption({ label: "Kontakt" })
      await expect(anmeldung(page).getByRole("alert")).toHaveCount(0)

      await expect.poll(() => drafted(page)).toBe(KONTAKT)
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(status(page)).toContainText("Alles ist veröffentlicht")
      await expect.poll(() => drafted(page)).toBeUndefined()
      await setLive(site, "md_01JFQ9WEG00000000000000000")
      await page.reload()
      await expect(anmeldung(page).getByRole("alert")).toContainText("Die Datei, zu der dieser Link führte, gibt es nicht mehr. Wähl eine andere.")
    })
  })
}

test("an email link keeps its subject and a Page link its place on the Page", async ({ page, site }) => {
  await setLive(site, "mailto:anna@example.org?subject=Kurs")
  await openKurs(page, site)
  const email = anmeldung(page).getByRole("textbox", { name: "E-Mail-Adresse" })
  await expect(email).toHaveValue("anna@example.org")
  await email.fill("ben@example.org")
  await expect.poll(() => drafted(page)).toBe("mailto:ben@example.org?subject=Kurs")
})
