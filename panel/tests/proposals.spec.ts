import type { Page } from "@playwright/test"
import * as Schema from "effect/Schema"
import { EMAIL, expect, KURS, PASSWORD, type Site, test } from "./site.ts"

// Anna's Assistant proposes over /mcp, and she decides in the panel at the URL it handed her.

const Proposed = Schema.Struct({ id: Schema.String, reviewUrl: Schema.String })
const Standing = Schema.Struct({ status: Schema.String, reason: Schema.NullOr(Schema.String) })
const KursFile = Schema.fromJsonString(Schema.Struct({ fields: Schema.Record(Schema.String, Schema.Unknown) }))

const propose = async (site: Site, note: string, changes: ReadonlyArray<unknown>) => Schema.decodeUnknownSync(Proposed)(await site.assistant("propose_change", { note, changes }))
const standing = async (site: Site, id: string) => Schema.decodeUnknownSync(Standing)(await site.assistant("get_proposal", { id }))
const live = async (site: Site) => Schema.decodeUnknownSync(KursFile)(await site.read("content/termine/brotbackkurs/page.json")).fields

/** Opens the URL the Assistant handed out, in a browser that is not logged in, and logs in there. */
const openReview = async (page: Page, site: Site, reviewUrl: string) => {
  // The URL names the Site's canonical host; the test's server answers on localhost.
  await page.goto(`${site.url}${new URL(reviewUrl).pathname}`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(review(page)).toBeVisible()
}

const review = (page: Page) => page.getByRole("region", { name: "Vorschlag", exact: true })
const change = (page: Page, label: string) => review(page).getByRole("group", { name: label, exact: true })
const accept = (page: Page) => page.getByRole("button", { name: /veröffentlichen$/i })
const preview = (page: Page) => page.frameLocator('iframe[title="Vorschau der Seite"]')

for (const width of [390, 1440]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("a Proposal shows before, after and a preview at its URL, and accepting applies exactly that", async ({ page, site }) => {
      const { id, reviewUrl } = await propose(site, "Der Kurs zieht um", [
        { op: "set", page: KURS, field: "title", value: "Brotbackkurs am Hafen" },
        { op: "set", page: KURS, field: "teaser", value: "Mit **Roggen** und [Anfahrt](https://hafen.example/weg)" },
        { op: "add_section", page: "backstube", type: "text", variant: "normal", tone: "hell", fields: { text: "## Neu am Hafen\n\nWir backen **draußen**." } },
        {
          op: "create_page",
          template: "termin",
          path: "termine/osterbacken",
          fields: { title: "Osterbacken", teaser: "Mit *bunten* Hasen", bild: "md_01JFQB00000000000000000000", start: "2027-03-27T10:00" },
        },
      ])

      await openReview(page, site, reviewUrl)

      await expect(page).toHaveURL(`${site.url}/panel/#/vorschlaege/${id}`)
      await expect(review(page)).toContainText("Wartet auf deine Entscheidung")
      await expect(review(page)).toContainText("Von claude.ai (Claude)")
      await expect(change(page, "Titel")).toContainText(/Jetzt online\s*Brotbackkurs\s*Vorschlag\s*Brotbackkurs am Hafen/)
      await expect(change(page, "Kurztext").getByText("Roggen", { exact: true })).toHaveCSS("font-weight", "700")
      await expect(change(page, "Kurztext")).toContainText("https://hafen.example/weg")
      const section = change(page, "Neuer Abschnitt: Text")
      await expect(section).toContainText("Neu am Hafen")
      await expect(section).toContainText("Wir backen draußen.")
      const created = change(page, "Neue Seite: Termin")
      await expect(created).toContainText("Mit bunten Hasen")
      await expect(created).toContainText("Samstag, 27. März 2027, 10:00 Uhr")
      await expect(review(page)).not.toContainText('"type"')

      await expect(preview(page).locator("h1")).toHaveText("Brotbackkurs am Hafen")
      await page.getByRole("group", { name: "Seite in der Vorschau" }).getByRole("button", { name: "Osterbacken" }).click()
      await expect(preview(page).locator("h1")).toHaveText("Osterbacken")
      expect((await live(site))["title"]).toBe("Brotbackkurs")
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

      await accept(page).click()

      await expect(review(page)).toContainText("Online")
      await expect(accept(page)).toHaveCount(0)
      expect((await standing(site, id)).status).toBe("live")
      await page.goto(`${site.url}/termine/brotbackkurs/`)
      await expect(page.locator("h1")).toHaveText("Brotbackkurs am Hafen")
      await page.goto(`${site.url}/backstube/`)
      await expect(page.getByText("Wir backen draußen.")).toBeVisible()
      await page.goto(`${site.url}/termine/osterbacken/`)
      await expect(page.locator("h1")).toHaveText("Osterbacken")
    })

    test("a Proposal revised while it is open is not accepted, and shows what it became", async ({ page, site }) => {
      const { id, reviewUrl } = await propose(site, "Neuer Titel", [{ op: "set", page: KURS, field: "title", value: "Brotbackkurs am Hafen" }])
      await openReview(page, site, reviewUrl)
      await expect(change(page, "Titel")).toContainText("Brotbackkurs am Hafen")
      const file = `content/.changes/pending/${id}.json`
      await site.write(file, (await site.read(file)).replace("Brotbackkurs am Hafen", "Kauf jetzt!"))

      await accept(page).click()

      await expect(page.getByRole("alert")).toContainText("Online ist davon nichts")
      await expect(change(page, "Titel")).toContainText("Kauf jetzt!")
      expect((await live(site))["title"]).toBe("Brotbackkurs")
    })

    test("rejecting with a reason tells the Assistant why", async ({ page, site }) => {
      const { id, reviewUrl } = await propose(site, "Neuer Titel", [{ op: "set", page: KURS, field: "title", value: "Brotbackkurs am Hafen" }])
      await openReview(page, site, reviewUrl)

      await page.getByRole("button", { name: "Ablehnen" }).click()
      await page.getByLabel(/^Grund/).fill("Der Kurs bleibt in der Backstube.")
      await page.getByRole("button", { name: "Vorschlag ablehnen" }).click()

      await expect(review(page)).toContainText("Abgelehnt")
      await expect(review(page)).toContainText("Grund: Der Kurs bleibt in der Backstube.")
      expect(await standing(site, id)).toMatchObject({ status: "rejected", reason: "Der Kurs bleibt in der Backstube." })
      expect((await live(site))["title"]).toBe("Brotbackkurs")
    })

    test("a Field changed online since is resolved before the Proposal is accepted", async ({ page, site }) => {
      const { reviewUrl } = await propose(site, "Neuer Titel", [
        { op: "set", page: KURS, field: "title", value: "Brotbackkurs am Hafen" },
        { op: "set", page: KURS, field: "raum", value: "Pier 3" },
      ])
      await site.publishAsColleague(KURS, { title: ["Brotbackkurs", "Brotbackkurs für alle"] })
      await openReview(page, site, reviewUrl)
      await expect(change(page, "Titel")).toContainText("inzwischen online geändert")
      await expect(accept(page)).toBeDisabled()

      const keepLive = page.getByRole("radiogroup", { name: "Titel" }).getByRole("radio", { name: /Diese Fassung behalten/ })
      await keepLive.click()
      await site.publishAsColleague(KURS, { title: ["Brotbackkurs für alle", "Brotbackkurs für Kinder"] })
      await page.getByRole("button", { name: "Weiter mit dieser Auswahl", exact: true }).click()

      // Someone published once more meanwhile, so the choice counts for nothing yet.
      await expect(page.getByRole("alert")).toContainText("Es wurde nichts übernommen.")
      await expect(keepLive).toContainText("Brotbackkurs für Kinder")
      await expect(keepLive).not.toBeChecked()
      await keepLive.click()
      await page.getByRole("button", { name: "Weiter mit dieser Auswahl", exact: true }).click()

      await expect(change(page, "Titel")).toHaveCount(0)
      await accept(page).click()
      await expect(review(page)).toContainText("Online")
      expect(await live(site)).toMatchObject({ title: "Brotbackkurs für Kinder", raum: "Pier 3" })
    })

    test("an editor shares a preview link for a Proposal they found on the start page", async ({ page, site, browser }) => {
      await propose(site, "Neuer Titel", [{ op: "set", page: KURS, field: "title", value: "Brotbackkurs am Hafen" }])
      await site.createEditor("ben@backstube-moewe.test", "Roggen und Dinkel 42")
      await page.goto(`${site.url}/panel/`)
      await page.getByLabel("E-Mail-Adresse").fill("ben@backstube-moewe.test")
      await page.getByLabel("Passwort").fill("Roggen und Dinkel 42")
      await page.getByRole("button", { name: "Anmelden" }).click()
      await page.getByRole("list", { name: "Noch nicht online" }).getByRole("link", { name: /^Neuer Titel/ }).click()

      const share = page.getByRole("region", { name: "Jemandem zeigen" })
      await page.context().grantPermissions(["clipboard-read", "clipboard-write"])
      await share.getByRole("button", { name: "Jemandem zeigen" }).click()
      await expect(share).toContainText("Kopiert. Wer den Link hat, liest den Vorschlag ohne Anmeldung")
      const url = new URL(await page.evaluate(() => navigator.clipboard.readText()))

      const visitor = await browser.newContext()
      const tab = await visitor.newPage()
      await tab.goto(`${site.url}${url.pathname}`)
      await expect(tab.locator("h1")).toHaveText("Brotbackkurs am Hafen")
      await expect(tab.getByRole("status")).toContainText("Vorschau, noch nicht veröffentlicht")
      await visitor.close()
    })
  })
}
