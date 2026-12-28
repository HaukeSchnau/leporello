import type { Locator, Page } from "@playwright/test"
import { chooseTarget, ABLAUF, EMAIL, expect, KURS, openPage, PASSWORD, type Site, test } from "./site.ts"

// Every core Field type in the Formular, and the operations on a list's items.

const openKurs = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await openPage(page, "Brotbackkurs")
  return page.getByRole("region", { name: "Formular" })
}

const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const saved = (page: Page) => expect(status(page)).toContainText("Gespeichert")
const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
}

interface Change {
  readonly field: string
  readonly before: unknown
  readonly after: unknown
}

const changes = (page: Page) =>
  page.evaluate(async (id) => {
    const response = await fetch(`/panel/api/pages/${id}`)
    const body: { changeSet: { changes: ReadonlyArray<Change> } | null } = await response.json()
    return body.changeSet?.changes ?? []
  }, KURS)

const liveFields = async (site: Site): Promise<Record<string, unknown>> => JSON.parse(await site.read("content/termine/brotbackkurs/page.json")).fields

const values = (inputs: Locator) => inputs.evaluateAll((elements) => elements.map((element) => (element instanceof HTMLInputElement || element instanceof HTMLTextAreaElement ? element.value : null)))

const ULID = /^it_[0-9A-HJKMNP-TV-Z]{26}$/
const ulidTime = (id: string) => [...id.slice(3, 13)].reduce((ms, char) => ms * 32 + "0123456789ABCDEFGHJKMNPQRSTVWXYZ".indexOf(char), 0)

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("every core Field type is edited and published, and the stored values pass check", async ({ page, site }) => {
      const formular = await openKurs(page, site)
      const field = (label: string) => formular.getByLabel(label, { exact: true })

      // An image Field shows the file it holds; uploads.spec.ts picks and uploads, and rich text has its own tests.
      await expect(formular.getByRole("group", { name: "Bild (Pflichtfeld)" })).toContainText("Ein Laib Brot")

      await field("Titel (Pflichtfeld)").fill("Brotbackkurs am Abend")
      await field("Untertitel").fill("Sauerteig\nfür Einsteiger")
      const anmeldung = page.getByRole("group", { name: "Anmeldung", exact: true })
      await chooseTarget(anmeldung, "https://example.org/anmeldung", /Andere Website/)
      await field("Beginn (Pflichtfeld)").fill("2027-03-01T18:30")
      await field("Ende").fill("2027-03-01")
      await field("Einlass").fill("18:00")
      await field("Preis").fill("12,345")
      await field("Preis").blur()
      await expect(field("Preis")).toHaveAccessibleDescription("Höchstens 2 Nachkommastellen.")
      await field("Preis").fill("55,5")
      // JavaScript would round this one, so it is refused rather than stored as another number.
      await field("Plätze").fill("9007199254740993")
      await field("Plätze").blur()
      await expect(field("Plätze")).toHaveAccessibleDescription("Bitte gib eine Zahl ein.")
      await field("Plätze").fill("10")
      await formular.getByRole("combobox", { name: "Kategorie" }).selectOption({ label: "Fest" })
      await formular.getByRole("switch", { name: "Ausgebucht" }).check()
      await field("Telefon").fill("+49 4298 999")
      await field("E-Mail").fill("abends@example.org")
      await formular.getByRole("group", { name: "Eintrag 2" }).getByLabel("Schritt (Pflichtfeld)").fill("Brote formen und backen")
      await expect(status(page)).toContainText("Gespeichert: 13 Änderungen")

      await publish(page)
      expect(await liveFields(site)).toMatchObject({
        title: "Brotbackkurs am Abend",
        untertitel: "Sauerteig\nfür Einsteiger",
        anmeldung: "https://example.org/anmeldung",
        start: "2027-03-01T18:30",
        ende: "2027-03-01",
        einlass: "18:00",
        preis: 55.5,
        plaetze: 10,
        kategorie: "fest",
        ausgebucht: true,
        telefon: "+49 4298 999",
        email: "abends@example.org",
        ablauf: [
          { id: ABLAUF[0], fields: { zeit: "10:00", schritt: "Sauerteig ansetzen" } },
          { id: ABLAUF[1], fields: { zeit: "12:00", schritt: "Brote formen und backen" } },
        ],
      })
      expect(await site.check()).toEqual([])
    })

    test("list items are added, moved and removed, and a new item gets a ULID it_ ID", async ({ page, site }) => {
      const formular = await openKurs(page, site)
      const ablauf = formular.getByRole("group", { name: "Ablauf" })
      const schritte = ablauf.getByLabel("Schritt (Pflichtfeld)")

      await ablauf.getByRole("button", { name: "Zu „Ablauf“ hinzufügen" }).click()
      const added = ablauf.getByRole("group", { name: "Eintrag 3" })
      await added.getByLabel("Uhrzeit (Pflichtfeld)").fill("14:00")
      await added.getByLabel("Schritt (Pflichtfeld)").fill("Backen")
      await added.getByLabel("Schritt (Pflichtfeld)").blur()
      await saved(page)
      const after = (await changes(page)).find((change) => change.field === "ablauf")?.after
      expect(after).toEqual([
        { id: ABLAUF[0], fields: { zeit: "10:00", schritt: "Sauerteig ansetzen" } },
        { id: ABLAUF[1], fields: { zeit: "12:00", schritt: "Brote formen" } },
        { id: expect.stringMatching(ULID), fields: { zeit: "14:00", schritt: "Backen" } },
      ])
      const id: string = Array.isArray(after) ? after[2].id : ""
      // A ULID starts with the milliseconds it was minted at.
      expect(Math.abs(ulidTime(id) - Date.now())).toBeLessThan(10 * 60_000)

      // dnd-kit's keyboard sorting: Space lifts, the arrows move, Space drops, and each step is announced.
      const announced = (text: string) => expect(page.getByRole("status").filter({ hasText: text })).toBeAttached()
      await ablauf.getByRole("button", { name: "Eintrag 3 verschieben" }).focus()
      await page.keyboard.press("Space")
      await announced("Eintrag 3 ist jetzt an Stelle 3.")
      // dnd-kit hears no arrow key in the first milliseconds after the lift, which only a test is fast enough to hit.
      await page.waitForTimeout(100)
      await page.keyboard.press("ArrowUp")
      await announced("Eintrag 3 ist jetzt an Stelle 2.")
      await page.keyboard.press("ArrowUp")
      await announced("Eintrag 3 ist jetzt an Stelle 1.")
      await page.keyboard.press("Space")
      await expect.poll(() => values(schritte)).toEqual(["Backen", "Sauerteig ansetzen", "Brote formen"])

      await ablauf.getByRole("button", { name: "Eintrag 2 entfernen" }).click()
      await expect.poll(() => values(schritte)).toEqual(["Backen", "Brote formen"])
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect.poll(() => values(schritte)).toEqual(["Backen", "Sauerteig ansetzen", "Brote formen"])
      await ablauf.getByRole("button", { name: "Eintrag 3 entfernen" }).click()
      await expect.poll(() => values(schritte)).toEqual(["Backen", "Sauerteig ansetzen"])

      await publish(page)
      expect((await liveFields(site)).ablauf).toEqual([
        { id, fields: { zeit: "14:00", schritt: "Backen" } },
        { id: ABLAUF[0], fields: { zeit: "10:00", schritt: "Sauerteig ansetzen" } },
      ])
      expect(await site.check()).toEqual([])
    })

    test("an item moves when its handle is dragged", async ({ page, site }) => {
      const formular = await openKurs(page, site)
      const ablauf = formular.getByRole("group", { name: "Ablauf" })
      // The mouse doesn't scroll, so the list comes on screen first.
      await ablauf.getByRole("button", { name: "Zu „Ablauf“ hinzufügen" }).scrollIntoViewIfNeeded()
      const from = await ablauf.getByRole("button", { name: "Eintrag 1 verschieben" }).boundingBox()
      const to = await ablauf.getByRole("group", { name: "Eintrag 2" }).boundingBox()
      if (from === null || to === null) throw new Error("The list is not on screen")

      await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2)
      await page.mouse.down()
      await page.mouse.move(from.x + from.width / 2, to.y + to.height - 4, { steps: 12 })
      await page.mouse.up()
      await expect.poll(() => values(ablauf.getByLabel("Schritt (Pflichtfeld)"))).toEqual(["Brote formen", "Sauerteig ansetzen"])
      await saved(page)
      expect(await changes(page)).toEqual([{ field: "ablauf", before: expect.any(Array), after: [expect.objectContaining({ id: ABLAUF[1] }), expect.objectContaining({ id: ABLAUF[0] })] }])
    })

    test("a reason nobody causes by editing says whom to tell, with the server's own words small below", async ({ page, site }) => {
      const formular = await openKurs(page, site)
      const reason = "content[0]: must be a node with a type"
      await page.route("**/panel/api/pages/*/change-set", (route) =>
        route.request().method() !== "PUT" ? route.fallback() : route.fulfill({ status: 422, json: { error: "x", code: "invalid", problems: [{ field: "raum", code: "invalidValue", message: reason }, { field: "bild", code: "invalidValue", message: "is required" }] } }),
      )
      const raum = formular.getByLabel("Raum", { exact: true })
      await raum.fill("Keller")
      await raum.blur()
      await expect(raum).toHaveAccessibleDescription(`Das lässt sich so nicht speichern. Sag bitte Bescheid, wer eure Website betreut. Grund: ${reason}`)
      await expect(formular.locator(".problem-why")).toHaveText(`Grund: ${reason}`)
      if (process.env.LEPORELLO_SHOTS !== undefined)
        for (const colorScheme of ["light", "dark"] as const) {
          await page.emulateMedia({ colorScheme })
          await formular.locator(".problem-why").evaluate((element) => element.scrollIntoView({ block: "center" }))
          await page.screenshot({ path: `${process.env.LEPORELLO_SHOTS}/grund-${width}-${colorScheme}.png` })
        }

      // What no Field shows is told in the notice, by the Field's name.
      await page.route("**/change-set/publish", (route) => route.fulfill({ status: 422, json: { error: "x", code: "invalid", problems: [{ field: "raum", code: "invalidValue", message: "is required" }] } }))
      await page.unroute("**/panel/api/pages/*/change-set")
      await raum.fill("Speicher")
      await saved(page)
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(page.getByText("Veröffentlichen ging nicht: „Raum“: Bitte füll dieses Feld aus.")).toBeVisible()
    })

    test("a server-side validation problem shows at its Field", async ({ page, site }) => {
      const formular = await openKurs(page, site)
      const email = formular.getByLabel("E-Mail", { exact: true })

      // The panel only checks an address's shape; the server's check also wants a domain with a dot.
      await email.fill("anna@backstube")
      await email.blur()
      await expect(email).toHaveAccessibleDescription(/Bitte gib eine E-Mail-Adresse wie name@beispiel\.de an\./)
      await formular.getByLabel("Raum", { exact: true }).fill("Keller")
      await formular.getByLabel("Raum", { exact: true }).blur()
      await expect(status(page)).toContainText("Noch nicht alles gespeichert")
      expect(await changes(page)).toEqual([{ field: "raum", before: "Backstube", after: "Keller" }])
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(email, "The press leads to what is wrong.").toBeFocused()

      await email.fill("anna@backstube.test")
      await email.blur()
      await expect(email).toHaveAccessibleDescription("")
      await expect(page.getByRole("button", { name: "Veröffentlichen", exact: true })).toBeEnabled()
    })

    test("clearing an optional select stores null, and so does emptying a list", async ({ page, site }) => {
      const formular = await openKurs(page, site)
      await formular.getByRole("combobox", { name: "Kategorie" }).selectOption({ label: "Keine Auswahl" })
      const ablauf = formular.getByRole("group", { name: "Ablauf" })
      await ablauf.getByRole("button", { name: "Eintrag 2 entfernen" }).click()
      await ablauf.getByRole("button", { name: "Eintrag 1 entfernen" }).click()
      await saved(page)
      expect(await changes(page)).toEqual([
        { field: "kategorie", before: "kurs", after: null },
        { field: "ablauf", before: expect.any(Array), after: null },
      ])

      await publish(page)
      expect(await liveFields(site)).toMatchObject({ kategorie: null, ablauf: null })
      expect(await site.check()).toEqual([])
    })
  })
}
