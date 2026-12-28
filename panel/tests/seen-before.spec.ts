import type { Browser, BrowserContext, Page } from "@playwright/test"
import { EMAIL, expect, KURS, logOut, openPage, PASSWORD, places, type Site, test } from "./site.ts"

// Two people on one Page: Anna's tab shows what was live when she opened it, and Jonas publishes in the
// meantime. Whatever she then edits, moves or deletes, she sees his version beside hers before either
// goes, also when her edits come back from the browser's copy days later. And a logout the server did
// not hear of is said and finished. With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const JONAS = "jonas@backstube-moewe.test"
const JONAS_PASSWORD = "Roggen und Dinkel 42"
const BACKSTUBE = "pg_01JFQ9ABSCHN1TTE0000000000"
const [HERO, ZEITEN, TEXT] = ["se_01JFQA0HER0000000000000000", "se_01JFQA0ZTS0000000000000000", "se_01JFQA0TXT0000000000000000"]

const logIn = async (page: Page, site: Site, email = EMAIL, password = PASSWORD) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(email)
  await page.getByLabel("Passwort").fill(password)
  await page.getByRole("button", { name: "Anmelden" }).click()
  if (email === EMAIL) await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}

const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const open = async (page: Page, title: string) => {
  await openPage(page, title)
  await expect(card(page)).toBeVisible()
}

/** Jonas, an editor, in a browser of his own. */
const jonas = async (browser: Browser, site: Site, width: number): Promise<{ page: Page; context: BrowserContext }> => {
  await site.createEditor(JONAS, JONAS_PASSWORD)
  const context = await browser.newContext({ viewport: { width, height: 900 }, locale: "de-DE" })
  const page = await context.newPage()
  await logIn(page, site, JONAS, JONAS_PASSWORD)
  return { page, context }
}

const titel = (page: Page) => page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
}

const conflict = (page: Page) => page.getByRole("region", { name: "Inzwischen online geändert" })
const theirs = (page: Page, field: string | RegExp) => conflict(page).getByRole("radiogroup", { name: field }).getByRole("radio", { name: "Diese Fassung behalten" })
const mine = (page: Page, field: string | RegExp) => conflict(page).getByRole("radiogroup", { name: field }).getByRole("radio", { name: "Meine Fassung behalten" })
const decide = async (page: Page) => {
  await conflict(page).getByRole("button", { name: "Weiter mit dieser Auswahl" }).click()
  await expect(conflict(page)).toHaveCount(0)
}

const kurs = async (site: Site) => JSON.parse(await site.read("content/termine/brotbackkurs/page.json"))
const inhalt = async (site: Site): Promise<ReadonlyArray<{ readonly id: string; readonly fields: Readonly<Record<string, unknown>> }>> => JSON.parse(await site.read("content/backstube/page.json")).fields.inhalt
const logEntry = async (site: Site, seq: number) => JSON.parse(await site.read(`content/.changes/log/0000/${String(seq).padStart(8, "0")}.json`))

/** Deleting is no draft any more, but one from before still is. */
const deletesInDraft = async (page: Page, site: Site) => {
  const { csrf } = await (await page.request.get(`${site.url}/panel/api/session`)).json()
  const changes = [{ field: "$page", before: await kurs(site), after: null }, { field: "$path", before: "termine/brotbackkurs", after: null }]
  const answer = await page.request.put(`${site.url}/panel/api/pages/${KURS}/change-set`, { headers: { "X-Leporello-Csrf": csrf }, data: { rev: 0, changes } })
  expect(answer.status(), await answer.text()).toBe(200)
}

const ueberschrift = /^Überschrift im Abschnitt „/

const openSection = async (page: Page, position: number) => {
  await page.getByRole("button", { name: new RegExp(`^Abschnitt ${position}:`) }).first().click()
  await expect(card(page)).toBeVisible()
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    const shot = async (page: Page, name: string) => {
      await conflict(page).scrollIntoViewIfNeeded()
      const shots = process.env.LEPORELLO_SHOTS
      if (shots !== undefined) await page.screenshot({ path: `${shots}/${name}-${width}.png`, animations: "disabled" })
      expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), "horizontal overflow in px").toBeLessThanOrEqual(0)
    }

    /** Presses a button of the outline, which a phone shows over the page. */
    const inOutline = async (page: Page, name: string) => {
      if (width < 900) await page.getByRole("button", { name: "Alle Abschnitte" }).click()
      await page.getByRole("button", { name }).click()
      if (width < 900) await page.getByRole("dialog", { name: "Abschnitte" }).getByRole("button", { name: "Schließen" }).click()
    }

    test("typing into a Field a colleague published since shows both values, and nothing goes online before the person decides", async ({ page, browser, site }) => {
      await logIn(page, site)
      await open(page, "Brotbackkurs")
      await expect(titel(page)).toHaveValue("Brotbackkurs")

      const colleague = await jonas(browser, site, width)
      await open(colleague.page, "Brotbackkurs")
      await titel(colleague.page).fill("Brotbackkurs (ausgebucht)")
      await publish(colleague.page)

      await titel(page).fill("Brotbackkurs am Hafen")
      await expect(theirs(page, "Titel")).toContainText("Brotbackkurs (ausgebucht)")
      await expect(mine(page, "Titel")).toContainText("Brotbackkurs am Hafen")
      expect((await kurs(site)).fields.title).toBe("Brotbackkurs (ausgebucht)")
      await shot(page, "feld")

      await mine(page, "Titel").click()
      await decide(page)
      await publish(page)
      expect((await kurs(site)).fields.title).toBe("Brotbackkurs am Hafen")
      expect((await logEntry(site, 1)).changes).toEqual([{ page: KURS, field: "title", before: "Brotbackkurs", after: "Brotbackkurs (ausgebucht)" }])
      expect((await logEntry(site, 2)).changes, "What it replaced is his value, which Rückgängig brings back.").toEqual([
        { page: KURS, field: "title", before: "Brotbackkurs (ausgebucht)", after: "Brotbackkurs am Hafen" },
      ])
      await colleague.context.close()
    })

    test("deleting a Section a colleague edited since shows it with their text, and keeping it brings it back", async ({ page, site }) => {
      await logIn(page, site)
      await open(page, "Über die Backstube")
      await site.publishAsColleague(BACKSTUBE, { [`inhalt/${HERO}/titel`]: ["Brot vom Hafen", "Brot vom Deich"] })
      await inOutline(page, "Abschnitt 1 entfernen")

      await expect(theirs(page, "Abschnitt „Titelbild“")).toContainText("Brot vom Deich")
      await expect(mine(page, "Abschnitt „Titelbild“")).toContainText("Gelöscht")
      await shot(page, "abschnitt-geloescht")
      await theirs(page, "Abschnitt „Titelbild“").click()
      await decide(page)

      await expect(status(page)).toHaveText("Online")
      expect((await inhalt(site))[0]).toMatchObject({ id: HERO, fields: { titel: "Brot vom Deich" } })
      await openSection(page, 1)
      await expect(card(page).getByRole("textbox", { name: "Überschrift (Pflichtfeld)", exact: true })).toHaveValue("Brot vom Deich")
    })

    test("keeping my order of Sections keeps the one a colleague added while both changed the order", async ({ page, site }) => {
      await logIn(page, site)
      await open(page, "Über die Backstube")
      const neu = { id: "se_01JFQBEN000000000000000000", type: "oeffnungszeiten", variant: "tabelle", tone: "hell", fields: { titel: "Feiertage", zeiten: null } }
      await site.publishAsColleague(BACKSTUBE, { [`inhalt/${neu.id}`]: [null, neu], "inhalt/$order": [[HERO, ZEITEN, TEXT], [ZEITEN, neu.id, HERO, TEXT]] })
      // The copy goes right after its original, which is an order of Anna's own.
      await inOutline(page, "Abschnitt 1 duplizieren")

      const order = conflict(page).getByRole("radiogroup")
      await expect(theirs(page, "Reihenfolge der Abschnitte").locator("li")).toHaveText([/Öffnungszeiten/, "Neuer Abschnitt", /Titelbild/, /Text/])
      await expect(mine(page, "Reihenfolge der Abschnitte").locator("li")).toHaveText([/Titelbild/, /Titelbild/, /Öffnungszeiten/, /Text/])
      await expect(order).toHaveCount(1)
      await expect(conflict(page)).toContainText("bleibt in beiden Fassungen")
      await shot(page, "reihenfolge")
      await mine(page, "Reihenfolge der Abschnitte").click()
      await decide(page)

      await publish(page)
      const live = await inhalt(site)
      expect(live.map((section) => section.id)).toEqual([HERO, expect.stringMatching(/^se_/), ZEITEN, neu.id, TEXT])
      expect(live[3]?.fields.titel).toBe("Feiertage")
    })

    test("a draft from before that deletes a Page a colleague edited since shows what they changed, and keeping it shows the Page as it is online", async ({ page, site }) => {
      await logIn(page, site)
      await deletesInDraft(page, site)
      await site.publishAsColleague(KURS, { raum: ["Backstube", "Keller"] })
      await page.goto(`${site.url}/panel/#/seiten/${KURS}`)

      await expect(theirs(page, "Seite")).toContainText("Raum")
      await expect(theirs(page, "Seite")).toContainText("Keller")
      await expect(theirs(page, "Seite"), "Only what is other than Anna saw it.").not.toContainText("Brotbackkurs")
      await expect(mine(page, "Seite")).toContainText("Gelöscht")
      await shot(page, "seite-geloescht")
      await theirs(page, "Seite").click()
      await decide(page)

      await expect(status(page)).toHaveText("Online")
      await page.getByRole("tab", { name: "Termin", exact: true }).click()
      await expect(page.getByRole("textbox", { name: "Raum", exact: true })).toHaveValue("Keller")
      expect((await kurs(site)).fields).toMatchObject({ title: "Brotbackkurs", raum: "Keller" })
    })

    test("edits that come back from the browser's copy ask too, and take back nothing the person never touched", async ({ page, site }) => {
      await logIn(page, site)
      await open(page, "Über die Backstube")
      await openSection(page, 1)
      const heading = card(page).getByRole("textbox", { name: "Überschrift (Pflichtfeld)", exact: true })
      const autosaves = "**/panel/api/pages/*/change-set"
      await page.route(autosaves, (route) => (route.request().method() === "PUT" ? route.abort("failed") : route.fallback()))
      await heading.fill("Brot vom Watt")
      await expect(status(page)).toContainText("Nicht gespeichert")

      await site.publishAsColleague(BACKSTUBE, { [`inhalt/${HERO}/titel`]: ["Brot vom Hafen", "Brot vom Deich"], [`inhalt/${ZEITEN}/titel`]: ["Öffnungszeiten", "Geöffnet"] })
      // The tab dies without its last save. A route doesn't hold the ones it sends as the document goes.
      await page.evaluate(() => void (window.fetch = () => new Promise(() => {})))
      await page.reload()
      await page.unroute(autosaves)

      await expect(page.getByText("Deine letzten Änderungen waren noch nicht gespeichert. Sie sind wieder da.")).toBeVisible()
      await expect(conflict(page).getByRole("radiogroup")).toHaveCount(1)
      await expect(theirs(page, ueberschrift)).toContainText("Brot vom Deich")
      await expect(mine(page, ueberschrift)).toContainText("Brot vom Watt")
      await shot(page, "nach-dem-neuladen")
      await mine(page, ueberschrift).click()
      await decide(page)
      await publish(page)
      expect((await inhalt(site)).slice(0, 2).map((section) => section.fields.titel)).toEqual(["Brot vom Watt", "Geöffnet"])
    })

    test("times a colleague moved since are not replaced: the person sees the new ones and decides again", async ({ page, browser, site }) => {
      const year = new Date().getFullYear() + 1
      await logIn(page, site)
      await open(page, "Brotbackkurs")
      await titel(page).fill("Kurs im Advent")
      await page.getByRole("button", { name: "Später veröffentlichen", exact: true }).click()
      const planning = page.getByRole("region", { name: "Später veröffentlichen" })
      await planning.getByLabel("Online ab").fill(`${year}-12-20T00:00`)
      await planning.getByRole("button", { name: "Später veröffentlichen", exact: true }).click()
      const entry = (on: Page) => on.getByRole("region", { name: "Auf dieser Seite geplant" })
      await expect(entry(page)).toContainText(`20.12.${year}, 00:00 Uhr`)
      const move = async (on: Page, start: string) => {
        await entry(on).getByRole("button", { name: "Zeiten ändern" }).click()
        await entry(on).getByLabel("Online ab").fill(start)
        await entry(on).getByRole("button", { name: "Zeiten speichern" }).click()
      }

      const colleague = await jonas(browser, site, width)
      await open(colleague.page, "Brotbackkurs")
      await move(colleague.page, `${year}-12-22T06:00`)
      await expect(entry(colleague.page)).toContainText(`22.12.${year}, 06:00 Uhr`)
      await move(page, `${year}-12-24T00:00`)

      await expect(entry(page).getByRole("alert")).toContainText("Jemand hat die Zeiten inzwischen geändert.")
      await expect(entry(page)).toContainText(`22.12.${year}, 06:00 Uhr`)
      const shots = process.env.LEPORELLO_SHOTS
      if (shots !== undefined) await page.screenshot({ path: `${shots}/zeiten-${width}.png`, animations: "disabled" })
      await entry(page).getByRole("button", { name: "Zeiten speichern" }).click()
      await expect(entry(page)).toContainText(`24.12.${year}, 00:00 Uhr`)
      await colleague.context.close()
    })

    test("a logout the server did not hear of says so, lets no one back in, and is finished by the next try", async ({ page, site }) => {
      await logIn(page, site)
      const kept = () => page.evaluate(() => Object.keys(localStorage).filter((key) => key.startsWith("leporello.unsaved.")))
      const session = () => page.evaluate(async () => (await fetch("/panel/api/session")).status)
      await open(page, "Brotbackkurs")
      // A required title can't be empty, so only the browser has this.
      await titel(page).fill("")
      await expect.poll(kept).toHaveLength(1)
      const logout = "**/panel/api/logout"
      await page.route(logout, (route) => route.abort("failed"))
      await logOut(page)
      await page.getByRole("button", { name: "Trotzdem abmelden" }).click()

      const still = page.getByRole("heading", { name: "Du bist noch angemeldet" })
      await expect(still).toBeVisible()
      await expect(page.getByRole("button", { name: "Anmelden", exact: true })).toHaveCount(0)
      await expect(places(page)).toHaveCount(0)
      expect(await kept()).toEqual([])
      expect(await session()).toBe(200)
      const shots = process.env.LEPORELLO_SHOTS
      if (shots !== undefined) await page.screenshot({ path: `${shots}/abmelden-${width}.png`, animations: "disabled" })

      // The next person reloads: they are not in.
      await page.reload()
      await expect(still).toBeVisible()
      await page.getByRole("button", { name: "Noch einmal abmelden" }).click()
      await expect(page.getByRole("alert")).toContainText("immer noch nicht")

      await page.unroute(logout)
      await page.reload()
      await expect(page.getByRole("button", { name: "Anmelden", exact: true })).toBeVisible()
      expect(await session()).toBe(401)
      await logIn(page, site)
      await page.reload()
      await expect(places(page), "Whoever logs in next stays in.").toBeVisible()
    })
  })
}

test("a Translation and a list are compared as a person reads them", async ({ page, site }) => {
  await logIn(page, site)
  await open(page, "Brotbackkurs")
  const ablauf: ReadonlyArray<{ readonly id: string; readonly fields: Readonly<Record<string, unknown>> }> = (await kurs(site)).fields.ablauf
  const later = ablauf.map((item, i) => (i === 0 ? { ...item, fields: { ...item.fields, schritt: "Mehl mahlen" } } : item))
  await site.publishAsColleague(KURS, { ablauf: [ablauf, later] })
  await card(page).getByRole("textbox", { name: /^Schritt/ }).nth(1).fill("Brote backen")

  await expect(theirs(page, "Ablauf")).toContainText("Mehl mahlen")
  await expect(theirs(page, "Ablauf")).toContainText("Brote formen")
  await expect(mine(page, "Ablauf")).toContainText("Sauerteig ansetzen")
  await expect(mine(page, "Ablauf")).toContainText("Brote backen")
})

test("what a panel from before an update kept in the browser comes back after the reload", async ({ page, site }) => {
  await logIn(page, site)
  await open(page, "Brotbackkurs")
  await expect(titel(page)).toHaveValue("Brotbackkurs")
  await page.evaluate(async (id) => {
    const { account }: { account: { id: string } } = await (await fetch("/panel/api/session")).json()
    localStorage.setItem(`leporello.unsaved.${account.id}.${id}`, JSON.stringify({ title: "Brotbackkurs am Hafen" }))
  }, KURS)
  await page.reload()

  await expect(page.getByText("Sie sind wieder da.")).toBeVisible()
  await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")
  await expect(status(page)).toContainText("Gespeichert")
})
