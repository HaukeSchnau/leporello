import { readdir, readFile, writeFile } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, go, KONTAKT, KURS, openPage, openSettings, PASSWORD, type Site, test, tree, unfold } from "./site.ts"

// "Rückgängig" after Publish, conflicts resolved Field by Field, the warning before Publish when the
// live Site moved under a draft, old drafts, and the undo history on the keyboard.

const logIn = async (page: Page, site: Site, hash = "") => {
  await page.goto(`${site.url}/panel/${hash}`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
}

const openKurs = async (page: Page, site: Site) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  await expect(page.getByRole("region", { name: "Formular" })).toBeVisible()
}

const BACKSTUBE = "pg_01JFQ9ABSCHN1TTE0000000000"
const HERO = "se_01JFQA0HER0000000000000000"

const titel = (page: Page) => page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })
const raum = (page: Page) => page.getByRole("textbox", { name: "Raum", exact: true })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const saved = (page: Page) => expect(status(page)).toContainText("Gespeichert")

const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
}

const live = async (site: Site): Promise<Record<string, unknown>> => JSON.parse(await site.read("content/termine/brotbackkurs/page.json")).fields
const heading = async (site: Site) => /<h1[^>]*>([^<]*)<\/h1>/.exec(await (await fetch(`${site.url}/termine/brotbackkurs/`)).text())?.[1]
const logEntry = async (site: Site, seq: number): Promise<Record<string, unknown>> =>
  JSON.parse(await site.read(`content/.changes/log/0000/${String(seq).padStart(8, "0")}.json`))

/** One choice in a conflict: the radio of a Field's row, by what it keeps. */
const choose = (page: Page, field: string, cta: string) => page.getByRole("radiogroup", { name: field }).getByRole("radio", { name: cta })

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("Rückgängig after Publish returns the live page to its earlier state through a Change set that reverts it", async ({ page, site }) => {
      await openKurs(page, site)
      await expect(page.getByRole("button", { name: "Schritt zurück" })).toBeVisible()
      await titel(page).fill("Brotbackkurs am Hafen")
      await publish(page)
      expect(await heading(site)).toBe("Brotbackkurs am Hafen")
      await expect(page.getByRole("button", { name: "Schritt zurück", disabled: false })).toHaveCount(0)

      await page.getByRole("button", { name: /^Letzte Änderung(en)? zurücknehmen$/ }).click()
      // It says what it takes back before it does.
      const asks = page.getByRole("dialog", { name: /^Letzte Änderung(en)? zurücknehmen\?$/ })
      await expect(asks).toContainText(/Du hast die Seite „Brotbackkurs am Hafen“ heute, \d\d?:\d\d veröffentlicht\./)
      await expect(asks.getByRole("listitem")).toHaveText(["Titel: „Brotbackkurs“ statt „Brotbackkurs am Hafen“"])
      await asks.getByRole("button", { name: "Abbrechen" }).click()
      await expect(asks).toHaveCount(0)
      expect(await heading(site)).toBe("Brotbackkurs am Hafen")
      await page.getByRole("button", { name: /^Letzte Änderung(en)? zurücknehmen$/ }).click()
      await asks.getByRole("button", { name: "Ja, zurücknehmen" }).click()

      await expect(status(page)).toContainText("Zurückgenommen. Die Seite ist wieder wie vorher.")
      await expect(titel(page)).toHaveValue("Brotbackkurs")
      expect(await heading(site)).toBe("Brotbackkurs")
      const published = await logEntry(site, 1)
      const revert = await logEntry(site, 2)
      expect(revert.reverts).toBe(published.id)
      expect(revert.changes).toEqual([{ page: KURS, field: "title", before: "Brotbackkurs am Hafen", after: "Brotbackkurs" }])
      await expect(page.getByRole("button", { name: "Schritt zurück", disabled: false })).toHaveCount(0)
    })

    test("once the person has typed on, a step back is all there is, and the history has the rest", async ({ page, site }) => {
      await openKurs(page, site)
      await titel(page).fill("Brotbackkurs am Hafen")
      await publish(page)
      const takeBack = page.getByRole("button", { name: /^Letzte Änderung(en)? zurücknehmen$/ })
      await expect(takeBack).toBeVisible()

      await titel(page).fill("Brotbackkurs am Deich")
      await expect(takeBack).toHaveCount(0)
      await titel(page).press("Control+z")
      await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")
      await expect(page.getByRole("button", { name: "Schritt zurück" })).toBeDisabled()
      await expect(takeBack, "It would look like one more step back, and acts online.").toHaveCount(0)
    })

    test("a press says at once that it runs, however long the server takes, and a second one sends nothing", async ({ page, site }) => {
      await openKurs(page, site)
      await titel(page).fill("Brotbackkurs am Hafen")
      await expect(status(page)).toContainText("Gespeichert")
      let sent = 0
      let answer = () => {}
      const held = new Promise<void>((resolve) => (answer = resolve))
      await page.route("**/change-set/publish", async (route) => {
        sent++
        await held
        await route.continue()
      })

      await page.locator(".btn-pub").click()

      await expect(page.locator(".btn-pub")).toHaveText("VeröffentlichenLäuft …")
      await expect(page.locator(".btn-pub")).toHaveAttribute("aria-busy", "true")
      await expect(status(page)).toContainText("Wird veröffentlicht …")
      await page.locator(".btn-pub").dispatchEvent("click")
      answer()
      await expect(status(page)).toContainText("Veröffentlicht.")
      expect(sent).toBe(1)
      expect(await heading(site)).toBe("Brotbackkurs am Hafen")
    })

    test("a discarded draft lies in the trash and comes back from there", async ({ page, site }) => {
      await openKurs(page, site)
      await titel(page).fill("Brotbackkurs am Hafen")
      await expect(status(page)).toContainText("Gespeichert")
      await page.getByRole("button", { name: "Änderung verwerfen" }).click()
      await page.getByRole("dialog").getByRole("button", { name: "Verwerfen", exact: true }).click()
      await expect(page.getByRole("status").filter({ hasText: "Deine Änderungen sind verworfen." })).toBeVisible()

      await page.goto(`${site.url}/panel/#/papierkorb`)
      const draft = page.getByRole("list", { name: "Verworfene Entwürfe" }).getByRole("listitem")
      await expect(draft).toContainText("Titel: „Brotbackkurs am Hafen“ statt „Brotbackkurs“ · verworfen von dir, heute")
      await draft.getByRole("button", { name: /zurückholen$/ }).click()
      await page.getByRole("status").getByRole("link", { name: "Seite öffnen" }).click()
      await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")
    })

    test("Rückgängig after a colleague edited the same Fields shows a conflict, overwrites nothing, and publishes what the editor picks per Field", async ({ page, site }) => {
      await openKurs(page, site)
      await titel(page).fill("Brotbackkurs am Hafen")
      await raum(page).fill("Hafenspeicher")
      await publish(page)
      await site.publishAsColleague(KURS, { title: ["Brotbackkurs am Hafen", "Brotbackkurs (ausgebucht)"], raum: ["Hafenspeicher", "Keller"] })

      await page.getByRole("button", { name: /^Letzte Änderung(en)? zurücknehmen$/ }).click()
      await page.getByRole("button", { name: "Ja, zurücknehmen" }).click()

      const conflict = page.getByRole("region", { name: "Zurücknehmen: inzwischen geändert" })
      await expect(conflict).toBeVisible()
      await expect(conflict.getByText(/^\W*Konflikt$/)).toBeVisible()
      await expect(status(page)).toContainText("Zurücknehmen wartet auf deine Entscheidung")
      expect(await live(site)).toMatchObject({ title: "Brotbackkurs (ausgebucht)", raum: "Keller" })
      expect(await heading(site)).toBe("Brotbackkurs (ausgebucht)")

      const confirm = conflict.getByRole("button", { name: "So veröffentlichen" })
      await choose(page, "Titel", "Frühere Fassung zurückholen").click()
      await expect(confirm).toBeDisabled()
      await choose(page, "Raum", "Fassung von jetzt behalten").click()
      await confirm.click()

      await expect(status(page)).toContainText("Zurückgenommen.")
      await expect(conflict).toHaveCount(0)
      expect(await live(site)).toMatchObject({ title: "Brotbackkurs", raum: "Keller" })
      expect(await heading(site)).toBe("Brotbackkurs")
      const revert = await logEntry(site, 3)
      expect(revert.reverts).toBe((await logEntry(site, 1)).id)
      expect(revert.changes).toEqual([{ page: KURS, field: "title", before: "Brotbackkurs (ausgebucht)", after: "Brotbackkurs" }])
    })

    test("a colleague who publishes while the editor decides a conflict is not overwritten: the editor sees the new version and decides again", async ({ page, site }) => {
      await openKurs(page, site)
      await titel(page).fill("Brotbackkurs am Hafen")
      await publish(page)
      await site.publishAsColleague(KURS, { title: ["Brotbackkurs am Hafen", "Brotbackkurs (ausgebucht)"] })
      await page.getByRole("button", { name: /^Letzte Änderung(en)? zurücknehmen$/ }).click()
      await page.getByRole("button", { name: "Ja, zurücknehmen" }).click()
      const conflict = page.getByRole("region", { name: "Zurücknehmen: inzwischen geändert" })
      const confirm = conflict.getByRole("button", { name: "So veröffentlichen" })
      await choose(page, "Titel", "Frühere Fassung zurückholen").click()

      await site.publishAsColleague(KURS, { title: ["Brotbackkurs (ausgebucht)", "Brotbackkurs (verschoben)"] })
      await confirm.click()

      await expect(page.getByText("Online hat sich inzwischen noch einmal etwas geändert.")).toBeVisible()
      await expect(choose(page, "Titel", "Fassung von jetzt behalten")).toContainText("Brotbackkurs (verschoben)")
      await expect(confirm).toBeDisabled()
      expect((await live(site)).title).toBe("Brotbackkurs (verschoben)")
      await choose(page, "Titel", "Frühere Fassung zurückholen").click()
      await confirm.click()
      await expect(status(page)).toContainText("Zurückgenommen.")
      expect((await live(site)).title).toBe("Brotbackkurs")

      // A draft's conflict asks again too.
      await titel(page).fill("Brotbackkurs am Deich")
      await titel(page).blur()
      await saved(page)
      await site.publishAsColleague(KURS, { title: ["Brotbackkurs", "Brotbackkurs für alle"] })
      await page.evaluate(() => window.dispatchEvent(new Event("focus")))
      const warning = page.getByRole("region", { name: "Inzwischen online geändert" })
      await choose(page, "Titel", "Meine Fassung behalten").click()
      await site.publishAsColleague(KURS, { title: ["Brotbackkurs für alle", "Brotbackkurs für Kinder"] })
      await warning.getByRole("button", { name: "Weiter mit dieser Auswahl" }).click()
      await expect(choose(page, "Titel", "Diese Fassung behalten")).toContainText("Brotbackkurs für Kinder")
      await expect(choose(page, "Titel", "Meine Fassung behalten")).not.toBeChecked()
      await choose(page, "Titel", "Diese Fassung behalten").click()
      await warning.getByRole("button", { name: "Weiter mit dieser Auswahl" }).click()
      await expect(warning).toHaveCount(0)
      await expect(titel(page)).toHaveValue("Brotbackkurs für Kinder")
    })

    test("Rückgängig after deleting a Page brings the Page back and leads to it", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Kontakt")
      await openSettings(page)
      const before = await site.read("content/kontakt/page.json")
      await page.getByRole("button", { name: "Seite löschen" }).click()
      await page.getByRole("dialog").getByRole("button", { name: "Seite löschen" }).click()
      const notice = page.getByRole("status").filter({ hasText: "ist gelöscht und liegt im Papierkorb." })
      await expect(notice).toBeVisible()
      expect((await fetch(`${site.url}/kontakt/`)).status).toBe(410)

      await notice.getByRole("button", { name: "Rückgängig" }).click()

      await expect(page.getByText("„Kontakt“ ist wieder da.")).toBeVisible()
      await page.getByRole("link", { name: "Ansehen", exact: true }).click()
      await expect(page.getByRole("region", { name: "Formular" })).toBeVisible()
      // The bar names the Page from the list of Pages, which has it again.
      await expect(page.getByRole("banner")).toContainText("Kontakt")
      expect(await site.read("content/kontakt/page.json")).toBe(before)
      expect((await fetch(`${site.url}/kontakt/`)).status).toBe(200)
      expect((await logEntry(site, 2)).reverts).toBe((await logEntry(site, 1)).id)
    })

    test("when the head moves under an open draft, the panel re-checks only the draft's Fields and warns before Publish", async ({ page, site }) => {
      await openKurs(page, site)
      await titel(page).fill("Brotbackkurs am Hafen")
      await titel(page).blur()
      await saved(page)
      const reads: Array<string> = []
      page.on("request", (request) => request.method() === "GET" && reads.push(new URL(request.url()).pathname))

      await site.publishAsColleague(KURS, { raum: ["Backstube", "Keller"] })
      await page.evaluate(() => window.dispatchEvent(new Event("focus")))
      await expect.poll(() => reads).toContain(`/panel/api/pages/${KURS}/change-set`)
      await expect(page.getByRole("region", { name: "Inzwischen online geändert" })).toHaveCount(0)

      const publishes: Array<string> = []
      page.on("request", (request) => request.method() === "POST" && request.url().endsWith("/change-set/publish") && publishes.push(request.url()))
      await site.publishAsColleague(KURS, { title: ["Brotbackkurs", "Brotbackkurs (ausgebucht)"] })
      await page.evaluate(() => window.dispatchEvent(new Event("focus")))

      const warning = page.getByRole("region", { name: "Inzwischen online geändert" })
      await expect(warning).toBeVisible()
      await expect(warning.getByRole("radiogroup")).toHaveCount(1)
      await expect(choose(page, "Titel", "Diese Fassung behalten")).toContainText("Brotbackkurs (ausgebucht)")
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(warning).toBeInViewport()
      expect((await live(site)).title).toBe("Brotbackkurs (ausgebucht)")
      expect(reads).not.toContain(`/panel/api/pages/${KURS}`)
      expect(publishes, "The warning comes before any Publish.").toEqual([])

      await choose(page, "Titel", "Meine Fassung behalten").click()
      await warning.getByRole("button", { name: "Weiter mit dieser Auswahl" }).click()
      await expect(warning).toHaveCount(0)
      await publish(page)
      expect(await live(site)).toMatchObject({ title: "Brotbackkurs am Hafen", raum: "Keller" })
    })

    for (const [cta, decided] of [
      ["Diese Fassung behalten", "Brot vom Deich"],
      ["Meine Fassung behalten", "Brot vom Watt"],
    ] as const) {
      test(`after "${cta}", undoing and redoing other edits leaves the decided heading alone`, async ({ page, site }) => {
        await logIn(page, site, `#/seiten/${BACKSTUBE}`)
        await page.getByRole("navigation", { name: "Abschnitte" }).getByRole("button", { name: /^Abschnitt 1:/ }).click()
        const card = page.getByRole("region", { name: "Formular" })
        const ueberschrift = card.getByRole("textbox", { name: "Überschrift (Pflichtfeld)", exact: true })
        const tone = card.getByRole("radiogroup", { name: "Hintergrund" })
        await tone.getByRole("radio", { name: "Hell" }).check()
        await ueberschrift.fill("Brot vom Watt")
        await ueberschrift.blur()
        await card.getByRole("radiogroup", { name: "Darstellung" }).getByRole("radio", { name: "Nur Text" }).check()
        await saved(page)
        await site.publishAsColleague(BACKSTUBE, { [`inhalt/${HERO}/titel`]: ["Brot vom Hafen", "Brot vom Deich"] })
        await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
        await page.getByRole("radio", { name: cta }).click()
        await page.getByRole("button", { name: "Weiter mit dieser Auswahl", exact: true }).click()
        await expect(page.getByRole("region", { name: "Inzwischen online geändert" })).toHaveCount(0)
        await expect(ueberschrift).toHaveValue(decided)

        // The Variant, then the Tone: the heading's own step went with the decision.
        const back = page.getByRole("button", { name: "Schritt zurück" })
        await back.click()
        await expect(card.getByRole("radio", { name: "Bild daneben" })).toBeChecked()
        await expect(ueberschrift).toHaveValue(decided)
        await back.click()
        await expect(tone.getByRole("radio", { name: "Dunkel" })).toBeChecked()
        await expect(ueberschrift).toHaveValue(decided)
        await expect(back).toBeDisabled()
        await page.keyboard.press("ControlOrMeta+Shift+z")
        await expect(tone.getByRole("radio", { name: "Hell" })).toBeChecked()
        await expect(ueberschrift).toHaveValue(decided)

        await publish(page)
        expect(JSON.parse(await site.read("content/backstube/page.json")).fields.inhalt[0]).toMatchObject({ variant: "geteilt", tone: "hell", fields: { titel: decided } })
      })
    }

    test("a draft untouched for 90 days is gone with a notice to its author, and other drafts show their age", async ({ page, site }) => {
      await logIn(page, site)
      await expect(page.getByRole("navigation", { name: "Bereiche" })).toBeVisible()
      const account = await page.evaluate(async () => {
        const response = await fetch("/panel/api/session")
        const body: { account: { id: string } } = await response.json()
        return body.account.id
      })
      const daysAgo = (days: number) => new Date(Date.now() - days * 86_400_000).toISOString().replace(/\.\d+Z$/, "Z")
      const draft = (id: string, pageId: string, field: string, before: string, after: string, days: number) =>
        site.write(
          `content/.changes/pending/${id}.json`,
          JSON.stringify({
            id,
            status: "editing",
            rev: 3,
            baseSeq: 0,
            format: 2,
            author: `user:${account}`,
            createdAt: daysAgo(days + 5),
            updatedAt: daysAgo(days),
            changes: [{ page: pageId, field, before, after }],
          }),
        )
      await draft("cs_01JFQC0A1T0000000000000001", KURS, "title", "Brotbackkurs", "Brotbackkurs im Winter", 91)
      await draft("cs_01JFQC0A1T0000000000000002", KONTAKT, "title", "Kontakt", "Schreib uns", 12)
      const created = "pg_01JFQC0NEW0000000000000000"
      await site.write(
        "content/.changes/pending/cs_01JFQC0A1T0000000000000003.json",
        JSON.stringify({
          id: "cs_01JFQC0A1T0000000000000003",
          status: "editing",
          rev: 1,
          baseSeq: 0,
          format: 2,
          author: `user:${account}`,
          createdAt: daysAgo(95),
          changes: [
            { page: created, field: "$page", before: null, after: { format: 2, id: created, template: "seite", status: "listed", fields: { title: "Osterbacken", inhalt: [] } } },
            { page: created, field: "$path", before: null, after: "osterbacken" },
          ],
        }),
      )

      await page.reload()

      const notice = page.getByRole("status").filter({ hasText: "Verworfen" })
      await expect(notice.filter({ hasText: "Brotbackkurs" })).toContainText("Dein Entwurf für „Brotbackkurs“ lag 90 Tage unberührt.")
      await expect(notice.filter({ hasText: "Osterbacken" })).toContainText("Dein Entwurf für „Osterbacken“ lag 90 Tage unberührt.")
      await go(page, "Seiten")
      const rail = tree(page)
      await expect(rail.getByRole("link", { name: "Osterbacken" })).toHaveCount(0)
      await expect(rail.getByRole("link", { name: "Kontakt" })).toContainText("Vor 12 Tagen geändert, noch nicht online")
      await unfold(page)
      await expect(rail.getByRole("link", { name: "Brotbackkurs" })).not.toContainText("noch nicht online")

      await rail.getByRole("link", { name: "Brotbackkurs" }).click()
      await expect(titel(page)).toHaveValue("Brotbackkurs")
      await expect(status(page)).toHaveText("Online")
      await notice.first().getByRole("button", { name: "Meldung schließen" }).click()
      await expect(notice).toHaveCount(1)
      await notice.first().getByRole("button", { name: "Meldung schließen" }).click()
      await expect(notice).toHaveCount(0)
      await page.reload()
      await expect(titel(page)).toBeVisible()
      await expect(page.getByRole("status").filter({ hasText: "Verworfen" })).toHaveCount(0)
    })
  })
}

test("Ctrl+Z walks the panel's one undo history, a whole typing session at a time, and Ctrl+Shift+Z walks it forward", async ({ page, site }) => {
  await openKurs(page, site)
  await titel(page).click()
  await titel(page).press("End")
  await titel(page).pressSequentially(" am Hafen")
  await raum(page).fill("Hafenspeicher")
  const ausgebucht = page.getByRole("switch", { name: "Ausgebucht" })
  await ausgebucht.check()
  await expect(status(page)).toContainText("3 Änderungen")

  // A switch has no undo of its own in the browser: only the panel's history takes it back.
  await ausgebucht.press("ControlOrMeta+z")
  await expect(ausgebucht).not.toBeChecked()
  await raum(page).press("ControlOrMeta+z")
  await expect(raum(page)).toHaveValue("Backstube")
  await raum(page).press("ControlOrMeta+z")
  await expect(titel(page)).toHaveValue("Brotbackkurs")
  await expect(status(page)).toHaveText("Online")

  await raum(page).press("ControlOrMeta+Shift+z")
  await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")
  await raum(page).press("ControlOrMeta+y")
  await expect(raum(page)).toHaveValue("Hafenspeicher")
  await raum(page).press("ControlOrMeta+y")
  await expect(ausgebucht).toBeChecked()
  await expect(status(page)).toContainText("3 Änderungen")
})

test("edits made after the session ran out come back after the next login", async ({ page, site }) => {
  await openKurs(page, site)
  await titel(page).fill("Brotbackkurs am Hafen")
  await titel(page).blur()
  await saved(page)

  // The session runs out on the server, which says so. The browser's clock plays no part.
  const sessions = join(site.root, "storage/sessions")
  for (const file of await readdir(sessions)) {
    const record = JSON.parse(await readFile(join(sessions, file), "utf8"))
    await writeFile(join(sessions, file), JSON.stringify({ ...record, expiresAt: Math.floor(Date.now() / 1000) - 60 }))
  }
  await raum(page).fill("Hafenspeicher")
  await expect(page.getByText("Deine Sitzung ist abgelaufen.")).toBeVisible()

  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)

  await expect(raum(page)).toHaveValue("Hafenspeicher")
  await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")
  await expect(page.getByText("Deine letzten Änderungen waren noch nicht gespeichert. Sie sind wieder da.")).toBeVisible()
  const changes = () =>
    page.evaluate(async (id) => {
      const response = await fetch(`/panel/api/pages/${id}`)
      const body: { changeSet: { changes: ReadonlyArray<{ field: string; after: unknown }> } | null } = await response.json()
      return body.changeSet?.changes.map((change) => [change.field, change.after])
    }, KURS)
  await expect
    .poll(changes)
    .toEqual([
      ["title", "Brotbackkurs am Hafen"],
      ["raum", "Hafenspeicher"],
    ])
})

test("a save that hears only after the next login that the session ran out neither loses edits nor ends the new session", async ({ page, site }) => {
  await openKurs(page, site)
  const sessions = join(site.root, "storage/sessions")
  for (const file of await readdir(sessions)) {
    const record = JSON.parse(await readFile(join(sessions, file), "utf8"))
    await writeFile(join(sessions, file), JSON.stringify({ ...record, expiresAt: Math.floor(Date.now() / 1000) - 60 }))
  }
  let answer = () => {}
  const later = new Promise<void>((resolve) => (answer = resolve))
  let isLate = true
  await page.route(/\/change-set$/, async (route) => {
    if (!isLate) return route.continue()
    isLate = false
    const response = await route.fetch()
    await later
    await route.fulfill({ response })
  })
  const sent = page.waitForRequest((request) => request.method() === "PUT")
  await raum(page).fill("Hafenspeicher")
  await sent
  // The window comes back, and the panel asks the server how things stand.
  await page.evaluate(() => window.dispatchEvent(new Event("focus")))
  await expect(page.getByText("Deine Sitzung ist abgelaufen.")).toBeVisible()

  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(raum(page)).toHaveValue("Hafenspeicher")
  const answered = page.waitForResponse((response) => response.request().method() === "PUT" && response.status() === 401)
  answer()
  await answered

  await saved(page)
  await page.reload()
  await expect(raum(page)).toHaveValue("Hafenspeicher")
})

test("typing a whole session in rich text is one undo step, and redo brings it back", async ({ page, site }) => {
  await openKurs(page, site)
  const kurztext = page.getByRole("region", { name: "Formular" }).getByRole("textbox", { name: "Kurztext" })
  const before = (await kurztext.textContent()) ?? ""
  await raum(page).fill("Hafenspeicher")
  await kurztext.click()
  await page.keyboard.press("ControlOrMeta+End")
  await page.keyboard.type(" Mit Kaffee und Kuchen.")
  await expect(kurztext).toContainText("Mit Kaffee und Kuchen.")
  await expect(status(page)).toContainText("2 Änderungen")

  // One press, one step: the Raum before it stays.
  await page.keyboard.press("ControlOrMeta+z")
  await expect(kurztext).toHaveText(before)
  await expect(raum(page)).toHaveValue("Hafenspeicher")
  await expect(status(page)).toContainText("1 Änderung")

  await page.keyboard.press("ControlOrMeta+Shift+z")
  await expect(kurztext).toContainText("Mit Kaffee und Kuchen.")
  await expect(status(page)).toContainText("2 Änderungen")
})
