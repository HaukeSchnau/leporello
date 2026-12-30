import { execFile } from "node:child_process"
import { readdir } from "node:fs/promises"
import { join, resolve } from "node:path"
import { promisify } from "node:util"
import type { Locator, Page } from "@playwright/test"
import { chooseTarget, EMAIL, expect, KURS, openPage, PASSWORD, type Site, test } from "./site.ts"

// The Formular's colour Field, several options, Fields that show by another's value, a Section that takes the
// Page's Tone, and a list of pictures as a grid. With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const run = promisify(execFile)
const leporello = resolve(import.meta.dirname, "../../bin/leporello")
const PHOTO = "md_01JFQB00000000000000000000"
const HERO = "se_01JFQA0HER0000000000000000"

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
}

const formular = (page: Page) => page.getByRole("region", { name: "Formular" })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const language = (page: Page) => page.getByRole("region", { name: "Sprache", exact: true })
const saved = (page: Page) => expect(status(page)).toContainText("Gespeichert")

const open = async (page: Page, title: string) => {
  await openPage(page, title)
  await expect(formular(page)).toBeVisible()
}

const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(status(page)).toContainText("online")
}

const fieldsOf = async (site: Site, path: string): Promise<Record<string, unknown>> => JSON.parse(await site.read(`content/${path}/page.json`)).fields

/** What the server holds of the person's draft of the Brotbackkurs, by Field. */
const draftOf = async (site: Site): Promise<Record<string, unknown>> => {
  const folder = "content/.changes/pending"
  const files = await readdir(join(site.root, folder)).catch(() => [])
  const sets = await Promise.all(files.map(async (file) => JSON.parse(await site.read(`${folder}/${file}`))))
  return Object.fromEntries(sets.flatMap(({ changes }) => changes.filter((change: { page: string }) => change.page === KURS).map((change: { field: string; after: unknown }) => [change.field, change.after])))
}

/** Adds Fields to the Brotbackkurs's Template or the hero, and other changes to the Schema, as a new release brings them. */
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

const content = async (site: Site, path: string, change: (fields: Record<string, unknown>) => void) => {
  const page = JSON.parse(await site.read(`content/${path}/page.json`))
  change(page.fields)
  await site.write(`content/${path}/page.json`, `${JSON.stringify(page, null, 4)}\n`)
}

const COLOURS = ["    ->kit(", "    ->colours(blau: '#1e3a4c', gelb: '#ffd400')\n    ->kit("] as const
const USE = ["use Leporello\\Schema\\Custom;", "use Leporello\\Schema\\Colour;\nuse Leporello\\Schema\\Custom;"] as const
const onKurs = (fields: string) => ["            Link::make('anmeldung'", `            ${fields},\n            Link::make('anmeldung'`] as const
const PLACE = "Select::make('ort', 'Ort')->options(backstube: 'Backstube', anderer: 'Anderer Ort'), Text::make('ortsname', 'Name des Ortes')->required()->when('ort', 'anderer')"

const shot = async (page: Page, name: string, width: number, of: Page | Locator = page) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots === undefined) return
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme })
    await of.screenshot({ path: join(shots, `${name}-${width}-${colorScheme}.png`) })
  }
  await page.emulateMedia({ colorScheme: null })
}

/** Fifty entries that show the fixture's photo, each with a title of its own. */
const fifty = Array.from({ length: 50 }, (_, i) => ({ id: `it_01JFQAGA${String(i).padStart(18, "0")}`, fields: { foto: PHOTO, titel: `Bild ${i + 1}` } }))
const GALLERY = "Items::make('galerie', 'Galerie')->fields(Image::make('foto', 'Foto')->required(), Text::make('titel', 'Titel')->required())"

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("a colour is pasted, picked or chosen among the Site's, and always shows", async ({ page, site }) => {
      await release(site, [onKurs("Colour::make('farbe', 'Farbe')->help('Für den Zettel.'), Colour::make('rand', 'Rand')->options(blau: 'Blau', gelb: 'Gelb')->free()"), COLOURS, USE])
      await logIn(page, site)
      await open(page, "Brotbackkurs")
      const code = formular(page).getByLabel("Farbe", { exact: true })
      const picker = formular(page).getByLabel("Farbe auswählen")
      const swatch = formular(page).locator(".fe", { has: page.getByLabel("Farbe", { exact: true }) }).locator(".col-sw")
      await expect(swatch).toHaveAttribute("data-none", "")

      await code.fill("  3A7BD5 ")
      await expect(swatch).toHaveCSS("background-color", "rgb(58, 123, 213)")
      await expect(picker).toHaveValue("#3a7bd5")
      await expect(code).toHaveAccessibleDescription("Für den Zettel.")
      await code.blur()
      await saved(page)

      await code.fill("#12")
      await expect(code).toHaveAccessibleDescription("Bitte gib eine Farbe wie #3a7bd5 an.")
      await expect(swatch).toHaveAttribute("data-none", "")
      await shot(page, "farbe-falsch", width, formular(page).locator(".fe", { has: page.getByLabel("Farbe", { exact: true }) }))
      await picker.fill("#ffd500")
      await expect(code).toHaveValue("#ffd500")
      await picker.blur()

      const rand = formular(page).getByRole("group", { name: "Rand" })
      await rand.getByRole("radio", { name: "Keine Farbe" }).focus()
      await page.keyboard.press("ArrowRight")
      await expect(rand.getByRole("radio", { name: "Blau" })).toBeChecked()
      await rand.getByLabel("Eigene Farbe").fill("#abc")
      await expect(rand.getByRole("radio", { checked: true })).toHaveCount(0)
      await shot(page, "farbe", width, formular(page).locator(".fe", { has: page.getByRole("group", { name: "Rand" }) }))
      await rand.getByRole("radio", { name: "Gelb" }).check({ force: true })
      await expect(rand.getByLabel("Eigene Farbe")).toHaveValue("")
      await saved(page)
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(rand.getByLabel("Eigene Farbe")).toHaveValue("#aabbcc")
      await page.keyboard.press("Control+Shift+Z")
      await expect(rand.getByRole("radio", { name: "Gelb" })).toBeChecked()

      await publish(page)
      expect(await fieldsOf(site, "termine/brotbackkurs")).toMatchObject({ farbe: "#ffd500", rand: "gelb" })
    })

    test("many short options are one stop of Tab and little height, and the arrow keys go through them", async ({ page, site }) => {
      const years = Array.from({ length: 9 }, (_, i) => `j${i + 5}: 'Jahrgang ${i + 5}'`).join(", ")
      await release(site, [onKurs(`Select::make('fuer', 'Für wen')->options(alle: 'Alle', eltern: 'Eltern', gaeste: 'Gäste', ${years})->multiple(), Text::make('danach', 'Danach')`)])
      await logIn(page, site)
      await open(page, "Brotbackkurs")
      const group = formular(page).getByRole("group", { name: "Für wen" })
      const box = (name: string) => group.getByRole("checkbox", { name, exact: true })
      await expect(group.getByRole("checkbox")).toHaveCount(12)
      for (const one of await group.getByRole("checkbox").all()) await expect(one).toBeVisible()
      expect((await group.boundingBox())?.height ?? Infinity, "Two in a line would take 180 px and the rest of the group 50.").toBeLessThan(200)

      await box("Alle").focus()
      await page.keyboard.press("ArrowRight")
      await page.keyboard.press("Space")
      await page.keyboard.press("ArrowUp")
      await page.keyboard.press("ArrowLeft")
      await expect(box("Jahrgang 13")).toBeFocused()
      await page.keyboard.press("Space")
      await expect(group.getByRole("checkbox", { checked: true })).toHaveCount(2)
      await group.scrollIntoViewIfNeeded()
      await shot(page, "viele-optionen", width, group)
      await page.keyboard.press("Tab")
      await expect(formular(page).getByLabel("Danach")).toBeFocused()
      await page.keyboard.press("Shift+Tab")
      await expect(box("Jahrgang 13")).toBeFocused()
      await publish(page)
      expect((await fieldsOf(site, "termine/brotbackkurs")).fuer).toEqual(["eltern", "j13"])
    })

    test("several options are ticked by keyboard and stored in the Schema's order", async ({ page, site }) => {
      await release(site, [onKurs("Select::make('tage', 'Tage')->options(mo: 'Montag', mi: 'Mittwoch', fr: 'Freitag', sa: 'Samstag')->multiple()->required()")])
      await logIn(page, site)
      await open(page, "Brotbackkurs")
      const tage = formular(page).getByRole("group", { name: "Tage (Pflichtfeld)" })
      await tage.getByRole("checkbox", { name: "Montag" }).focus()
      await tage.getByRole("checkbox", { name: "Montag" }).blur()
      await expect(tage).toHaveAccessibleDescription("Bitte füll dieses Feld aus.")

      await tage.getByRole("checkbox", { name: "Freitag" }).focus()
      await page.keyboard.press("Space")
      await tage.getByRole("checkbox", { name: "Montag" }).focus()
      await page.keyboard.press("Space")
      await expect(tage.getByRole("checkbox", { checked: true })).toHaveCount(2)
      await shot(page, "mehrere-optionen", width, tage)
      await publish(page)
      expect((await fieldsOf(site, "termine/brotbackkurs")).tage).toEqual(["mo", "fr"])

      await tage.getByRole("checkbox", { name: "Montag" }).uncheck()
      await tage.getByRole("checkbox", { name: "Freitag" }).uncheck()
      await expect(page.getByRole("button", { name: "„Tage“ fehlt noch" })).toBeVisible()
    })

    test("a Field appears when it is needed, is asked for only then, and keeps its value while hidden", async ({ page, site }) => {
      await release(site, [onKurs(PLACE)])
      await logIn(page, site)
      await open(page, "Brotbackkurs")
      const ort = formular(page).getByLabel("Ort", { exact: true })
      const name = formular(page).getByLabel("Name des Ortes (Pflichtfeld)")
      await expect(ort).toBeVisible()
      await expect(name).toHaveCount(0)
      await expect(status(page)).toHaveText("Online")

      await ort.selectOption("Anderer Ort")
      await expect(name).toBeVisible()
      const missing = page.getByRole("button", { name: "„Name des Ortes“ fehlt noch" })
      await expect(missing, "What just appeared is no mistake yet.").toHaveCount(0)
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(missing).toBeVisible()
      await shot(page, "feld-erscheint", width)
      await missing.press("Enter")
      await expect(name).toBeFocused()
      await page.keyboard.type("Rathaus")
      await saved(page)
      await publish(page)
      expect(await fieldsOf(site, "termine/brotbackkurs")).toMatchObject({ ort: "anderer", ortsname: "Rathaus" })

      await name.fill("")
      await name.blur()
      await expect(missing).toBeVisible()
      await ort.selectOption("Backstube")
      await expect(name).toHaveCount(0)
      await expect(missing).toHaveCount(0)
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(name).toHaveValue("Rathaus")
      await ort.selectOption("Backstube")
      await publish(page)
      expect(await fieldsOf(site, "termine/brotbackkurs")).toMatchObject({ ort: "backstube", ortsname: "Rathaus" })
      expect(await site.check()).toEqual([])
      await ort.selectOption("Anderer Ort")
      await expect(name).toHaveValue("Rathaus")
    })

    test("in a Section too, and in another language there is nothing to translate while it hides", async ({ page, site }) => {
      await release(site, [["                Image::make('bild', 'Bild'),\n            ),", `                Image::make('bild', 'Bild'),\n                ${PLACE},\n            ),`]])
      await content(site, "backstube", (fields) => {
        const hero = (fields.inhalt as Array<{ id: string; fields: Record<string, unknown> }>).find((section) => section.id === HERO)
        if (hero !== undefined) Object.assign(hero.fields, { ort: "backstube", ortsname: "Rathaus" })
      })
      await logIn(page, site)
      await open(page, "Über die Backstube")
      await page.getByRole("navigation", { name: "Abschnitte" }).getByRole("button", { name: /^Abschnitt 1: Titelbild/ }).click()
      const ort = formular(page).getByLabel("Ort", { exact: true })
      await expect(ort).toHaveValue("backstube")
      await expect(formular(page).getByLabel("Name des Ortes (Pflichtfeld)")).toHaveCount(0)

      await language(page).getByRole("button", { name: /^Englisch/ }).click()
      await expect(formular(page).getByRole("group", { name: "Überschrift" })).toBeVisible()
      await expect(formular(page).getByRole("group", { name: "Name des Ortes" })).toHaveCount(0)
      await language(page).getByRole("button", { name: "Deutsch" }).click()
      await ort.selectOption("Anderer Ort")
      await expect(formular(page).getByLabel("Name des Ortes (Pflichtfeld)")).toHaveValue("Rathaus")
      await saved(page)
      await language(page).getByRole("button", { name: /^Englisch/ }).click()
      await expect(formular(page).getByRole("group", { name: "Name des Ortes" })).toContainText("Rathaus")
    })

    test("a Section without Tones of its own shows no Hintergrund and follows the Page's Field", async ({ page, site }) => {
      await release(site, [
        ["->variants(geteilt: 'Bild daneben', schlicht: 'Nur Text')\n            ->tones('hell', 'dunkel')", "->variants(geteilt: 'Bild daneben', schlicht: 'Nur Text')"],
        ["Template::make('abschnitte', 'Seite mit Abschnitten')->fields(", "Template::make('abschnitte', 'Seite mit Abschnitten')->toneField('grund')->fields(Select::make('grund', 'Hintergrund')->options(hell: 'Hell', dunkel: 'Dunkel'),"],
      ])
      await logIn(page, site)
      await open(page, "Über die Backstube")
      const hero = page.frameLocator("iframe").first().locator(`#${HERO}`)
      await expect(hero).toHaveAttribute("data-tone", "hell")

      await formular(page).getByLabel("Hintergrund").selectOption("Dunkel")
      await expect(hero).toHaveAttribute("data-tone", "dunkel")
      await page.getByRole("navigation", { name: "Abschnitte" }).getByRole("button", { name: /^Abschnitt 1: Titelbild/ }).click()
      await expect(formular(page).getByRole("radiogroup", { name: "Darstellung" })).toBeVisible()
      await expect(formular(page).getByRole("radiogroup", { name: "Hintergrund" })).toHaveCount(0)
      await publish(page)
      expect(await site.check()).toEqual([])
    })

    test("a Section that takes the Page's Tone leaves the Page's own background in view, and one inside another Tone paints", async ({ page, site }) => {
      await release(site, [
        ["->variants(geteilt: 'Bild daneben', schlicht: 'Nur Text')\n            ->tones('hell', 'dunkel')", "->variants(geteilt: 'Bild daneben', schlicht: 'Nur Text')"],
        ["Items::make('zeiten', 'Zeiten')->fields(", "Sections::make('innen', 'Innen')->allow('hero'),\n                Items::make('zeiten', 'Zeiten')->fields("],
      ])
      await site.write("releases/test/site/layout.php", (await site.read("releases/test/site/layout.php")).replace("<nav>", '<body data-tone="<?= $page->tone() ?>">\n<nav>'))
      await site.write("releases/test/site/theme.css", `${await site.read("releases/test/site/theme.css")}\nbody[data-tone="hell"] {\n\tbackground: linear-gradient(var(--line), var(--bg));\n}\n`)
      const template = "releases/test/site/templates/abschnitte.php"
      await site.write(template, `${await site.read(template)}<div id="kasten" data-tone="dunkel"><?= $page->inhalt[0] ?? '' ?></div>\n`)
      const times = "releases/test/site/sections/oeffnungszeiten.php"
      await site.write(times, `${await site.read(times)}<?php foreach ($section->innen as $innen): ?><?= $innen ?><?php endforeach ?>\n`)
      await run(process.env.PHP ?? "php", [leporello, "build"], { cwd: site.root })
      const inner = { type: "hero", variant: "schlicht", tone: null, fields: { titel: "Innen", bild: null } }
      await content(site, "backstube", (fields) => {
        const [hero, hours] = fields.inhalt as Array<{ id: string; tone: string; fields: Record<string, unknown> }>
        if (hero === undefined || hours === undefined) throw new Error("The fixture's Sections changed")
        Object.assign(hours, { tone: "dunkel" })
        Object.assign(hours.fields, { innen: [{ id: "se_01JFQA0HER0000000000000009", ...inner }] })
      })
      expect(await site.check()).toEqual([])
      await page.goto(`${site.url}/backstube/`)

      const paints = (of: Locator) => of.evaluate((element) => getComputedStyle(element).backgroundColor)
      const [none, dark, light] = ["rgba(0, 0, 0, 0)", "rgb(30, 58, 76)", "rgb(255, 250, 241)"]
      const heroes = page.locator("section.hero")
      expect(await page.locator("body").evaluate((element) => getComputedStyle(element).backgroundImage)).toContain("linear-gradient")
      expect(await paints(heroes.nth(0)), "The Page painted its Tone already.").toBe(none)
      await expect(heroes.nth(0)).toHaveCSS("color", "rgb(30, 58, 76)")
      expect(await paints(page.locator("section.oeffnungszeiten")), "Its own Tone.").toBe(dark)
      expect(await paints(page.locator("section.oeffnungszeiten section.hero")), "The Page's Tone inside a Section with another one.").toBe(light)
      expect(await paints(page.locator("#kasten section.hero")), "And inside an element of the Template with another one.").toBe(light)
      await shot(page, "grund-der-seite", width)

      // Header and footer in one Tone, and the Page's own on an element between them.
      await page.evaluate(() => {
        document.body.dataset.tone = "dunkel"
        document.querySelector<HTMLElement>("#kasten")!.dataset.tone = "hell"
      })
      expect(await paints(page.locator("#kasten section.hero")), "That element painted it already.").toBe(none)
      expect(await paints(heroes.nth(0)), "Nothing around it did.").toBe(light)
    })

    test("a time typed for one Section is not in the next Section's empty date", async ({ page, site }) => {
      await release(site, [["Items::make('zeiten', 'Zeiten')->fields(", "Date::make('ab', 'Gilt ab')->withTime(optional: true),\n                Items::make('zeiten', 'Zeiten')->fields("]])
      await content(site, "backstube", (fields) => {
        const sections = fields.inhalt as Array<Record<string, unknown>>
        const hours = sections.find(({ type }) => type === "oeffnungszeiten")
        if (hours === undefined) throw new Error("The fixture's Sections changed")
        sections.splice(0, sections.length, { ...hours, id: "se_01JFQA0AB00000000000000001" }, { ...hours, id: "se_01JFQA0AB00000000000000002" })
      })
      await logIn(page, site)
      await open(page, "Über die Backstube")
      const rail = page.getByRole("navigation", { name: "Abschnitte" })
      const day = formular(page).getByLabel("Gilt ab", { exact: true })
      const time = formular(page).getByLabel("Uhrzeit für „Gilt ab“")
      await rail.getByRole("button", { name: /^Abschnitt 1:/ }).click()
      await day.fill("2027-05-08")
      await time.fill("19:30")
      await day.fill("")
      await day.blur()
      await expect(time, "A day that is typed anew keeps its time.").toHaveValue("19:30")

      await rail.getByRole("button", { name: /^Abschnitt 2:/ }).click()

      await expect(day).toHaveValue("")
      await expect(time).toHaveValue("")
    })

    test("a photo that a choice asks for holds back that choice alone, and says so at the photo", async ({ page, site }) => {
      await release(site, [onKurs("Select::make('ort', 'Ort')->options(backstube: 'Backstube', anderer: 'Anderer Ort'), Image::make('lageplan', 'Lageplan')->required()->when('ort', 'anderer')")])
      await logIn(page, site)
      await open(page, "Brotbackkurs")
      await formular(page).getByLabel("Ort", { exact: true }).selectOption("Anderer Ort")
      await expect(status(page)).toContainText("Noch nicht alles gespeichert")
      await formular(page).getByLabel(/^Titel/).fill("Brotbackkurs am See")
      await expect.poll(() => draftOf(site)).toEqual({ title: "Brotbackkurs am See" })

      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      const missing = page.getByRole("button", { name: "„Lageplan“ fehlt noch" })
      await expect(missing).toBeVisible()
      const plan = formular(page).getByRole("group", { name: "Lageplan (Pflichtfeld)" })
      await expect(plan).toContainText("Bitte füll dieses Feld aus.")
      await shot(page, "foto-fehlt", width)
      expect(await fieldsOf(site, "termine/brotbackkurs")).toMatchObject({ title: "Brotbackkurs" })

      await plan.getByLabel(/hochladen/).setInputFiles(await site.photo("plan.jpg", 400, 300))
      await expect(missing).toHaveCount(0)
      await saved(page)
      await publish(page)
      expect(await fieldsOf(site, "termine/brotbackkurs")).toMatchObject({ title: "Brotbackkurs am See", ort: "anderer", lageplan: expect.stringMatching(/^md_/) })
    })

    test("a Translation that breaks a rule and shows again holds back what made it show, and says so where it is", async ({ page, site }) => {
      const SHORT = "Text::make('zusatz', 'Zusatz')->maxLength(5)->when('ort', 'anderer')"
      const HERO_TITLE = "Text::make('titel', 'Überschrift')->required()->maxLength(70),"
      const ORT = "Select::make('ort', 'Ort')->options(backstube: 'Backstube', anderer: 'Anderer Ort')"
      await release(site, [onKurs(`${ORT}, ${SHORT}`), [HERO_TITLE, `${HERO_TITLE} ${ORT}, ${SHORT},`]])
      const tooLong = { value: "Much too long", source: "0000000000000000" }
      const kurs = JSON.parse(await site.read("content/termine/brotbackkurs/page.json"))
      await site.write("content/termine/brotbackkurs/page.json", JSON.stringify({ ...kurs, fields: { ...kurs.fields, ort: "backstube", zusatz: "Saal" }, translations: { en: { zusatz: tooLong } } }))
      const backstube = JSON.parse(await site.read("content/backstube/page.json"))
      Object.assign(backstube.fields.inhalt[0].fields, { ort: "backstube", zusatz: "Saal" })
      await site.write("content/backstube/page.json", JSON.stringify({ ...backstube, translations: { en: { [`inhalt/${HERO}/zusatz`]: tooLong } } }))
      expect(await site.check()).toEqual([])
      await logIn(page, site)

      await open(page, "Brotbackkurs")
      await formular(page).getByLabel("Ort", { exact: true }).selectOption("Anderer Ort")
      const wrong = page.locator(".bar-why")
      await expect(wrong).toHaveText("„Zusatz (en)“ stimmt noch nicht")
      await expect(status(page)).toContainText("Noch nicht alles gespeichert")
      await formular(page).getByLabel(/^Titel/).fill("Brotbackkurs am See")
      await expect.poll(() => draftOf(site)).toEqual({ title: "Brotbackkurs am See" })
      await wrong.click()
      const english = formular(page).getByLabel("Zusatz (Englisch)")
      await expect(english).toBeFocused()
      await shot(page, "uebersetzung-zu-lang", width)
      await english.fill("Hall")
      await expect(wrong).toHaveCount(0)
      await saved(page)
      await publish(page)
      expect(await fieldsOf(site, "termine/brotbackkurs")).toMatchObject({ title: "Brotbackkurs am See", ort: "anderer" })

      // The same inside a Section, whose stack waits while the title goes to the server.
      await open(page, "Über die Backstube")
      await language(page).getByRole("button", { name: "Deutsch" }).click()
      await page.frameLocator('iframe[title="Vorschau der Seite"]').getByRole("heading", { name: "Brot vom Hafen" }).click()
      await formular(page).getByLabel("Ort", { exact: true }).selectOption("Anderer Ort")
      await expect(wrong).toContainText("Zusatz (en)“ stimmt noch nicht")
      await expect(status(page)).toContainText("Noch nicht alles gespeichert")
      await wrong.click()
      await english.fill("Hall")
      await expect(wrong).toHaveCount(0)
      await saved(page)
      await publish(page)
      expect(await site.check()).toEqual([])
    })

    test("a date takes a time only when the person wants one", async ({ page, site }) => {
      await release(site, [["Date::make('start', 'Beginn')->required()->withTime()", "Date::make('start', 'Beginn')->required()->withTime(optional: true)"]])
      await logIn(page, site)
      await open(page, "Brotbackkurs")
      const field = formular(page).locator(".fe", { has: page.getByLabel("Beginn (Pflichtfeld)") })
      const [day, time] = [field.getByLabel("Beginn (Pflichtfeld)"), field.getByLabel("Uhrzeit für „Beginn“")]
      const stored = async () => (await fieldsOf(site, "termine/brotbackkurs")).start
      await expect(day).toHaveValue("14.02.2027")
      await expect(time).toHaveValue("10:00")
      await field.scrollIntoViewIfNeeded()
      await shot(page, "datum-mit-uhrzeit", width)

      await time.fill("")
      await expect(day).toHaveValue("14.02.2027")
      await shot(page, "datum-ohne-uhrzeit", width)
      await publish(page)
      expect(await stored()).toBe("2027-02-14")
      expect(await site.check()).toEqual([])
      await page.reload()
      await expect(time).toHaveValue("")

      await time.fill("18:30")
      await day.fill("")
      await day.blur()
      await expect(day).toHaveAccessibleDescription("Bitte gib auch den Tag an.")
      await day.fill("2027-02-15")
      await expect(time, "A day typed anew keeps the time.").toHaveValue("18:30")
      await day.blur()
      await saved(page)
      await time.fill("")
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(time).toHaveValue("18:30")
      await publish(page)
      expect(await stored()).toBe("2027-02-15T18:30")
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
    })

    test("a Field for the link above it shows once there is one", async ({ page, site }) => {
      await release(site, [onKurs("Link::make('video', 'Video'), Select::make('format', 'Format des Videos')->options(breit: 'Quer', hoch: 'Hochkant')->required()->whenFilled('video')")])
      await logIn(page, site)
      await open(page, "Brotbackkurs")
      const format = formular(page).getByLabel("Format des Videos (Pflichtfeld)")
      const video = formular(page).getByRole("group", { name: "Video", exact: true })
      await expect(video).toBeVisible()
      await expect(format).toHaveCount(0)
      await expect(status(page)).toHaveText("Online")

      await video.scrollIntoViewIfNeeded()
      await shot(page, "video-leer", width)
      await chooseTarget(video, "https://video.example/fest", /Andere Website/)
      await expect(format).toBeVisible()
      await shot(page, "video-verlinkt", width)
      await format.selectOption("Hochkant")
      await publish(page)
      expect(await fieldsOf(site, "termine/brotbackkurs")).toMatchObject({ video: "https://video.example/fest", format: "hoch" })
    })

    test("fifty pictures are a grid with its buttons above, sorted by mouse and keyboard, and one opens on a click", async ({ page, site }) => {
      await release(site, [onKurs(GALLERY)])
      await content(site, "termine/brotbackkurs", (fields) => Object.assign(fields, { galerie: fifty }))
      await logIn(page, site)
      await open(page, "Brotbackkurs")
      const gallery = formular(page).getByRole("group", { name: "Galerie" })
      const tiles = gallery.locator(".lst-items > .li")
      const names = gallery.locator(".li-name")
      await expect(tiles).toHaveCount(50)
      await expect(gallery.locator("img.tile-pic")).toHaveCount(50)
      await expect(gallery.locator(".li-fs")).toHaveCount(0)

      const box = await gallery.boundingBox()
      const add = await gallery.locator(".img-up", { hasText: "Fotos hochladen" }).boundingBox()
      expect((add?.y ?? Infinity) - (box?.y ?? 0)).toBeLessThan(60)
      expect(box?.height ?? Infinity).toBeLessThan(5000)
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
      await gallery.scrollIntoViewIfNeeded()
      await tiles.first().scrollIntoViewIfNeeded()
      await shot(page, "raster", width)

      // By keyboard, to the right.
      await tiles.first().getByRole("button", { name: "Eintrag 1 verschieben" }).focus()
      await page.keyboard.press("Space")
      await expect(page.getByText("Eintrag 1 ist jetzt an Stelle 1.")).toBeAttached()
      // dnd-kit hears no key in the first milliseconds after the lift.
      await page.waitForTimeout(100)
      await page.keyboard.press("ArrowRight")
      await expect(page.getByText("Eintrag 1 ist jetzt an Stelle 2.")).toBeAttached()
      await page.keyboard.press("Space")
      await expect(names.first()).toHaveText("Bild 2")
      await expect(names.nth(1)).toHaveText("Bild 1")

      // By mouse, on the picture itself, which does not open it.
      const [from, to] = [await tiles.nth(2).locator("img").boundingBox(), await tiles.first().locator("img").boundingBox()]
      if (from === null || to === null) throw new Error("The pictures are not on the screen")
      await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2)
      await page.mouse.down()
      await page.mouse.move(from.x, from.y + from.height / 2, { steps: 4 })
      await page.mouse.move(to.x + to.width / 2, to.y + to.height / 2, { steps: 12 })
      await page.mouse.up()
      await expect(names.first()).toHaveText("Bild 3")
      await expect(gallery.locator(".li-fs")).toHaveCount(0)

      await tiles.nth(1).locator("img").click()
      const entry = tiles.nth(1)
      await expect(entry.getByLabel("Titel (Pflichtfeld)")).toHaveValue("Bild 2")
      await shot(page, "raster-offen", width)
      await entry.getByLabel("Titel (Pflichtfeld)").fill("")
      const toggle = entry.locator("[aria-expanded]").first()
      await toggle.focus()
      await page.keyboard.press("Enter")
      await expect(entry.getByLabel("Titel (Pflichtfeld)"), "A closed picture has its title below it.").toHaveValue("")
      await expect(toggle, "The focus stays on the entry that closes.").toBeFocused()
      await page.getByRole("button", { name: "„Galerie, Eintrag 2: Titel“ fehlt noch" }).press("Enter")
      await expect(entry.getByLabel("Titel (Pflichtfeld)")).toBeFocused()
      await page.keyboard.type("Neu")
      await saved(page)
      await publish(page)
      const galerie = (await fieldsOf(site, "termine/brotbackkurs")).galerie as ReadonlyArray<{ fields: { titel: string } }>
      expect(galerie.slice(0, 4).map((item) => item.fields.titel)).toEqual(["Bild 3", "Neu", "Bild 1", "Bild 4"])
    })

    test("pictures added at once stay closed, and the cursor is in what the first one lacks", async ({ page, site }) => {
      await release(site, [onKurs(GALLERY)])
      await logIn(page, site)
      await open(page, "Brotbackkurs")
      const gallery = formular(page).getByRole("group", { name: "Galerie" })
      await gallery.getByLabel("Fotos hochladen").setInputFiles([await site.photo("Eins.jpg", 600, 400), await site.photo("Zwei.jpg", 400, 600)])

      await expect(gallery.locator(".li-name")).toHaveText(["Eins", "Zwei"])
      await expect(gallery.locator(".li-fs")).toHaveCount(0)
      await expect(gallery.getByRole("alert"), "Nobody has had the chance to write a title yet.").toHaveCount(0)
      const titles = gallery.getByLabel("Titel (Pflichtfeld)")
      await expect(titles.first()).toBeFocused()
      await expect(titles.first()).toBeInViewport()
      await page.keyboard.type("Der erste Laib")
      await titles.last().fill("Der zweite Laib")
      await saved(page)
    })

    test("an entry goes between two others where the pointer is, or before the one that is open", async ({ page, site }) => {
      await content(site, "termine/brotbackkurs", (fields) =>
        Object.assign(fields, { ablauf: Array.from({ length: 12 }, (_, i) => ({ id: `it_01JFQAAB${String(i).padStart(18, "0")}`, fields: { zeit: "10:00", schritt: `Schritt ${i + 1}` } })) }),
      )
      await logIn(page, site)
      await open(page, "Brotbackkurs")
      const ablauf = formular(page).getByRole("group", { name: "Ablauf" })

      const steps = ablauf.locator(".lst-items > .li")
      await expect(ablauf.getByRole("button", { name: /hinzufügen/ }), "There is one button to add.").toHaveCount(1)

      const between = ablauf.getByRole("button", { name: "+ Eintrag vor Eintrag 2", exact: true })
      await expect(between).toHaveCSS("opacity", "0")
      await between.hover()
      await expect(between).toHaveCSS("opacity", "1")
      await between.click()
      await expect(steps).toHaveCount(13)
      await expect(steps.nth(1).getByLabel("Uhrzeit (Pflichtfeld)")).toBeFocused()
      await expect(steps.nth(2).getByLabel("Schritt (Pflichtfeld)")).toHaveValue("Schritt 2")

      await steps.first().getByLabel("Uhrzeit (Pflichtfeld)").focus()
      await page.keyboard.press("Shift+Tab")
      await page.keyboard.press("Shift+Tab")
      await page.keyboard.press("Shift+Tab")
      await expect(ablauf.getByRole("button", { name: "+ Eintrag vor Eintrag 1", exact: true })).toBeFocused()
      await page.keyboard.press("Enter")
      await expect(steps).toHaveCount(14)
      await expect(steps.first().getByLabel("Uhrzeit (Pflichtfeld)")).toBeFocused()
      await expect(steps.nth(1).getByLabel("Schritt (Pflichtfeld)")).toHaveValue("Schritt 1")
    })

    test("a Proposal shows a colour as a colour and several options by their names", async ({ page, site }) => {
      await release(site, [onKurs("Colour::make('farbe', 'Farbe')->options(blau: 'Blau')->free(), Select::make('tage', 'Tage')->options(mo: 'Montag', fr: 'Freitag')->multiple()"), COLOURS, USE])
      const proposal = (await site.assistant("propose_change", {
        note: "Farbe und Tage",
        changes: [
          { op: "set", page: KURS, field: "farbe", value: "blau" },
          { op: "set", page: KURS, field: "tage", value: ["fr", "mo"] },
        ],
      })) as { reviewUrl: string }
      await logIn(page, site)
      await page.goto(`${site.url}${new URL(proposal.reviewUrl).pathname}`)

      await expect(page.getByText("Montag, Freitag")).toBeVisible()
      await expect(page.locator(".wt-colour")).toHaveText("Blau")
      await expect(page.locator(".wt-colour .col-sw")).toHaveCSS("background-color", "rgb(30, 58, 76)")
      await shot(page, "vorschlag", width)
    })
  })
}
