import { execFile } from "node:child_process"
import { mkdir } from "node:fs/promises"
import { join, resolve } from "node:path"
import { promisify } from "node:util"
import type { Locator, Page } from "@playwright/test"
import { EMAIL, expect, KURS, openPage, PASSWORD, places, type Site, test, toLibrary } from "./site.ts"

// What the panel says is so, and nothing typed goes nowhere: photos without a description count until they have one, a
// press on that leads into the box, a partner's name describes the logo beside it, keys wait for the cursor, and the
// history names who joined. With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const TEAM = "pg_01JFQ9TEAM0000000000000000"
const ALBUM = "pg_01JFQ9A1BVM000000000000000"
const PARTNER = "pg_01JFQ9PARTNER0000000000000"

const status = (page: Page) => page.locator(".bar-status")
const missing = (page: Page, count: number) => status(page).getByRole("button", { name: count === 1 ? "1 Foto ohne Beschreibung" : `${count} Fotos ohne Beschreibung` })
const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(status(page)).toContainText("Veröffentlicht.")
}

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}

const shot = async (page: Page, name: string, width: number) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots === undefined || shots === "") return
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme, reducedMotion: "reduce" })
    await page.screenshot({ path: `${shots}/${name}-${width}-${colorScheme}.png` })
  }
  await page.emulateMedia({ colorScheme: "light" })
}

const item = (n: number, fields: Readonly<Record<string, unknown>>) => ({ id: `it_01JFQ9D0C${String(n).padStart(17, "0")}`, fields })

/** A gallery, partners whose name says what their logo shows, and a team in groups. */
const withPages = async (site: Site) => {
  const schema = "releases/test/site/schema.php"
  await site.write(
    schema,
    (await site.read(schema)).replace("    ->templates(\n", () => `    ->templates(
        Template::make('fotos', 'Fotoseite')->fields($titel(), Items::make('bilder', 'Bilder')->fields(Image::make('bild', 'Bild')->required())),
        Template::make('partner', 'Partnerseite')->fields($titel(), Items::make('partner', 'Partner')->entry('Partner')->fields(Image::make('logo', 'Logo')->required()->describedBy('name'), Text::make('name', 'Name')->required())),
        Template::make('team', 'Team')->fields($titel(), Items::make('gruppen', 'Gruppen')->entry('Gruppe')->fields(Text::make('name', 'Name')->required(), Items::make('leute', 'Leute')->entry('Person')->fields(Text::make('name', 'Name')->required(), Text::make('fach', 'Fach')))),
`),
  )
  const templates = {
    fotos: `<h1><?= $page->title ?></h1><?php foreach ($page->bilder as $b): ?><?= $b->bild->img('20rem') ?><?php endforeach ?>`,
    partner: `<h1><?= $page->title ?></h1><?php foreach ($page->partner as $p): ?><?= $p->logo->img('20rem') ?><?php endforeach ?>`,
    team: `<h1><?= $page->title ?></h1><?php foreach ($page->gruppen as $g): ?><h2><?= $g->name ?></h2><ul><?php foreach ($g->leute as $p): ?><li><?= $p->name ?>, <?= $p->fach ?></li><?php endforeach ?></ul><?php endforeach ?>`,
  }
  for (const [name, body] of Object.entries(templates)) await site.write(`releases/test/site/templates/${name}.php`, body)
  await promisify(execFile)(process.env.PHP ?? "php", [resolve(import.meta.dirname, "../../bin/leporello"), "build"], { cwd: site.root })
  const pages = [
    ["album", ALBUM, "fotos", { title: "Album", bilder: null }],
    ["partner", PARTNER, "partner", { title: "Unsere Partner", partner: null }],
    ["team", TEAM, "team", { title: "Unser Team", gruppen: [item(1, { name: "Backstube", leute: [item(2, { name: "Ole Brandt", fach: "Sauerteig" })] })] }],
  ] as const
  for (const [path, id, template, fields] of pages) {
    await mkdir(join(site.root, "content", path), { recursive: true })
    await site.write(`content/${path}/page.json`, `${JSON.stringify({ format: 2, id, template, status: "listed", fields }, null, 4)}\n`)
  }
}

const box = (card: Locator) => card.getByRole("textbox", { name: /^Beschreibung/ })

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("photos without a description count until each has one, and a press leads into the box", async ({ page, site }) => {
      await withPages(site)
      await logIn(page, site)
      await openPage(page, "Album")
      const list = page.getByRole("group", { name: "Bilder", exact: true })
      await list.getByLabel("Fotos hochladen").setInputFiles([await site.photo("Lauf.jpg", 900, 600), await site.photo("Chor.jpg", 600, 900)])
      await expect(list.getByRole("group", { name: /^Eintrag/ })).toHaveCount(2, { timeout: 40_000 })
      await publish(page)
      const first = box(list.getByRole("group", { name: "Eintrag 1" }))
      const says = (count: number) => (width === 1440 ? expect(missing(page, count)).toBeVisible() : expect(list.getByText("Beschreibung fehlt", { exact: true })).toHaveCount(count))
      await says(2)

      // The next change, a Publish of that and opening the Page again leave them without one, and so the count.
      await page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true }).fill("Album vom Fest")
      await says(2)
      await publish(page)
      await page.goto(`${site.url}/panel/#/`)
      await openPage(page, "Album vom Fest")
      await says(2)
      await shot(page, "fotos-ohne-beschreibung", width)

      // Whoever goes on typing right after the press writes the description.
      if (width === 1440) {
        await missing(page, 2).focus()
        await page.keyboard.press("Enter")
      } else await first.focus()
      await page.keyboard.type("Kinder beim Lauf", { delay: 15 })
      await expect(first).toBeFocused()
      await expect(first).toHaveValue("Kinder beim Lauf")
      await shot(page, "beschreibung-im-feld", width)
      await publish(page)
      await says(1)
      expect(await (await page.request.get(`${site.url}/album/`)).text()).toContain('alt="Kinder beim Lauf"')
    })

    test("a partner's name describes the logo beside it, and nobody is asked for more", async ({ page, site }) => {
      await withPages(site)
      await logIn(page, site)
      await openPage(page, "Unsere Partner")
      const list = page.getByRole("group", { name: "Partner", exact: true })
      await list.getByLabel("Fotos hochladen").setInputFiles(await site.photo("logo-final-2.jpg", 600, 400))
      const entry = list.getByRole("group", { name: "Partner 1" })
      await entry.getByRole("textbox", { name: /^Name/ }).fill("Mühle am Deich")
      await expect(entry.getByRole("textbox", { name: /^Beschreibung/ })).toHaveCount(0)
      await publish(page)

      await expect(status(page)).not.toContainText("ohne Beschreibung")
      expect(await (await page.request.get(`${site.url}/partner/`)).text()).toContain('alt="Mühle am Deich"')
      await shot(page, "partner", width)
      await toLibrary(page, "Fotos")
      await expect(page.getByRole("region", { name: "Fotos", exact: true }).getByText("logo-final-2")).toBeVisible()
      const undescribed = page.getByRole("button", { name: /Ohne Beschreibung|Fotos beschreiben/ })
      if ((await undescribed.count()) > 0) {
        await undescribed.click()
        await expect(page.getByRole("list", { name: "Fotos ohne Beschreibung" }).getByText("logo-final-2")).toHaveCount(0)
      }
    })

    test("what is typed while a Publish is answered and the Page read again stands in its box", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      const raum = page.getByRole("textbox", { name: "Raum", exact: true })
      await page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true }).fill("Brotbackkurs am Deich")
      let isHeld = false
      await page.route(new RegExp(`/panel/api/pages/${KURS}$`), async (route) => {
        isHeld = true
        await new Promise((done) => setTimeout(done, 600))
        await route.continue()
      })
      await page.route(new RegExp(`/panel/api/pages/${KURS}/change-set/publish$`), async (route) => {
        await new Promise((done) => setTimeout(done, 600))
        await route.continue()
      })
      await expect(status(page)).toContainText("Gespeichert")
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await raum.focus()
      await raum.press("End")
      expect(isHeld, "The Page is not read again yet.").toBe(false)
      await expect.poll(() => isHeld).toBe(true)
      await page.keyboard.type(" im Keller", { delay: 40 })

      await expect(raum).toHaveValue("Backstube im Keller")
      await expect(raum).toBeFocused()
      await page.keyboard.type(" links")
      await expect(status(page)).toContainText("Gespeichert")
      await expect.poll(async () => JSON.stringify(await (await page.request.get(`${site.url}/panel/api/pages/${KURS}/change-set`)).json())).toContain("Backstube im Keller links")
    })

    test("what was undone goes online again only after the question said that it does", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      await page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true }).fill("Brotbackkurs FALSCH")
      await publish(page)
      await page.getByRole("button", { name: "Letzte Änderung zurücknehmen" }).click()
      await page.getByRole("dialog").getByRole("button", { name: "Ja, zurücknehmen" }).click()
      await expect(status(page)).toContainText("Zurückgenommen.")
      await page.getByRole("button", { name: "Verlauf" }).click()
      const online = page.getByRole("region", { name: "Verlauf" }).getByRole("button").filter({ hasText: "Jetzt online" })
      const change = page.getByRole("region", { name: "Diese Veröffentlichung" })
      await online.click()

      await change.getByRole("button", { name: "Doch wieder veröffentlichen" }).click()
      const dialog = page.getByRole("dialog", { name: "Doch wieder veröffentlichen?" })
      await expect(dialog).toContainText("Danach steht auf der Website:")
      await expect(dialog.getByRole("listitem")).toHaveText(["Titel: „Brotbackkurs FALSCH“ statt „Brotbackkurs“"])
      await shot(page, "doch-wieder", width)
      await dialog.getByRole("button", { name: "Ja, wieder veröffentlichen" }).click()

      await expect(status(page)).toContainText("Wieder veröffentlicht. So ist es jetzt online.")
      expect(await (await page.request.get(`${site.url}/termine/brotbackkurs/`)).text()).toContain("FALSCH")
      if (width < 900) await page.getByRole("button", { name: "Zurück zum Verlauf" }).click()
      await expect(online).toContainText("Wieder veröffentlicht. Titel: „Brotbackkurs FALSCH“ statt „Brotbackkurs“")
      await online.click()
      await expect(change.getByRole("button", { name: "Diese Änderung zurücknehmen" })).toBeVisible()
    })

    test("the history names who joined with a new group, and shows them beside the page from before", async ({ page, site }) => {
      await withPages(site)
      const before = [item(1, { name: "Backstube", leute: [item(2, { name: "Ole Brandt", fach: "Sauerteig" })] })]
      await site.publishAsColleague(TEAM, { gruppen: [before, [...before, item(3, { name: "Laden", leute: [item(4, { name: "Ines Petersen", fach: "Verkauf" })] })]] })
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/${TEAM}`)
      await page.getByRole("button", { name: "Verlauf" }).click()
      const history = page.getByRole("region", { name: "Verlauf" })
      await expect(history.getByRole("button").filter({ hasText: "Jetzt online" })).toContainText("Gruppe „Laden“ in „Gruppen“ hinzugefügt. Person „Ines Petersen“ in „Laden“ hinzugefügt")

      await history.getByRole("button").filter({ hasText: "Älteste Fassung" }).click()

      const then = page.frameLocator('iframe[title="Die Seite in dieser Fassung"]')
      await expect(then.locator("[data-only-now]").filter({ hasText: "Ines Petersen" })).toBeVisible()
      await expect(then.locator("[data-only-now]").filter({ hasText: "Laden" })).toBeVisible()
      await expect(then.locator("[data-only-now]").filter({ hasText: "Ole Brandt" })).toHaveCount(0)
      await shot(page, "verlauf-wer-dazukam", width)
    })
  })
}
