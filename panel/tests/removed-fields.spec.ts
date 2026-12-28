import { readdir } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { ABLAUF, EMAIL, expect, go, KONTAKT, KURS, PASSWORD, type Site, test } from "./site.ts"

// An update of the Site removes a Field, a Section type or a list's sub-field that a draft on the server, or
// the live Page, still holds. Nobody is locked out of the Page by it: what was typed there shows to copy, and
// everything else is saved and goes online. With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const BACKSTUBE = "pg_01JFQ9ABSCHN1TTE0000000000"
const HERO = "se_01JFQA0HER0000000000000000"
const SCHEMA = "releases/test/site/schema.php"
const RAUM = "            Text::make('raum', 'Raum')->translatable(false),\n"

const logIn = async (page: Page, site: Site, id: string) => {
  await page.goto(`${site.url}/panel/#/seiten/${id}`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden", exact: true }).click()
  await site.secondFactor(page)
  await expect(page.getByRole("region", { name: "Formular" })).toBeVisible()
}

const formular = (page: Page) => page.getByRole("region", { name: "Formular" })
const field = (page: Page, name: string) => formular(page).getByRole("textbox", { name, exact: true })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const gone = (page: Page) => page.getByRole("region", { name: /gibt es so nicht mehr/ })
const publish = async (page: Page) => {
  await expect(status(page).locator("small")).toHaveText(/^Gespeichert/)
  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(status(page)).toContainText("Veröffentlicht.")
}

/** The person's draft of a record as the server holds it, saved as a tab from before the update saves it. */
const save = (page: Page, record: string, changes: ReadonlyArray<{ readonly page?: string; readonly field: string; readonly lang?: string; readonly before: unknown; readonly after: unknown }>) =>
  page.evaluate(
    async ([id, all]) => {
      const { csrf }: { csrf: string } = await (await fetch("/panel/api/session")).json()
      const response = await fetch(`/panel/api/${id.startsWith("md_") ? "media" : "pages"}/${id}/change-set`, {
        method: "PUT",
        headers: { "Content-Type": "application/json", "X-Leporello-Csrf": csrf },
        body: JSON.stringify({ changeSet: null, rev: 0, changes: all }),
      })
      if (!response.ok) throw new Error(`The draft was refused with ${response.status}: ${await response.text()}`)
    },
    [record, changes] as const,
  )

/** The update: each piece of the Schema gives way to another, and the panel opens again on it. */
const update = async (page: Page, site: Site, pieces: Readonly<Record<string, string>>) => {
  let php = await site.read(SCHEMA)
  for (const [piece, instead] of Object.entries(pieces)) {
    expect(php.split(piece), `The Schema has this once: ${piece}`).toHaveLength(2)
    php = php.replace(piece, instead)
  }
  await site.write(SCHEMA, php)
  await page.reload()
}

const live = async (site: Site, path: string) => JSON.parse(await site.read(`content/${path}/page.json`)).fields
const pending = async (site: Site) => {
  const files = (await readdir(join(site.root, "content/.changes/pending"))).filter((name) => name.endsWith(".json"))
  return Promise.all(files.map(async (name) => JSON.parse(await site.read(`content/.changes/pending/${name}`))))
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    const shot = async (page: Page, name: string) => {
      const shots = process.env.LEPORELLO_SHOTS
      for (const colorScheme of shots === undefined ? [] : (["light", "dark"] as const)) {
        await page.emulateMedia({ colorScheme, reducedMotion: "reduce" })
        await page.screenshot({ path: `${shots}/${name}-${width}-${colorScheme}.png`, animations: "disabled" })
      }
      expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), "horizontal overflow in px").toBeLessThanOrEqual(0)
    }

    test("a draft goes on without a Field that is gone, and shows what was typed there until the person dismisses it", async ({ page, site }) => {
      await logIn(page, site, KURS)
      await field(page, "Raum").fill("Hafenspeicher, zweiter Stock")
      await field(page, "Titel (Pflichtfeld)").fill("Kurs am Hafen")
      await expect(status(page)).toContainText("2 Änderungen")
      await expect(status(page).locator("small")).toHaveText(/^Gespeichert/)

      await update(page, site, { [RAUM]: "" })

      await expect(gone(page)).toContainText("Hafenspeicher, zweiter Stock")
      await expect(field(page, "Titel (Pflichtfeld)")).toHaveValue("Kurs am Hafen")
      await expect(status(page)).toContainText("Gespeichert: 1 Änderung")
      await shot(page, "entwurf-feld-weg")
      await field(page, "Untertitel").fill("Mit Blick aufs Wasser")
      await publish(page)
      expect(await live(site, "termine/brotbackkurs")).toMatchObject({ title: "Kurs am Hafen", untertitel: "Mit Blick aufs Wasser", raum: "Backstube" })
      expect(await pending(site)).toEqual([])

      await page.reload()
      await expect(gone(page), "Undecided, it is still there the next time.").toContainText("Hafenspeicher, zweiter Stock")
      await gone(page).getByRole("button", { name: "Brauche ich nicht mehr" }).click()
      await page.reload()
      await expect(field(page, "Titel (Pflichtfeld)")).toHaveValue("Kurs am Hafen")
      await expect(gone(page)).toHaveCount(0)
    })

    test("a scheduled change and a Proposal say which Field keeps them from going online", async ({ page, site }) => {
      await site.assistant("propose_change", { note: "Neuer Raum", changes: [{ op: "set", page: KURS, field: "raum", value: "Mühle" }] })
      await logIn(page, site, KURS)
      await field(page, "Raum").fill("Hafenspeicher")
      await field(page, "Titel (Pflichtfeld)").fill("Kurs am Hafen")
      await expect(status(page).locator("small")).toHaveText(/^Gespeichert/)
      await page.getByRole("button", { name: "Später veröffentlichen", exact: true }).click()
      await page.getByLabel("Online ab").fill("2099-12-20T08:00")
      await page.getByRole("region", { name: "Später veröffentlichen" }).getByRole("button", { name: "Später veröffentlichen", exact: true }).click()
      await expect(page.getByRole("region", { name: "Auf dieser Seite geplant" })).toBeVisible()

      await update(page, site, { [RAUM]: "" })
      await page.goto(`${site.url}/panel/#/geplant`)

      const list = page.getByRole("region", { name: "Geplante Änderungen" })
      await expect(list).toContainText("Soll am 20.12.2099, 08:00 Uhr online gehen. Das geht so nicht: „raum“ gibt es auf der Website nicht mehr.")
      await shot(page, "geplant-feld-weg")
      await list.getByRole("button", { name: "Zurück in den Entwurf" }).click()
      await expect(gone(page)).toContainText("Hafenspeicher")
      await publish(page)
      expect((await live(site, "termine/brotbackkurs")).title).toBe("Kurs am Hafen")

      await go(page, "Start")
      await page.getByRole("main").getByRole("link", { name: /Neuer Raum/ }).click()
      await expect(page.getByRole("region", { name: "Vorschlag", exact: true })).toContainText("„raum“ gibt es auf der Website nicht mehr. So kann der Vorschlag nicht online gehen")
      await shot(page, "vorschlag-feld-weg")
    })
  })
}

const TEXT_FIELD = "->marks('bold', 'link')->nodes('paragraph', 'heading')->headingLevels(2, 3)->embeds('hinweis')"
const TEXT = 2

for (const [name, instead] of [
  ["an Embed", TEXT_FIELD.replace("->embeds('hinweis')", "")],
  ["one of its Embeds", TEXT_FIELD.replace("->embeds('hinweis')", "->embeds('knopf')")],
  ["headings", TEXT_FIELD.replace("'paragraph', 'heading')->headingLevels(2, 3)", "'paragraph')")],
] as const) {
  test(`a text whose Field takes ${name} no more opens, and keeps nothing else from going online`, async ({ page, site }) => {
    await logIn(page, site, BACKSTUBE)
    await update(page, site, { [TEXT_FIELD]: instead })

    await field(page, "Titel (Pflichtfeld)").fill("Die Backstube")
    await expect(status(page)).toContainText("Gespeichert: 1 Änderung")
    await page.getByRole("button", { name: /^Abschnitt 3:/ }).first().click()
    const text = formular(page).getByRole("textbox", { name: "Text" })
    await expect(text).toContainText("Unser Brot")
    if (name !== "headings") await expect(text.locator(".embed")).toContainText("Montags backen wir nur Brot.")
    await publish(page)

    await text.getByText("Unser Brot").click()
    await page.keyboard.press("End")
    await page.keyboard.type(" vom Hafen")
    if (name === "headings") {
      // The Field says so once the text around it changes, and the toolbar offers the way out.
      await expect(formular(page).getByText("In diesem Text sind keine Überschriften erlaubt. Setz den Cursor hinein und wähl oben „Absatz“.")).toBeVisible()
      await formular(page).getByRole("combobox", { name: "Textart" }).selectOption("Absatz")
      await expect(formular(page).getByRole("combobox", { name: "Textart" })).toHaveCount(0)
    }
    await publish(page)
    const { title, inhalt } = await live(site, "backstube")
    expect(title).toBe("Die Backstube")
    expect(JSON.stringify(inhalt[TEXT].fields.text)).toContain("Montags backen wir nur Brot.")
    expect(JSON.stringify(inhalt[TEXT].fields.text)).toContain("Unser Brot vom Hafen")
  })
}

test("whatever the Content holds, the panel stays on the screen", async ({ page, site }) => {
  await logIn(page, site, BACKSTUBE)
  const odd: ReadonlyArray<unknown> = [
    { type: "doc", content: [{ type: "table", content: [{ type: "text", text: "Preise von früher" }] }] },
    { type: "doc", content: [{ type: "paragraph", content: [{ type: "text", text: "" }] }] },
    { type: "doc", content: [{ type: "paragraph", content: [{ type: "text", text: "Alt", marks: [{ type: "underline" }] }] }] },
    { type: "doc", content: [{ type: "embed", attrs: { id: 7, type: {}, fields: null } }] },
    { type: "doc", content: "nichts" },
    "nur Text",
    42,
    [[], null, {}],
  ]
  let value: unknown
  await page.route(`**/panel/api/pages/${BACKSTUBE}`, async (route) => {
    const response = await route.fetch()
    const body = await response.json()
    body.page.fields.inhalt[TEXT].fields.text = value
    body.page.fields.inhalt[1].fields = { titel: value, zeiten: value }
    await route.fulfill({ response, json: body })
  })
  for (const one of odd) {
    value = one
    await page.reload()
    const shown = JSON.stringify(one)
    await expect(page.getByRole("navigation", { name: "Bereiche" }), shown).toBeVisible()
    await expect(page.getByRole("button", { name: /^Abschnitt 1:/ }).first(), shown).toBeVisible()
    for (const section of [2, 3]) {
      const entry = page.getByRole("button", { name: new RegExp(`^Abschnitt ${section}:`) }).first()
      if ((await entry.count()) > 0) await entry.click()
      await expect(page.getByRole("navigation", { name: "Bereiche" }), shown).toBeVisible()
    }
    if (shown.includes("früher")) await expect(page.getByText("In diesem Text ist etwas, das sich hier nicht bearbeiten lässt.")).toBeVisible()
  }
})

test("a part of the panel that breaks leaves the rest standing, and another Page opens as ever", async ({ page, site }) => {
  await logIn(page, site, BACKSTUBE)
  // Nothing in the Content is known to break the panel, so the test breaks what the text editor needs of the browser.
  await page.getByRole("button", { name: /^Abschnitt 3:/ }).first().evaluate((entry: HTMLElement) => {
    const whole = window.MutationObserver
    window.MutationObserver = class {
      constructor() {
        throw new Error("broken")
      }
    } as unknown as typeof MutationObserver
    window.addEventListener("hashchange", () => (window.MutationObserver = whole))
    entry.click()
  })
  const message = page.getByRole("alert").filter({ hasText: "Das lässt sich gerade nicht anzeigen" })
  await expect(message).toBeVisible()
  await expect(message.getByRole("button", { name: "Neu laden" })).toBeVisible()

  await page.goto(`${site.url}/panel/#/seiten/${KURS}`)
  await expect(field(page, "Untertitel")).toBeVisible()
  await expect(message).toHaveCount(0)
})

test("a heading pasted into a text that still has an old one gets a level the Field takes", async ({ page, site }) => {
  await logIn(page, site, BACKSTUBE)
  await update(page, site, { [TEXT_FIELD]: TEXT_FIELD.replace("headingLevels(2, 3)", "headingLevels(3)") })
  await page.getByRole("button", { name: /^Abschnitt 3:/ }).first().click()
  const text = formular(page).getByRole("textbox", { name: "Text" })
  await expect(text.locator("h2")).toHaveText("Unser Brot")
  await text.getByText("Unser Brot").click()
  await formular(page).getByRole("combobox", { name: "Textart" }).selectOption("Absatz")
  await expect(text.locator("h2")).toHaveCount(0)
  await text.getByText("Sauerteig").click()
  await page.keyboard.press("End")
  await page.keyboard.press("Enter")
  await text.evaluate((element) => {
    const data = new DataTransfer()
    data.setData("text/html", "<h2>Vom Hafen</h2>")
    data.setData("text/plain", "Vom Hafen")
    element.dispatchEvent(new ClipboardEvent("paste", { clipboardData: data, bubbles: true, cancelable: true }))
  })
  await expect(text.locator("h3")).toHaveText("Vom Hafen")
  await publish(page)
  expect((await live(site, "backstube")).inhalt[TEXT].fields.text.content.at(-1)).toMatchObject({ type: "heading", attrs: { level: 3 } })
})

const LIST = "            Items::make('raum', 'Raum')->fields(Text::make('name', 'Name')),\n"
/** No text online at Raum, and one typed there that the server holds. */
const typeRoom = async (page: Page, site: Site) => {
  await logIn(page, site, KURS)
  await field(page, "Raum").fill("")
  await publish(page)
  await field(page, "Raum").fill("Hafenspeicher, zweiter Stock")
  await expect.poll(async () => JSON.stringify(await pending(site))).toContain("Hafenspeicher")
}

test("a text whose Field became a list is shown to copy", async ({ page, site }) => {
  await typeRoom(page, site)
  await update(page, site, { [RAUM]: LIST })

  await expect(gone(page)).toContainText("Hafenspeicher, zweiter Stock")
  await field(page, "Untertitel").fill("Mit Blick aufs Wasser")
  await publish(page)
  await page.reload()
  await expect(gone(page)).toContainText("Hafenspeicher, zweiter Stock")
  await gone(page).getByRole("button", { name: "Brauche ich nicht mehr" }).click()
  await expect(gone(page)).toHaveCount(0)
})

/** From the next load on the browser stores no more edits, as when it is full. What it has stays. */
const fill = (page: Page) =>
  page.addInitScript(() => {
    const set = Storage.prototype.setItem
    Storage.prototype.setItem = function (key: string, value: string) {
      if (key.startsWith("leporello.unsaved.")) throw new DOMException("The quota has been exceeded.", "QuotaExceededError")
      return set.call(this, key, value)
    }
  })

test("in a browser that keeps nothing, a text whose Field became a list holds up nothing around it", async ({ page, site }) => {
  await typeRoom(page, site)
  await fill(page)
  await update(page, site, { [RAUM]: LIST })

  await expect(gone(page)).toContainText("Hafenspeicher, zweiter Stock")
  await field(page, "Untertitel").fill("Mit Blick aufs Wasser")
  await expect.poll(async () => JSON.stringify(await pending(site))).toContain("Mit Blick aufs Wasser")
  expect(JSON.stringify(await pending(site))).toContain("Hafenspeicher")
  await gone(page).getByRole("button", { name: "Brauche ich nicht mehr" }).click()
  await expect(gone(page)).toHaveCount(0)
  await publish(page)
  expect(await live(site, "termine/brotbackkurs")).toMatchObject({ untertitel: "Mit Blick aufs Wasser" })
})

test("a full browser still gives back what the server lacks, and what was dismissed stays away", async ({ page, site }) => {
  await logIn(page, site, KURS)
  const saves = "**/panel/api/pages/*/change-set"
  await page.route(saves, (route) => (route.request().method() === "PUT" ? route.abort("failed") : route.fallback()))
  await field(page, "Raum").fill("Hafenspeicher, zweiter Stock")
  await field(page, "Untertitel").fill("Mit Blick aufs Wasser")
  await expect.poll(() => page.evaluate(() => JSON.stringify(localStorage))).toContain("Mit Blick aufs Wasser")
  await fill(page)
  await update(page, site, { [RAUM]: "" })

  await expect(gone(page)).toContainText("Hafenspeicher, zweiter Stock")
  await expect(field(page, "Untertitel")).toHaveValue("Mit Blick aufs Wasser")
  // As long as the browser has the only copy, the card stays.
  await gone(page).getByRole("button", { name: "Brauche ich nicht mehr" }).click()
  await expect(page.getByText("Der Hinweis bleibt noch stehen.")).toBeVisible()
  await expect(gone(page)).toBeVisible()
  await page.unroute(saves)
  await expect.poll(async () => JSON.stringify(await pending(site))).toContain("Mit Blick aufs Wasser")

  await page.reload()
  await expect(gone(page)).toContainText("Hafenspeicher, zweiter Stock")
  await gone(page).getByRole("button", { name: "Brauche ich nicht mehr" }).click()
  await expect(gone(page)).toHaveCount(0)
  await page.reload()
  await expect(field(page, "Untertitel")).toHaveValue("Mit Blick aufs Wasser")
  await expect(gone(page)).toHaveCount(0)
  expect(await page.evaluate(() => Object.keys(localStorage).filter((key) => key.startsWith("leporello.unsaved.")))).toEqual([])
})

test("in a browser that keeps nothing, what was typed stays on the server until the person dismisses it", async ({ page, site }) => {
  await logIn(page, site, KURS)
  await save(page, KURS, [
    { field: "raum", before: "Backstube", after: "Hafenspeicher, zweiter Stock" },
    { field: "title", before: "Brotbackkurs", after: "Kurs am Hafen" },
  ])
  await page.addInitScript(() => {
    const set = Storage.prototype.setItem
    Storage.prototype.setItem = function (key: string, value: string) {
      if (key.startsWith("leporello.unsaved.")) throw new DOMException("The quota has been exceeded.", "QuotaExceededError")
      return set.call(this, key, value)
    }
  })
  const held = async () => JSON.stringify(await pending(site))

  await update(page, site, { [RAUM]: "" })
  await expect(gone(page)).toContainText("Hafenspeicher, zweiter Stock")
  await field(page, "Untertitel").fill("Mit Blick aufs Wasser")
  await expect.poll(held).toContain("Mit Blick aufs Wasser")
  expect(await held()).toContain("Hafenspeicher")
  await expect(status(page).locator("small")).toHaveText(/^Gespeichert/)

  await page.reload()
  await expect(gone(page)).toContainText("Hafenspeicher, zweiter Stock")
  await expect(field(page, "Untertitel")).toHaveValue("Mit Blick aufs Wasser")
  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(page.getByText("Noch nicht veröffentlicht. Hier steht noch etwas aus einem Feld, das es so nicht mehr gibt.")).toBeVisible()
  expect((await live(site, "termine/brotbackkurs")).title).toBe("Brotbackkurs")

  // What the server doesn't take yet would be nowhere once the draft is read again, so the card waits for it.
  await field(page, "Plätze").fill("zwölf")
  await gone(page).getByRole("button", { name: "Brauche ich nicht mehr" }).click()
  await expect(page.getByText("Der Hinweis bleibt noch stehen. In einem Feld steht etwas, das sich nicht speichern lässt.")).toBeVisible()
  await expect(gone(page)).toContainText("Hafenspeicher, zweiter Stock")
  await expect(field(page, "Plätze")).toHaveValue("zwölf")
  await field(page, "Plätze").fill("14")

  await field(page, "Untertitel").fill("Mit Blick auf den Hafen")
  await gone(page).getByRole("button", { name: "Brauche ich nicht mehr" }).click()
  await expect(gone(page)).toHaveCount(0)
  await expect(field(page, "Untertitel")).toHaveValue("Mit Blick auf den Hafen")
  await publish(page)
  expect(await live(site, "termine/brotbackkurs")).toMatchObject({ title: "Kurs am Hafen", untertitel: "Mit Blick auf den Hafen", raum: "Backstube" })
  expect(await pending(site)).toEqual([])
})

test("a list goes on without a sub-field that is gone, in a draft and later", async ({ page, site }) => {
  await logIn(page, site, KURS)
  const before = (await live(site, "termine/brotbackkurs")).ablauf
  const after = [
    { id: ABLAUF[0], fields: { zeit: "10:00", schritt: "Sauerteig kneten" } },
    { id: ABLAUF[1], fields: { zeit: "13:00", schritt: "Brote formen" } },
  ]
  await save(page, KURS, [{ field: "ablauf", before, after }])

  await update(page, site, { ", Text::make('schritt', 'Schritt')->required()": "" })

  await expect(gone(page)).toContainText("Sauerteig kneten")
  await expect(gone(page), "Only what was typed since.").not.toContainText("Brote formen")
  await publish(page)
  expect((await live(site, "termine/brotbackkurs")).ablauf).toEqual([before[0], { id: ABLAUF[1], fields: { zeit: "13:00", schritt: "Brote formen" } }])

  await formular(page).getByRole("group", { name: "Ablauf" }).getByRole("textbox", { name: /Uhrzeit/ }).first().fill("09:30")
  await publish(page)
  expect((await live(site, "termine/brotbackkurs")).ablauf[0].fields.zeit).toBe("09:30")
})

test("a Page with a Section whose type is gone is edited and published as ever", async ({ page, site }) => {
  await logIn(page, site, BACKSTUBE)
  const added = { id: "se_01JFQZNEW00000000000000000", type: "hero", variant: "geteilt", tone: "dunkel", fields: { titel: "Kuchen vom Deich", bild: null } }
  await save(page, BACKSTUBE, [
    { field: `inhalt/${HERO}/titel`, before: "Brot vom Hafen", after: "Kuchen vom Hafen" },
    { field: `inhalt/${added.id}`, before: null, after: added },
  ])

  await update(page, site, { "allow('hero', 'oeffnungszeiten', 'text')": "allow('oeffnungszeiten', 'text')", "SectionType::make('hero'": "SectionType::make('banner'" })

  await expect(gone(page)).toContainText("Kuchen vom Hafen")
  await expect(gone(page)).toContainText("Kuchen vom Deich")
  await expect(status(page)).toHaveText("Online")
  await expect.poll(() => pending(site)).toEqual([])
  await field(page, "Titel (Pflichtfeld)").fill("Die Backstube")
  await page.getByRole("button", { name: /^Abschnitt 2:/ }).first().click()
  await field(page, "Überschrift").fill("Geöffnet")
  await expect(status(page)).toContainText("2 Änderungen")
  await publish(page)
  const fields = await live(site, "backstube")
  expect([fields.title, fields.inhalt[0].fields.titel, fields.inhalt[1].fields.titel]).toEqual(["Die Backstube", "Brot vom Hafen", "Geöffnet"])

  // The Section itself can go.
  await page.getByRole("button", { name: "Abschnitt 1 entfernen" }).click()
  await publish(page)
  expect((await live(site, "backstube")).inhalt).toHaveLength(2)
})

test("a photo's description is not lost when the Field that showed the photo is gone", async ({ page, site }) => {
  await logIn(page, site, KURS)
  const file = "md_01JFQB00000000000000000000"
  const { bild } = await live(site, "termine/brotbackkurs")
  const alt = JSON.parse(await site.read(`media/${file}/media.json`)).fields.alt
  await save(page, KURS, [
    { field: "raum", before: "Backstube", after: "Hafenspeicher" },
    { page: file, field: "alt", before: alt, after: "Der Laib im Hafenspeicher" },
  ])
  expect(bild).toBe(file)

  await update(page, site, { [RAUM]: "", "            Image::make('bild', 'Bild')->required(),\n            Link::make('anmeldung'": "            Link::make('anmeldung'" })

  await expect(gone(page)).toContainText("Hafenspeicher")
  await expect(gone(page).getByRole("group", { name: "Beschreibung des Bildes" })).toHaveCount(0)
  await field(page, "Untertitel").fill("Mit Blick aufs Wasser")
  await publish(page)
  // It was the draft of the photo all along: online with the Page that still holds the photo, or waiting at the photo.
  const online = JSON.parse(await site.read(`media/${file}/media.json`)).fields.alt
  const waits = await page.evaluate(async (id) => JSON.stringify((await (await fetch(`/panel/api/media/${id}`)).json()).changeSet), file)
  expect(`${online} ${waits}`).toContain("Der Laib im Hafenspeicher")
})

test("a new Page that was never online goes on without the Field", async ({ page, site }) => {
  await logIn(page, site, KONTAKT)
  const id = await page.evaluate(async (): Promise<string> => {
    const { csrf } = await (await fetch("/panel/api/session")).json()
    const body = JSON.stringify({ template: "termin", path: "termine/ostern", fields: { title: "Osterbacken", raum: "Hafenspeicher", start: "2027-03-27T10:00", bild: "md_01JFQB00000000000000000000" } })
    return (await (await fetch("/panel/api/pages", { method: "POST", headers: { "Content-Type": "application/json", "X-Leporello-Csrf": csrf }, body })).json()).id
  })

  await update(page, site, { [RAUM]: "" })
  await page.goto(`${site.url}/panel/#/seiten/${id}`)

  await expect(gone(page)).toContainText("Hafenspeicher")
  await publish(page)
  expect(await live(site, "termine/ostern")).not.toHaveProperty("raum")
})

test("a draft goes on without a language that is gone, on a Page and on a file", async ({ page, site }) => {
  await logIn(page, site, KURS)
  await save(page, KURS, [
    { field: "title", before: "Brotbackkurs", after: "Kurs am Hafen" },
    { field: "title", lang: "en", before: null, after: { value: "Course at the harbour" } },
  ])
  const file = "md_01JFQB00000000000000000000"
  const { fields, translations } = JSON.parse(await site.read(`media/${file}/media.json`))
  await save(page, file, [
    { field: "caption", before: fields.caption, after: "Frisch aus dem Ofen" },
    { field: "caption", lang: "en", before: translations?.en?.caption ?? null, after: { value: "Fresh from the oven" } },
  ])

  await update(page, site, { "->languages('de', 'en')": "->languages('de')" })

  await expect(gone(page)).toContainText("Course at the harbour")
  await publish(page)
  expect((await live(site, "termine/brotbackkurs")).title).toBe("Kurs am Hafen")

  await page.goto(`${site.url}/panel/#/medien/${file}`)
  await expect(gone(page)).toContainText("Fresh from the oven")
  await publish(page)
  expect(JSON.parse(await site.read(`media/${file}/media.json`)).fields.caption).toBe("Frisch aus dem Ofen")
})

test.describe("on the starter", () => {
  test.use({ fixture: "starter" })

  test("the Site Fields go on without one that is gone", async ({ page, site }) => {
    await logIn(page, site, "pg_0000000000000000000000S1TE")
    await field(page, "Telefon").fill("+49 40 123456")
    await field(page, "Adresse").fill("Am Deich 1")
    await expect(status(page).locator("small")).toHaveText(/^Gespeichert/)

    await update(page, site, { "        Tel::make('telefon', 'Telefon'),\n        Text::make('adresse'": "        Text::make('adresse'" })

    await expect(gone(page)).toContainText("+49 40 123456")
    await publish(page)
    expect((await live(site, "site")).adresse).toBe("Am Deich 1")
  })
})
