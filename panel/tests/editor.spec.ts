import { execFile } from "node:child_process"
import { mkdir } from "node:fs/promises"
import { join, resolve } from "node:path"
import { promisify } from "node:util"
import type { Locator, Page } from "@playwright/test"
import { chooseKind, EMAIL, expect, newPage, openPage, openSettings, PASSWORD, places, type Site, test } from "./site.ts"

// Writing a Page without a wrong step: what the form asks first, dates, entries by name, starting, letting go of a
// draft, and the page as on a phone. With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const run = promisify(execFile)
const leporello = resolve(import.meta.dirname, "../../bin/leporello")
const HOFFEST = "pg_01MAEM9P07YGBKZN6527ZPZJY1"

const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const act = (page: Page, name: string | RegExp) => page.locator(".bar").getByRole("button", { name, exact: true })
const canvas = (page: Page) => page.frameLocator("iframe")
const title = (page: Page) => card(page).getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}

/** Changes the Schema as a new release brings it. */
const release = async (site: Site, changes: ReadonlyArray<readonly [string, string]>) => {
  const schema = "releases/test/site/schema.php"
  let php = await site.read(schema)
  for (const [before, after] of changes) {
    expect(php.split(before)).toHaveLength(2)
    php = php.replace(before, () => after)
  }
  await site.write(schema, php)
  await run(process.env.PHP ?? "php", [leporello, "build"], { cwd: site.root })
}

const shot = async (page: Page, name: string) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots === undefined) return
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme })
    await page.waitForTimeout(250)
    await page.screenshot({ path: join(shots, `${name}-${page.viewportSize()?.width}-${colorScheme}.png`) })
  }
  await page.emulateMedia({ colorScheme: null })
}

/** An event that may have a time, and an end that hangs on its start. */
const EVENT = [
  ["Date::make('start', 'Beginn')->required()->withTime()", "Date::make('start', 'Beginn')->required()->withTime(optional: true)"],
  ["Date::make('ende', 'Letzter Tag')->after('start')->help('Nur wenn der Termin mehrere Tage dauert. Danach verschwindet er aus der Liste.')", "Date::make('ende', 'Ende')->withTime(optional: true)->after('start')"],
] as const

const TEAM = [
  "Template::make('seite', 'Seite')->description('Text, Bilder und andere Abschnitte')->paged(10)->fields($titel(), $inhalt()),",
  "Template::make('seite', 'Seite')->description('Text, Bilder und andere Abschnitte')->paged(10)->fields($titel(), $inhalt()),\n        Template::make('team', 'Team')->fields($titel(), Items::make('gruppen', 'Gruppen')->fields(Text::make('name', 'Name')->required(), Items::make('leute', 'Leute')->fields(Text::make('name', 'Name')->required(), Text::make('aufgabe', 'Aufgabe'), Tel::make('telefon', 'Telefon')))),",
] as const
const item = (n: number, fields: Record<string, unknown>) => ({ id: `it_01JFQATEAM${String(n).padStart(16, "0")}`, fields })
const TEAM_PAGE = {
  format: 2,
  id: "pg_01JFQATEAM0000000000000000",
  template: "team",
  status: "listed",
  fields: {
    title: "Team",
    gruppen: [
      item(1, { name: "Backstube", leute: [item(2, { name: "Ines", aufgabe: "Sauerteig", telefon: null }), item(3, { name: "Ole", aufgabe: "Kuchen", telefon: null })] }),
      item(4, { name: "Verkauf", leute: [item(5, { name: "Meike", aufgabe: "Theke", telefon: null })] }),
    ],
  },
}
const team = async (site: Site) => {
  await release(site, [TEAM])
  await site.write(
    "releases/test/site/templates/team.php",
    `<?php /** @var \\Site\\TeamPage $page */ ?><h1><?= $page->title ?></h1><?php foreach ($page->gruppen as $gruppe): ?><h2><?= $gruppe->name ?></h2><ul><?php foreach ($gruppe->leute as $person): ?><li><?= $person->name ?>, <?= $person->aufgabe ?></li><?php endforeach ?></ul><?php endforeach ?>`,
  )
  await mkdir(join(site.root, "content/team"))
  await site.write("content/team/page.json", `${JSON.stringify(TEAM_PAGE, null, 4)}\n`)
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 }, fixture: "starter" })

    test("the form starts with what the Page is about, in groups, and keeps the rest under Einstellungen", async ({ page, site }) => {
      await release(site, [
        ["Select::make('kategorie', 'Kategorie')->options(kurs: 'Kurs', fest: 'Fest', markt: 'Markt'),\n            Toggle::make('ausgebucht', 'Ausgebucht')", "Select::make('kategorie', 'Kategorie')->options(kurs: 'Kurs', fest: 'Fest', markt: 'Markt')->group('Einordnung'),\n            Toggle::make('ausgebucht', 'Ausgebucht')->group('Einordnung'),\n            Text::make('suchtext', 'Text für Suchmaschinen')->setting()"],
      ])
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/${HOFFEST}`)
      await expect(card(page).getByRole("tab")).toHaveText(["Termin", "Einstellungen"])
      await expect(card(page).getByRole("textbox").first()).toHaveValue("Hoffest zum Frühlingsanfang")
      await expect(card(page).getByRole("group", { name: "Einordnung" }).getByRole("switch", { name: "Ausgebucht" })).toBeVisible()
      await expect(card(page).getByLabel("Adresse", { exact: true })).toHaveCount(0)
      await expect(card(page).getByLabel("Text für Suchmaschinen")).toHaveCount(0)
      await shot(page, "form")

      await card(page).getByRole("tab", { name: "Termin" }).focus()
      await page.keyboard.press("ArrowRight")
      await expect(card(page).getByRole("tab", { name: "Einstellungen" })).toBeFocused()
      await expect(card(page).getByLabel("Adresse", { exact: true })).toHaveValue("hoffest")
      await card(page).getByLabel("Text für Suchmaschinen").fill("Fest am Hafen")
      await expect(card(page).getByRole("button", { name: "Termin löschen" })).toBeVisible()
      await shot(page, "settings")
      await act(page, "Veröffentlichen").click()
      await expect(status(page)).toContainText("Veröffentlicht.")
    })

    test("an event of an afternoon needs one day and two times, and never ends before it starts", async ({ page, site }) => {
      await release(site, EVENT)
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/neu/termine`)
      await page.getByRole("textbox", { name: "Titel" }).fill("Backtag")
      await page.keyboard.press("Enter")
      const start = card(page).getByLabel("Beginn (Pflichtfeld)")
      const startTime = card(page).getByLabel("Uhrzeit für „Beginn“")
      const end = card(page).getByLabel("Ende", { exact: true })
      const elsewhere = card(page).getByRole("checkbox", { name: "An einem anderen Tag" })
      const endDay = card(page).getByLabel("Tag für „Ende“")
      /** How far below the title the Field after the dates stands. A phone scrolls the page on its own. */
      const below = async () => ((await card(page).getByText("Kurztext", { exact: true }).boundingBox())?.y ?? 0) - ((await title(page).boundingBox())?.y ?? 0)
      const tabTo = async (box: Locator) => {
        while (!(await box.evaluate((element) => element === document.activeElement))) await page.keyboard.press("Tab")
      }
      // Typed as on a keyboard, digit by digit: no year on the way to 2027 is meant.
      await expect(start).toBeFocused()
      await expect(end).toBeVisible()
      await page.evaluate(() => document.fonts.ready.then(() => null))
      const before = await below()
      await page.keyboard.type("11022027", { delay: 60 })
      await expect(canvas(page).getByText("11. Februar 2027")).toBeVisible()
      await tabTo(startTime)
      await page.keyboard.type("14")
      await tabTo(end)
      await page.keyboard.type("18")
      await expect(status(page)).toContainText("Gespeichert")
      await expect(canvas(page).getByText("18:00 Uhr")).toBeVisible()
      await page.keyboard.press("Tab")
      await expect(startTime).toHaveValue("14:00")
      await expect(end).toHaveValue("18:00")
      // A pixel or two may come of a font that arrives; a box that appears takes a line.
      expect(Math.abs((await below()) - before), "Nothing moved while all of it was typed.").toBeLessThan(5)
      await shot(page, "dates")

      // The day moves, and the end with it.
      await start.fill("2027-03-04")
      await expect(end).toHaveValue("18:00")
      await expect(canvas(page).getByText("4. März 2027, 18:00 Uhr")).toBeVisible()

      await end.fill("12:00")
      await title(page).focus()
      await expect(card(page).getByRole("alert")).toContainText("Das liegt vor „Beginn“.")
      await act(page, "Veröffentlichen").click()
      await expect(end).toBeFocused()

      // Another day starts from the event's own.
      await elsewhere.check()
      await expect(endDay).toBeFocused()
      await expect(endDay).toHaveValue("04.03.2027")
      await endDay.fill("2027-03-05")
      await expect(card(page).getByRole("alert")).toHaveCount(0)
      await start.fill("2027-04-01")
      await expect(endDay).toHaveValue("02.04.2027")
      await shot(page, "dates-two-days")
      await act(page, "Veröffentlichen").click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      const stored = async () => {
        const { fields } = JSON.parse(await site.read("content/termine/backtag/page.json")) as { fields: Record<string, unknown> }
        return [fields.start, fields.ende]
      }
      expect(await stored()).toEqual(["2027-04-01T14:00", "2027-04-02T12:00"])

      // Whole days, and then none but the first.
      await startTime.fill("")
      await end.fill("")
      await expect(status(page)).toContainText("Gespeichert")
      await act(page, "Veröffentlichen").click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      expect(await stored()).toEqual(["2027-04-01", "2027-04-02"])
      await elsewhere.uncheck()
      await expect(endDay).toHaveCount(0)
      await expect(status(page)).toContainText("Gespeichert")
      await act(page, "Veröffentlichen").click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      expect(await stored()).toEqual(["2027-04-01", null])
    })

    test("the times of an event may be typed before its day, and what is no time says so", async ({ page, site }) => {
      await release(site, EVENT)
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/neu/termine`)
      await page.getByRole("textbox", { name: "Titel" }).fill("Backtag")
      await page.keyboard.press("Enter")
      const startTime = card(page).getByLabel("Uhrzeit für „Beginn“")
      const end = card(page).getByLabel("Ende", { exact: true })
      await startTime.fill("9.30 Uhr")
      await end.fill("1115")
      await end.blur()
      await expect(startTime).toHaveValue("09:30")
      await expect(end).toHaveValue("11:15")
      await card(page).getByLabel("Beginn (Pflichtfeld)").fill("2027-02-11")
      await expect(status(page)).toContainText("Gespeichert")

      await end.fill("abends")
      await end.blur()
      await expect(end).toHaveValue("abends")
      await expect(end).toHaveAccessibleDescription(/Bitte gib die Uhrzeit wie 14:30 an\./)
      await act(page, "Veröffentlichen").click()
      await expect(end).toBeFocused()
      await end.fill("12")
      await act(page, "Veröffentlichen").click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      const { fields } = JSON.parse(await site.read("content/termine/backtag/page.json")) as { fields: Record<string, unknown> }
      expect([fields.start, fields.ende]).toEqual(["2027-02-11T09:30", "2027-02-11T12:00"])
    })

    test("a day is taken in every way a person writes it, and what is none says so and stays off the website", async ({ page, site, context }) => {
      await context.grantPermissions(["clipboard-read", "clipboard-write"])
      await release(site, EVENT)
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/${HOFFEST}`)
      const start = card(page).getByLabel("Beginn (Pflichtfeld)")
      const time = card(page).getByLabel("Uhrzeit für „Beginn“")
      const leave = () => title(page).focus()
      for (const [typed, day] of [["1.2.2027", "01.02.2027"], ["11.02.27", "11.02.2027"], ["12. März 2027", "12.03.2027"]] as const) {
        // The first press takes what stands there, to be written over.
        await start.click()
        await page.keyboard.type(typed)
        await leave()
        await expect(start, typed).toHaveValue(day)
      }
      await expect(canvas(page).getByText("12. März 2027").first()).toBeVisible()
      await start.focus()
      await page.keyboard.press("ArrowUp")
      await expect(start).toHaveValue("13.03.2027")
      await page.keyboard.press("ArrowDown")
      await page.keyboard.press("ArrowDown")
      await expect(start).toHaveValue("11.03.2027")

      await page.evaluate(() => navigator.clipboard.writeText("Donnerstag, 11. Februar 2027, 14 Uhr"))
      await start.click()
      await page.keyboard.press("ControlOrMeta+a")
      await page.keyboard.press("ControlOrMeta+v")
      await leave()
      await expect(start).toHaveValue("11.02.2027")
      await expect(time).toHaveValue("14:00")
      await shot(page, "day")

      for (const wrong of ["11.2.", "31.2.2027"]) {
        await start.fill(wrong)
        await leave()
        await expect(start).toHaveValue(wrong)
        await expect(start).toHaveAccessibleDescription(/Bitte schreib das Datum mit Jahr, zum Beispiel 11\.02\.2027\./)
      }
      await act(page, "Veröffentlichen").click()
      await expect(start).toBeFocused()

      // The browser's own calendar is one press away, on a phone too.
      await card(page).getByLabel("Im Kalender wählen").first().fill("2027-03-05")
      await expect(start).toHaveValue("05.03.2027")
      await act(page, "Veröffentlichen").click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      expect((JSON.parse(await site.read("content/termine/hoffest/page.json")) as { fields: { start: string } }).fields.start).toBe("2027-03-05T14:00")
    })

    test("an event is deleted at the end of its form, where one looks for it", async ({ page, site }) => {
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/${HOFFEST}`)
      const remove = card(page).getByRole("button", { name: "Termin löschen" })
      await expect(remove).toHaveCount(1)
      await remove.click()
      const asks = page.getByRole("dialog", { name: /löschen\?$/ })
      await expect(asks).toContainText("Es liegt danach im Papierkorb, und du kannst es zurückholen")
      await asks.getByRole("button", { name: "Termin löschen" }).click()
      await expect(page).toHaveURL(/#\/bereich\/termin$/)
      await expect(page.getByRole("button", { name: "Rückgängig" })).toBeVisible()
    })

    test("an end without a time is a tick for more days, and the box for the last one", async ({ page, site }) => {
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/${HOFFEST}`)
      const last = card(page).getByRole("checkbox", { name: "Dauert mehrere Tage" })
      const day = card(page).getByLabel("Letzter Tag", { exact: true }).and(page.locator("[type=text]"))
      await expect(last).not.toBeChecked()
      await expect(day).toHaveCount(0)
      const start = (await card(page).getByLabel("Beginn (Pflichtfeld)").inputValue())
      await last.check()
      await expect(day).toHaveValue(start)
      await day.fill(`2.1.${Number(start.slice(-4)) + 1}`)
      await expect(status(page)).toContainText("Gespeichert")
      await last.uncheck()
      await expect(day).toHaveCount(0)
      await expect(status(page)).toHaveText("Online")

      // A step back takes the tick along.
      await last.check()
      await act(page, "Schritt zurück").click()
      await expect(day).toHaveCount(0)
      await expect(last).not.toBeChecked()
    })

    test("a Section and an entry are called by what is in them, and a group takes another one unopened", async ({ page, site }) => {
      await team(site)
      await logIn(page, site)
      if (width === 1440) {
        const home = JSON.parse(await site.read("content/home/page.json")) as { id: string }
        await page.goto(`${site.url}/panel/#/seiten/${home.id}`)
        const outline = page.getByRole("navigation", { name: "Abschnitte" })
        await expect(outline.getByRole("button", { name: "Abschnitt 1: Titelbild" })).toContainText("Brot wie früher, frisch vom Hafen")
        await shot(page, "outline")
      }
      await page.goto(`${site.url}/panel/#/seiten/${TEAM_PAGE.id}`)
      const groups = card(page).getByRole("group", { name: "Gruppen", exact: true })
      await expect(groups.locator(".li-t .li-name")).toHaveText(["Backstube", "Verkauf"])
      await groups.getByRole("button", { name: "+ Eintrag zu „Leute“ in „Verkauf“" }).click()
      const people = groups.getByRole("group", { name: "Leute", exact: true })
      await expect(people.locator(".li-name")).toHaveText(["Meike", "Eintrag 2"])
      const name = people.getByRole("textbox", { name: "Name (Pflichtfeld)" })
      await expect(name).toBeFocused()
      await expect(card(page).getByRole("alert"), "What someone is about to write is no mistake.").toHaveCount(0)
      await page.keyboard.type("Jorid")
      await expect(people.locator(".li-name")).toHaveText(["Meike", "Jorid"])
      await expect(status(page)).toContainText("Gespeichert")
      await expect(canvas(page).getByText("Jorid,")).toBeVisible()
      await shot(page, "entries")

      // On the page: a click on the group, and the next entry goes under it.
      await canvas(page).getByRole("heading", { name: "Backstube" }).click()
      await page.getByRole("button", { name: "+ Eintrag zu „Leute“" }).click()
      await expect(card(page).locator(":focus"), "The cursor is in the new entry.").toHaveValue("")
      await page.keyboard.type("Fiete")
      await expect(status(page)).toContainText("Gespeichert")
      await act(page, "Veröffentlichen").click()
      await expect(status(page)).toContainText("Veröffentlicht.")
      const stored = JSON.parse(await site.read("content/team/page.json")) as typeof TEAM_PAGE
      expect(stored.fields.gruppen.map((group) => (group.fields as { leute: ReadonlyArray<{ fields: { name: string } }> }).leute.map((person) => person.fields.name))).toEqual([
        ["Ines", "Ole", "Fiete"],
        ["Meike", "Jorid"],
      ])
    })

    test("a new Page starts in the section one is in, and an address makes itself, also when last year's has it", async ({ page, site }) => {
      await logIn(page, site)
          // The list links here from a Page and from a folder.
      await page.goto(`${site.url}/panel/#/seiten/neu/termine/hoffest`)
      await expect(page.getByRole("radio", { name: "Termin", exact: true })).toBeChecked()
      await expect(page.getByText("Liegt unter „Termine“.")).toBeVisible()
      await expect(page.getByRole("region", { name: "Neue Seite" })).not.toContainText("Adresse")
      await shot(page, "start")
      await page.getByRole("textbox", { name: "Titel" }).fill("Hoffest")
      await page.keyboard.press("Enter")
      await openSettings(page)
      const address = card(page).getByLabel("Adresse", { exact: true })
      await expect(address).toHaveValue("hoffest-2")

      // It follows the title, and gives way to a colleague's Page nobody here knew of.
      await card(page).getByRole("tab", { name: "Termin" }).click()
      await title(page).fill("Sommerfest")
      await expect(status(page)).toContainText("Gespeichert")
      await mkdir(join(site.root, "content/termine/sommerfest"))
      await site.write("content/termine/sommerfest/page.json", (await site.read("content/termine/hoffest/page.json")).replace(HOFFEST, "pg_01JFQAS0MMER00000000000000"))
      await card(page).getByLabel("Beginn (Pflichtfeld)").fill("2027-07-03T15:00")
      await act(page, "Veröffentlichen").click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      expect((JSON.parse(await site.read("content/termine/sommerfest-2/page.json")) as { fields: { title: string } }).fields.title).toBe("Sommerfest")
      await expect(page.getByText("liegt schon eine Seite")).toHaveCount(0)
    })

    test("a new Page's kinds say what each is for", async ({ page, site }) => {
      await release(site, [
        ["Template::make('neuigkeit', 'Neuigkeit')", "Template::make('team', 'Team')->description('Leute mit Foto und Telefon')->fields($titel()),\n        Template::make('neuigkeit', 'Neuigkeit')"],
      ])
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/neu`)
      const kinds = page.getByRole("radiogroup", { name: "Was wird es?" })
      await expect(kinds.getByRole("radio", { name: "Seite", exact: true })).toHaveAccessibleDescription("Text, Bilder und andere Abschnitte")
      await expect(kinds.getByRole("radio", { name: "Team", exact: true })).toHaveAccessibleDescription("Leute mit Foto und Telefon")
      await expect(kinds).toContainText("Leute mit Foto und Telefon")
      await shot(page, "kinds")
    })

    test("an address someone wrote stays when the title changes", async ({ page, site }) => {
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/neu`)
      await page.getByRole("textbox", { name: "Titel" }).fill("Anfahrt")
      await page.keyboard.press("Enter")
      await openSettings(page)
      const address = card(page).getByLabel("Adresse", { exact: true })
      await address.fill("so-kommst-du-her")
      await card(page).getByRole("tab", { name: "Seite" }).click()
      await title(page).fill("Der Weg zu uns")
      await openSettings(page)
      await expect(address).toHaveValue("so-kommst-du-her")
    })

    test("a draft can be thrown away days later, with one question and a way back", async ({ page, site }) => {
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/${HOFFEST}`)
      await title(page).fill("Hoffest im Regen")
      await expect(status(page)).toContainText(/Online ist noch die bisherige Fassung\s*Gespeichert: 1 Änderung/)
      await expect(status(page)).toContainText("Gespeichert")
      await page.reload()
      await expect(act(page, "Schritt zurück")).toBeDisabled()

      // What the server never took comes back too.
      await card(page).getByLabel("Beginn (Pflichtfeld)").fill("")
      await act(page, "Änderungen verwerfen").click()
      const asks = page.getByRole("dialog", { name: "Änderungen verwerfen?" })
      await expect(asks).toContainText("Online bleibt alles so, wie es ist.")
      await shot(page, "discard")
      await asks.getByRole("button", { name: "Verwerfen", exact: true }).click()
      await expect(status(page)).toHaveText("Online")
      await expect(title(page)).toHaveValue("Hoffest zum Frühlingsanfang")
      await expect(act(page, /verwerfen$/)).toHaveCount(0)

      await page.getByRole("status").filter({ hasText: "Deine Änderungen sind verworfen." }).getByRole("button", { name: "Rückgängig" }).click()
      await expect(title(page)).toHaveValue("Hoffest im Regen")
      await expect(card(page).getByLabel("Beginn (Pflichtfeld)")).toHaveValue("")
    })

    test("a new Page thrown away comes back whole", async ({ page, site }) => {
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/neu/termine`)
      await page.getByRole("textbox", { name: "Titel" }).fill("Backtag")
      await page.keyboard.press("Enter")
      await card(page).getByLabel("Kurztext").fill("Mit eigenem Mehl.")
      await expect(status(page)).toContainText("Gespeichert")
      await act(page, "Entwurf verwerfen").click()
      await page.getByRole("dialog").getByRole("button", { name: "Verwerfen", exact: true }).click()
      await expect(page.getByText("Der Entwurf ist verworfen.")).toBeVisible()
      await expect(card(page)).toHaveCount(0)
      await page.getByRole("button", { name: "Rückgängig", exact: true }).click()
      await expect(title(page)).toHaveValue("Backtag")
      await expect(card(page).getByLabel("Kurztext")).toHaveValue("Mit eigenem Mehl.")
      await expect(status(page)).toContainText("Entwurf, noch nicht online")
    })

    test("a long line shows whole while it is written, and Enter does not break it", async ({ page, site }) => {
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/${HOFFEST}`)
      await title(page).fill("Hoffest zum Frühlingsanfang mit Brot, Butterkuchen und Musik im Hof")
      await title(page).press("Enter")
      await expect(title(page)).toHaveValue("Hoffest zum Frühlingsanfang mit Brot, Butterkuchen und Musik im Hof")
      expect(await title(page).evaluate((box) => box.scrollHeight <= box.clientHeight && box.scrollWidth <= box.clientWidth)).toBe(true)
    })

    test("a photo put into a text is not missed before anyone could choose it", async ({ page, site }) => {
      await release(site, [["RichText::make('text', 'Text')->required()", "RichText::make('text', 'Text')->embeds('foto')->required()"], ["    ->templates(", "    ->embeds(\\Leporello\\Schema\\Embed::make('foto', 'Foto')->fields(Image::make('bild', 'Bild')->required()))\n    ->templates("]])
      await mkdir(join(site.root, "releases/test/site/embeds"), { recursive: true })
      await site.write("releases/test/site/embeds/foto.php", `<?php /** @var \\Site\\FotoEmbed $embed */ ?><img src="<?= $embed->bild?->url() ?>" alt="">`)
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/${HOFFEST}`)
      await expect(title(page)).toBeVisible()
      if (width === 390) await page.getByRole("button", { name: "Alle Abschnitte" }).click()
      await page.getByRole("button", { name: "Abschnitt hinzufügen" }).click()
      await page.getByRole("menuitem", { name: /^Text/ }).click()
      await card(page).getByRole("button", { name: "Einfügen" }).click()
      await page.getByRole("menuitem", { name: "Foto" }).click()
      const dialog = page.getByRole("dialog", { name: "Foto" })
      await expect(dialog.getByRole("alert")).toHaveCount(0)
      await dialog.getByRole("button", { name: "Aus den Fotos wählen" }).click()
      await dialog.getByRole("radio").first().click()
      await dialog.getByRole("button", { name: "Fertig" }).click()
      await expect(card(page).getByRole("group", { name: "Foto" })).toBeVisible()
      await expect(card(page).getByRole("alert")).toHaveCount(0)
    })
  })
}

test("one press shows the page as on a phone and one as on a computer", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Startseite")
  const inner = () => page.locator("iframe").evaluate((frame) => (frame as HTMLIFrameElement).contentWindow?.innerWidth)
  await expect(canvas(page).locator("body")).toBeVisible()
  await page.getByRole("button", { name: "Am Handy" }).click()
  await expect.poll(inner).toBe(390)
  await shot(page, "as-phone")
  await page.getByRole("button", { name: "Am Computer" }).click()
  await expect.poll(async () => (await inner()) ?? 0).toBeGreaterThanOrEqual(1200)
  await expect(card(page)).toBeHidden()
  await shot(page, "as-computer")

  // A look, and back to work with a click on what is to change.
  await canvas(page).getByRole("heading", { level: 1 }).click()
  await expect(card(page)).toBeVisible()
  await expect(page.getByRole("button", { name: "Am Computer" })).toHaveAttribute("aria-pressed", "false")
})

test("on a phone the form and the page are one press apart", async ({ page, site }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await logIn(page, site)
  await openPage(page, "Über die Backstube")
  await expect(title(page)).toBeInViewport()
  const [form, look] = [page.getByRole("button", { name: "Formular" }), page.getByRole("button", { name: "Seite ansehen" })]
  await expect(form).toHaveAttribute("aria-pressed", "true")
  await look.click()
  await expect(page.locator("iframe")).toBeInViewport({ ratio: 0.3 })
  await expect(look).toHaveAttribute("aria-pressed", "true")
  // They are part of the bar, so they never lie on the form or the page.
  const [bar, button] = [await page.getByRole("banner").boundingBox(), await look.boundingBox()]
  expect((button?.y ?? 0) + (button?.height ?? 0)).toBeLessThanOrEqual((bar?.y ?? 0) + (bar?.height ?? 0))
  await form.click()
  await expect(title(page)).toBeInViewport()
})

test("the page says once that one can write on it", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  const hint = page.getByText("Klick in einen Text auf der Seite, dann schreibst du gleich dort.")
  await expect(hint).toBeVisible()
  await canvas(page).getByRole("heading", { level: 1 }).click()
  await expect(canvas(page).getByRole("textbox")).toBeFocused()
  await openPage(page, "Kontakt")
  await expect(canvas(page).locator("body")).toBeVisible()
  await expect(hint).toHaveCount(0)
})

test("a kind of Page chosen by hand lies where its Template says", async ({ page, site }) => {
  await logIn(page, site)
  await newPage(page)
  await chooseKind(page, "Artikel")
  await page.getByRole("button", { name: "Weiter" }).click()
  await expect(page.getByRole("alert")).toContainText("Schreib hier, wie sie heißen soll.")
})
