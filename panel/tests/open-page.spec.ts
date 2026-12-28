import type { Page } from "@playwright/test"
import { EMAIL, expect, go, KURS, openPage, PASSWORD, places, type Site, test } from "./site.ts"

// The open Page never makes a person search: a new one is a sheet to write on, its settings stay in sight, a click on
// a value leads into its input, and the page beside the form shows what someone works on.

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}
const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const canvas = (page: Page) => page.frameLocator('iframe[title="Vorschau der Seite"]')
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const outline = (page: Page) => page.getByRole("navigation", { name: "Abschnitte" })
const tab = (page: Page, name: string) => card(page).getByRole("tab", { name, exact: true })
const input = (page: Page, name: string) => card(page).getByRole("textbox", { name, exact: true })
const text = (page: Page) => card(page).getByRole("textbox", { name: /^Text/ })

/** Starts a new Page at `route` with this title. */
const begin = async (page: Page, site: Site, route: string, title: string) => {
  await page.goto(`${site.url}/panel/#/${route}`)
  await page.getByLabel("Titel", { exact: true }).fill(title)
  await page.keyboard.press("Enter")
  await expect(page).toHaveURL(/#\/seiten\/pg_/)
}

test.describe("on the starter Site", () => {
  test.use({ fixture: "starter" })

  for (const width of [1440, 390]) {
    test(`a new Page is a sheet to write on, at ${width} px`, async ({ page, site }) => {
      await page.setViewportSize({ width, height: 900 })
      await logIn(page, site)
      await begin(page, site, "seiten/neu", "Austausch mit Frankreich")

      await expect(text(page)).toBeFocused()
      await expect(text(page)).toBeInViewport()
      const end = async (part: ReturnType<Page["locator"]>) => part.boundingBox().then((box) => (box?.y ?? 0) + (box?.height ?? 0))
      const between = async () => (await end(canvas(page).locator("footer"))) - (await end(page.locator(".bar")))
      if (width < 900) await expect.poll(between, "The card starts under the bar, with nothing of the page above it.").toBeLessThan(16)
      await page.keyboard.type("Im März fahren wir nach Frankreich.")
      await expect(canvas(page).locator("main")).toContainText("Im März fahren wir nach Frankreich.")
      await expect(status(page)).toContainText("Gespeichert")
      // On a phone the card stands under its Section, which has only now come onto the page.
      await expect(text(page)).toBeFocused()
      await expect(text(page)).toBeInViewport({ ratio: 1 })

      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      const { fields } = JSON.parse(await site.read("content/austausch-mit-frankreich/page.json"))
      expect(fields.inhalt.map((section: { readonly type: string }) => section.type)).toEqual(["text"])
    })
  }

  test("the Section nobody wrote in is no mistake and does not go online", async ({ page, site }) => {
    await logIn(page, site)
    await begin(page, site, "neu/neuigkeit", "Heute geschlossen")
    await expect(text(page)).toBeFocused()
    await input(page, "Titel (Pflichtfeld)").or(tab(page, "Neuigkeit")).first().click()
    await expect(card(page).getByRole("alert")).toHaveCount(0)
    await expect(page.getByRole("button", { name: "Schritt zurück" })).toBeDisabled()

    // The empty sheet beside the form is one to write on too.
    await canvas(page).locator("main").click({ position: { x: 20, y: 5 } })
    await expect(text(page)).toBeFocused()

    await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
    await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
    expect(JSON.parse(await site.read("content/aktuelles/heute-geschlossen/page.json")).fields.inhalt).toBeNull()
  })

  test("the cursor on a new event is first in the day it needs", async ({ page, site }) => {
    await logIn(page, site)
    await begin(page, site, "neu/termin", "Backabend")
    await expect(card(page).getByLabel("Beginn (Pflichtfeld)")).toBeFocused()
    await expect(outline(page).getByRole("button", { name: "Abschnitt 1: Text" })).toBeVisible()
  })

  test("the Site Fields open where the page shows them, and what is typed there comes into sight", async ({ page, site }) => {
    const file = "releases/test/site/layout.php"
    const layout = await site.read(file)
    await site.write(file, layout.replace("<main>", '<main><div style="height: 3000px"></div>').replace('<?= $site->name ?></a>', "Start</a>"))
    await logIn(page, site)
    await go(page, "Name und Kontakt")
    const place = canvas(page).locator("footer address")
    await expect(place).toBeInViewport()

    await input(page, "Adresse").focus()
    await page.evaluate(() => window.scrollTo(0, 0))
    await expect(place).not.toBeInViewport()
    await page.keyboard.type("Haus 2, ")
    await expect(place).toBeInViewport()
    await expect(place).toContainText("Haus 2")
  })

  test("the outline's way to add a Section stays in sight, and the page has one after its last Section", async ({ page, site }) => {
    await page.setViewportSize({ width: 1440, height: 480 })
    await logIn(page, site)
    await openPage(page, "Startseite")
    const names = outline(page).getByRole("button", { name: /^Abschnitt \d+:/ })
    const add = outline(page).getByRole("button", { name: "Abschnitt hinzufügen" })
    await expect(add).toBeInViewport({ ratio: 1 })
    await expect(names.last()).not.toBeInViewport()

    const count = await names.count()
    const end = page.getByRole("group", { name: "Abschnitte auf der Seite" }).getByRole("button", { name: "Abschnitt hinzufügen" })
    await end.scrollIntoViewIfNeeded()
    const below = async () => ((await end.boundingBox())?.y ?? 0) - (await canvas(page).locator("[data-section]").last().boundingBox().then((box) => (box?.y ?? 0) + (box?.height ?? 0)))
    expect(await below(), "It lies on no Section.").toBeGreaterThanOrEqual(0)
    await end.click()
    await page.getByRole("menuitem", { name: /^Text/ }).click()
    await expect(names).toHaveCount(count + 1)
    await expect(text(page), "Whoever adds a text writes it.").toBeFocused()
  })
})

// Values as a template prints them, far enough down for the page to scroll.
const TERMIN = `<?php /** @var \\Site\\TerminPage $page */ ?>
<h1><?= $page->title ?></h1>
<p class="wann"><?= $page->start?->format('d.m.Y') ?></p>
<p class="einlass">Einlass: <?= $page->einlass ?></p>
<p class="plaetze"><?= $page->plaetze ?></p>
<p class="kategorie"><?= $page->kategorie?->label() ?></p>
<ul class="ablauf" style="display: flex; gap: 40px"><?php foreach ($page->ablauf as $punkt): ?><li style="padding: 30px"><?= $punkt->schritt ?></li><?php endforeach ?></ul>
<div style="height: 2400px"></div>
<p class="raum"><?= $page->raum ?></p>
`
const openKurs = async (page: Page, site: Site) => {
  await site.write("releases/test/site/templates/termin.php", TERMIN)
  await logIn(page, site)
  await page.goto(`${site.url}/panel/#/seiten/${KURS}`)
  await expect(canvas(page).getByRole("heading", { level: 1 })).toHaveText("Brotbackkurs")
  await expect(input(page, "Titel (Pflichtfeld)")).toBeVisible()
}

test("both tabs stay when a Section is chosen, and every Page opens at what it is about", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Über die Backstube")
  await outline(page).getByRole("button", { name: /^Abschnitt 2:/ }).click()
  await expect(card(page).getByRole("heading", { name: "Öffnungszeiten" })).toBeVisible()
  await expect(tab(page, "Seite mit Abschnitten")).toHaveAttribute("aria-selected", "true")

  await tab(page, "Einstellungen").click()
  await expect(card(page).getByLabel("Adresse", { exact: true })).toBeVisible()
  await outline(page).getByRole("button", { name: /^Abschnitt 1:/ }).click()
  await expect(card(page).getByRole("heading", { name: "Titelbild" })).toBeVisible()
  await tab(page, "Seite mit Abschnitten").click()
  await expect(input(page, "Titel (Pflichtfeld)")).toBeVisible()

  await tab(page, "Einstellungen").click()
  await page.goto(`${site.url}/panel/#/seiten/${KURS}`)
  await expect(tab(page, "Termin")).toHaveAttribute("aria-selected", "true")
  await expect(input(page, "Titel (Pflichtfeld)")).toBeVisible()
})

test("a click on a date, a time, a number or a choice puts the cursor into its input, and the page stays where it is", async ({ page, site }) => {
  await openKurs(page, site)
  for (const [place, name] of [["wann", "Beginn (Pflichtfeld)"], ["einlass", "Einlass"], ["kategorie", "Kategorie"], ["plaetze", "Plätze"]] as const) {
    const before = await page.evaluate(() => window.scrollY)
    await canvas(page).locator(`.${place}`).click({ position: { x: 4, y: 8 } })
    await expect(card(page).getByLabel(name, { exact: true })).toBeFocused()
    await expect(card(page).getByLabel(name, { exact: true })).toBeInViewport()
    expect(await page.evaluate(() => window.scrollY)).toBe(before)
  }
  // A number is there to be written over.
  await page.keyboard.type("25")
  await expect(card(page).getByLabel("Plätze", { exact: true })).toHaveValue("25")
  await expect(canvas(page).locator(".plaetze")).toHaveText("25")
})

test("a discarded draft is gone from the page as the message says so, and the page shows the place", async ({ page, site }) => {
  await openKurs(page, site)
  const place = canvas(page).locator(".raum")
  const raum = input(page, "Raum")
  const before = await raum.inputValue()
  await raum.fill("Großer Saal")
  await expect(place).toBeInViewport()
  await expect(place).toHaveText("Großer Saal")
  await expect(status(page)).toContainText("Gespeichert: 1 Änderung")

  await page.evaluate(() => window.scrollTo(0, 0))
  await page.getByRole("button", { name: "Änderung verwerfen" }).click()
  await page.getByRole("dialog").getByRole("button", { name: "Verwerfen", exact: true }).click()
  await expect(page.getByText("Deine Änderungen sind verworfen.")).toBeVisible()
  expect(await place.textContent()).toBe(before)
  await expect(place).toBeInViewport()
})

test("an entry says on its card what the page waits for, and the button for the next one stands under the last", async ({ page, site }) => {
  await openKurs(page, site)
  await canvas(page).locator(".ablauf li").first().click()
  const add = page.getByRole("button", { name: "+ Eintrag zu „Ablauf“" })
  const [last, button] = [await canvas(page).locator(".ablauf li").last().boundingBox(), await add.boundingBox()]
  expect(button?.x ?? 0).toBeGreaterThanOrEqual(Math.floor(last?.x ?? 0))
  expect(button?.y ?? 0).toBeGreaterThanOrEqual((last?.y ?? 0) + (last?.height ?? 0))

  await add.click()
  const entry = card(page).getByRole("group", { name: "Eintrag 3" })
  await expect(entry).toContainText("Auf der Seite zu sehen, sobald „Uhrzeit“ und „Schritt“ ausgefüllt sind.")
  await entry.getByLabel("Schritt (Pflichtfeld)").fill("Brote backen")
  await expect(entry).toContainText("Auf der Seite zu sehen, sobald „Uhrzeit“ ausgefüllt ist.")
  await entry.getByLabel("Uhrzeit (Pflichtfeld)").fill("14:00")
  await expect(entry.getByText("Auf der Seite zu sehen")).toBeHidden()
  await expect(canvas(page).locator(".ablauf li")).toHaveCount(3)
})

test("the toolbar never lies on the line someone clicked", async ({ page, site }) => {
  await site.write("releases/test/site/templates/artikel.php", `<?php /** @var \\Site\\ArtikelPage $page */ ?>\n<h1><?= $page->title ?></h1>\n<div><?= $page->text ?></div>\n<div style="height: 1500px"></div>\n`)
  const article = "content/aktuelles/page.json"
  const content = JSON.parse(await site.read(article))
  content.fields.text.content = Array.from({ length: 30 }, (_, at) => ({ type: "paragraph", content: [{ type: "text", text: `Zeile ${at + 1} von vielen.` }] }))
  await site.write(article, JSON.stringify(content))
  await logIn(page, site)
  await openPage(page, "Neu in der Backstube")
  const line = canvas(page).getByText("Zeile 9 von vielen.")
  await expect(line).toBeVisible()
  // The line stands right under the bar.
  await line.evaluate((element) => {
    const frame = element.ownerDocument.defaultView?.frameElement
    const bar = window.parent.document.querySelector(".bar")?.getBoundingClientRect().bottom ?? 0
    window.parent.scrollBy(0, (frame?.getBoundingClientRect().top ?? 0) + element.getBoundingClientRect().top - bar - 4)
  })
  await line.click()

  const tools = page.locator(".canvas-bar")
  await expect(tools).toBeInViewport({ ratio: 1 })
  const apart = async () => {
    const [bar, clicked] = [await tools.boundingBox(), await line.boundingBox()]
    return bar !== null && clicked !== null && (bar.y >= clicked.y + clicked.height || bar.y + bar.height <= clicked.y)
  }
  expect(await apart()).toBe(true)
  await page.keyboard.type("X")
  await expect(line.or(canvas(page).getByText(/^Zeile.*X/))).toBeVisible()
})

test("the view of a phone stays on the next Page until someone leaves it", async ({ page, site }) => {
  await openKurs(page, site)
  const inner = () => page.locator("iframe").evaluate((frame) => (frame as HTMLIFrameElement).contentWindow?.innerWidth)
  await page.getByRole("button", { name: "Am Handy" }).click()
  await expect.poll(inner).toBe(390)
  await openPage(page, "Über die Backstube")
  await expect(canvas(page).locator("[data-section]").first()).toBeVisible()
  await expect(page.getByRole("button", { name: "Am Handy" })).toHaveAttribute("aria-pressed", "true")
  await expect.poll(inner).toBe(390)
  await page.getByRole("button", { name: "Am Handy" }).click()
  await expect.poll(async () => (await inner()) ?? 0).toBeGreaterThan(500)
})
