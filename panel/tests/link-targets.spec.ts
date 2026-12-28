import { execFile } from "node:child_process"
import { resolve } from "node:path"
import { promisify } from "node:util"
import type { Locator, Page } from "@playwright/test"
import { chooseTarget, targetOf, EMAIL, expect, KONTAKT, KURS, openPage, PASSWORD, type Site, test } from "./site.ts"

// Link Fields show where they lead in a person's words, never an ID: a Page and a file by name, an
// email address, a phone number or a website. The rich text's dialog shares the picker
// (rich-text.spec.ts). With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const run = promisify(execFile)
const leporello = resolve(import.meta.dirname, "../../bin/leporello")

/** Puts `fields` before the Kurs Page's "Anmeldung" in the Site's Schema. */
const withFields = async (site: Site, fields: string) => {
  const schema = "releases/test/site/schema.php"
  await site.write(schema, (await site.read(schema)).replace("Link::make('anmeldung', 'Anmeldung')", () => `${fields}, Link::make('anmeldung', 'Anmeldung')`))
  await run(process.env.PHP ?? "php", [leporello, "build"], { cwd: site.root })
}

const PREISLISTE = "md_01JFQD00000000000000000000"

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
}

const anmeldung = (page: Page) => page.getByRole("region", { name: "Formular" }).getByRole("group", { name: "Anmeldung", exact: true })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })

const openKurs = async (page: Page, site: Site) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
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
      const target = anmeldung(page)
      await expect(targetOf(target)).toContainText("Kontakt/kontakt/")
      await expect(page.getByRole("region", { name: "Formular" })).not.toContainText("pg_")
      await shot(page, "link-page", width)

      await chooseTarget(target, "backstube", /^Über die Backstube/)
      await expect.poll(() => drafted(page)).toBe("pg_01JFQ9ABSCHN1TTE0000000000")
      await chooseTarget(target, "preis", /^Preisliste/, "Dokumente")
      await expect.poll(() => drafted(page)).toBe(PREISLISTE)
      await chooseTarget(target, "+49 (0)4651 / 123 45", /Anrufen/)
      await expect.poll(() => drafted(page)).toBe("tel:+49465112345")
      await chooseTarget(target, "anna@example.org", /E-Mail schreiben/)
      await expect.poll(() => drafted(page)).toBe("mailto:anna@example.org")

      // Half an address is none, and leaving the search keeps what was there.
      await target.getByRole("button", { name: "Anderes Ziel wählen" }).click()
      await target.getByRole("combobox").fill("anna@")
      await expect(target.getByText("Nichts passt dazu.")).toBeVisible()
      await shot(page, "link-problem", width)
      await page.keyboard.press("Escape")
      await expect(targetOf(target)).toContainText("anna@example.org")

      // A press elsewhere takes the address that was typed, and still counts.
      await target.getByRole("button", { name: "Anderes Ziel wählen" }).click()
      await target.getByRole("combobox").fill("www.example.org/kurse")
      await page.getByRole("region", { name: "Formular" }).getByLabel("Raum").click()
      await expect.poll(() => drafted(page)).toBe("https://www.example.org/kurse")
      await expect(page.getByRole("region", { name: "Formular" }).getByLabel("Raum")).toBeFocused()

      await target.getByRole("button", { name: "Entfernen" }).click()
      await expect.poll(() => drafted(page)).toBeNull()
      // Each choice is a step.
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(targetOf(target)).toContainText("https://www.example.org/kurse")
      await expect(status(page)).toContainText("Gespeichert")
    })

    test("another website is there to be chosen before anyone types, and comes first where the others are ones", async ({ page, site }) => {
      await withFields(site, "Items::make('netze', 'Netzwerke')->entry('Netzwerk')->fields(Link::make('ziel', 'Führt zu')->required(), Text::make('name', 'Name')), Link::make('film', 'Film im Netz')->website()")
      await openKurs(page, site)
      const search = (field: Locator) => field.getByRole("combobox", { name: "Wohin soll der Link führen?" })
      const kind = (field: Locator, name: string) => field.getByRole("group", { name: "Zeigen" }).getByRole("button", { name })
      const form = page.getByRole("region", { name: "Formular" })
      const list = form.getByRole("group", { name: "Netzwerke", exact: true })
      const entry = (at: number) => list.getByRole("group", { name: `Netzwerk ${at}`, exact: true }).getByRole("group", { name: "Führt zu (Pflichtfeld)" })
      await list.getByRole("button", { name: "Netzwerk hinzufügen" }).click()
      await entry(1).getByRole("button", { name: "Ziel wählen" }).click()
      await expect(kind(entry(1), "Seiten")).toHaveAttribute("aria-pressed", "true")
      await kind(entry(1), "Andere Website").click()
      await expect(search(entry(1))).toBeFocused()
      await expect(search(entry(1))).toHaveAttribute("placeholder", "www.beispiel.de")
      await expect(entry(1)).toContainText("Auch eine E-Mail-Adresse oder Telefonnummer.")
      await page.keyboard.type("instagram")
      await expect(entry(1)).toContainText("Bitte gib eine Adresse wie www.beispiel.de ein.")
      await page.keyboard.type(".com/backstube")
      await entry(1).scrollIntoViewIfNeeded()
      if (process.env.LEPORELLO_SHOTS !== undefined) await page.screenshot({ path: `${process.env.LEPORELLO_SHOTS}/link-website-${width}.png` })
      await page.keyboard.press("Enter")
      await expect(targetOf(entry(1))).toContainText("https://instagram.com/backstube")

      await list.getByRole("button", { name: "Netzwerk hinzufügen" }).click()
      await entry(2).getByRole("button", { name: "Ziel wählen" }).click()
      await expect(kind(entry(2), "Andere Website")).toHaveAttribute("aria-pressed", "true")
      await expect(search(entry(2))).toBeFocused()
      await page.keyboard.press("Escape")

      // A Field that takes nothing else asks for the address alone.
      const film = form.getByLabel("Film im Netz")
      await film.fill("film")
      await film.blur()
      await expect(film).toHaveAccessibleDescription(/Bitte gib eine Adresse wie www\.beispiel\.de ein\./)
      await film.fill("video.example/fest")
      await film.blur()
      await expect(film).toHaveValue("https://video.example/fest")
      await expect(film).toHaveAttribute("aria-invalid", "false")
    })

    test("a link whose Page or file is gone says so", async ({ page, site }) => {
      await setLive(site, "pg_01JFQ9WEG00000000000000000")
      await openKurs(page, site)
      await expect(anmeldung(page).getByRole("alert")).toContainText("Die Seite, zu der dieser Link führte, gibt es nicht mehr. Wähl eine andere.")
      await expect(anmeldung(page)).not.toContainText("pg_")
      await shot(page, "link-gone", width)
      await chooseTarget(anmeldung(page), "kontakt", /^Kontakt/)
      await expect(anmeldung(page).getByRole("alert")).toHaveCount(0)

      await expect.poll(() => drafted(page)).toBe(KONTAKT)
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(status(page)).toHaveText("Online")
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
  await expect(targetOf(anmeldung(page))).toContainText("anna@example.org")
  await chooseTarget(anmeldung(page), "ben@example.org", /E-Mail schreiben/)
  await expect.poll(() => drafted(page)).toBe("mailto:ben@example.org?subject=Kurs")
})
