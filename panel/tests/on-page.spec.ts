import type { Page } from "@playwright/test"
import { ARTIKEL, EMAIL, expect, KURS, PASSWORD, type Site, test } from "./site.ts"

// Auf der Seite: texts are edited on the page canvas, in the element that shows them. The canvas, the
// outline rail and the fields card share one selection, one undo history and one count.

const BACKSTUBE = "pg_01JFQ9ABSCHN1TTE0000000000"
const HERO = "inhalt/se_01JFQA0HER0000000000000000"
const ZEITEN = "inhalt/se_01JFQA0ZTS0000000000000000"
const TEXT = "inhalt/se_01JFQA0TXT0000000000000000"
const HINWEIS = `${TEXT}/text/em_01JFQA0H1NWE1S000000000000/text`

const open = async (page: Page, site: Site, title: string, id: string) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(page.getByRole("navigation", { name: "Bereiche" })).toBeVisible()
  await page.goto(`${site.url}/panel/#/seiten/${id}`)
  await expect(canvas(page).getByRole("heading", { name: title })).toBeVisible()
}

const canvas = (page: Page) => page.frameLocator('iframe[title="Vorschau der Seite"]')
/** The element on the page that shows a Field and nothing else. */
const shows = (page: Page, path: string) => canvas(page).locator(`[data-leporello-field="${path}"]`)
const edited = (page: Page) => canvas(page).locator("[contenteditable]:not([contenteditable=false])")
const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const input = (page: Page, name: string) => card(page).getByRole("textbox", { name, exact: true })
const entry = (page: Page, position: number) => page.getByRole("navigation", { name: "Abschnitte" }).getByRole("button", { name: new RegExp(`^Abschnitt ${position}:`) })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const saved = (page: Page) => expect(status(page)).toContainText("Gespeichert")
const tools = (page: Page) => page.locator(".canvas-tools, .bar-tools:not(:empty)")

/** What the server's editing Change set holds, by Field. */
const draft = (page: Page, id: string) =>
  page.evaluate(async (id) => {
    const body: { changeSet: { changes: ReadonlyArray<{ field: string; after: unknown }> } | null } = await (await fetch(`/panel/api/pages/${id}`)).json()
    return Object.fromEntries((body.changeSet?.changes ?? []).map((change) => [change.field, change.after]))
  }, id)

/** Whether the frame still holds the document it held at the last call. */
const sameDocument = (page: Page) =>
  page.locator('iframe[title="Vorschau der Seite"]').evaluate((frame: HTMLIFrameElement & { seen?: Document | null }) => {
    const same = frame.seen === undefined || frame.seen === frame.contentDocument
    frame.seen = frame.contentDocument
    return same
  })

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: width === 390 ? 844 : 900 } })

    test("a click on a text edits it in place, and the card and the rail select the same Field and Section", async ({ page, site }) => {
      await open(page, site, "Brot vom Hafen", BACKSTUBE)

      await shows(page, `${HERO}/titel`).click({ position: { x: 2, y: 12 } })

      await expect(edited(page)).toHaveCount(1)
      await expect(edited(page)).toHaveAttribute("data-leporello-field", `${HERO}/titel`)
      await expect(edited(page)).toBeFocused()
      await expect(entry(page, 1)).toHaveAttribute("aria-current", "true")
      await expect(card(page)).toContainText("Abschnitt 1 von 3")
      await expect(card(page).locator(".fe[data-selected]")).toHaveCount(1)
      await expect(card(page).locator(".fe[data-selected]")).toContainText("Überschrift")

      // The caret is where the click was: at the start.
      await page.keyboard.type("Frisches ")
      await expect(shows(page, `${HERO}/titel`)).toHaveText("Frisches Brot vom Hafen")
      expect(await input(page, "Überschrift (Pflichtfeld)").inputValue(), "The card shows it at once.").toBe("Frisches Brot vom Hafen")
      await expect(status(page)).toContainText("1 Änderung, nicht veröffentlicht")

      // Another text: the Field of a list's item, in another Section.
      await shows(page, `${ZEITEN}/zeiten/it_01JFQA0Z1T0000000000000000/tage`).click()
      await expect(entry(page, 2)).toHaveAttribute("aria-current", "true")
      await expect(edited(page)).toHaveText("Mo–Fr")
      await expect(card(page).locator(".fe[data-selected]")).toContainText("Tage")
      await saved(page)
      expect(await draft(page, BACKSTUBE)).toEqual({ [`${HERO}/titel`]: "Frisches Brot vom Hafen" })
    })

    test("the caret and the focus stay while autosaves bring new renders of the page", async ({ page, site }) => {
      // The Page names its title a second time, which only a new render brings up to date.
      const file = "releases/test/site/templates/abschnitte.php"
      await site.write(file, `${await site.read(file)}<p class="hier">Du bist hier: <?= $page->title ?></p>\n`)
      await open(page, site, "Über die Backstube", BACKSTUBE)
      await sameDocument(page)
      await canvas(page).locator("h1").click({ position: { x: 2, y: 12 } })

      await page.keyboard.type("Alles ")
      await expect(canvas(page).locator(".hier")).toHaveText("Du bist hier: Alles Über die Backstube")
      await page.keyboard.type("Neue ")
      await expect(canvas(page).locator(".hier")).toHaveText("Du bist hier: Alles Neue Über die Backstube")
      await page.keyboard.type("hier: ")

      await expect(canvas(page).locator("h1")).toHaveText("Alles Neue hier: Über die Backstube")
      await expect(edited(page)).toBeFocused()
      expect(await sameDocument(page), "The frame never loaded again.").toBe(true)
    })

    test("a canvas edit and a card edit share one undo history", async ({ page, site }) => {
      await open(page, site, "Brot vom Hafen", BACKSTUBE)
      await entry(page, 1).click()
      const titel = input(page, "Überschrift (Pflichtfeld)")
      await titel.fill("Aus der Karte")
      await expect(shows(page, `${HERO}/titel`)).toHaveText("Aus der Karte")

      await shows(page, `${HERO}/titel`).click()
      await page.keyboard.press("ControlOrMeta+a")
      await page.keyboard.type("Von der Seite")
      await expect(titel).toHaveValue("Von der Seite")

      await page.keyboard.press("ControlOrMeta+z")
      await expect(shows(page, `${HERO}/titel`)).toHaveText("Aus der Karte")
      await expect(titel).toHaveValue("Aus der Karte")
      await page.keyboard.press("ControlOrMeta+Shift+z")
      await expect(titel).toHaveValue("Von der Seite")
      await expect(shows(page, `${HERO}/titel`)).toHaveText("Von der Seite")

      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(shows(page, `${HERO}/titel`)).toHaveText("Brot vom Hafen")
      await expect(titel).toHaveValue("Brot vom Hafen")
      await expect(status(page)).toContainText("Alles ist veröffentlicht")
      await expect(page.getByRole("button", { name: "Schritt zurück" })).toBeDisabled()
    })

    test("rich text on the page offers only the Field's nodes and marks", async ({ page, site }) => {
      await open(page, site, "Unser Brot", BACKSTUBE)

      await canvas(page).getByText("Sauerteig").click()

      await expect(edited(page)).toHaveAttribute("data-leporello-field", `${TEXT}/text`)
      await expect(entry(page, 3)).toHaveAttribute("aria-current", "true")
      const bar = tools(page).getByRole("toolbar", { name: "Text formatieren" })
      await expect(bar.getByRole("button")).toHaveText(["Fett", "Link", "Einfügen"])
      await expect(bar.getByRole("combobox", { name: "Textart" }).getByRole("option")).toHaveText(["Absatz", "Überschrift 2", "Überschrift 3"])
      await expect(bar.getByRole("button", { name: "Fett" })).toHaveAttribute("aria-pressed", "true")
      // The Embed stays as the Site renders it, between the text.
      await expect(edited(page).locator("aside.hinweis")).toHaveText("Montags backen wir nur Brot.")

      await page.keyboard.press("End")
      await bar.getByRole("button", { name: "Fett" }).click()
      await page.keyboard.press("ControlOrMeta+i")
      await page.keyboard.type(" und Zeit")
      await page.keyboard.press("Enter")
      await edited(page).evaluate((element) => {
        const data = new DataTransfer()
        data.setData("text/html", "<h1>Groß</h1><ul><li><i>Punkt</i></li></ul><img src=x>")
        data.setData("text/plain", "Groß Punkt")
        element.dispatchEvent(new ClipboardEvent("paste", { clipboardData: data, bubbles: true, cancelable: true }))
      })
      await saved(page)

      const text = (value: string, ...marks: ReadonlyArray<object>) => (marks.length === 0 ? { type: "text", text: value } : { type: "text", marks, text: value })
      await expect.poll(async () => (await draft(page, BACKSTUBE))[`${TEXT}/text`]).toMatchObject({
        content: [
          { type: "heading", attrs: { level: 2 } },
          { type: "embed", attrs: { type: "hinweis" } },
          { type: "paragraph", content: [text("Mit "), text("Sauerteig", { type: "bold" }), text(" und Zeit")] },
          { type: "heading", attrs: { level: 2 }, content: [text("Groß")] },
          { type: "paragraph", content: [text("Punkt")] },
        ],
      })
      await expect(card(page).locator(".rt-body")).toContainText("Mit Sauerteig und Zeit")

      // An Embed's own text is a Field of its own, edited in its place.
      await shows(page, HINWEIS).click()
      await expect(edited(page)).toHaveText("Montags backen wir nur Brot.")
      await expect(tools(page)).toHaveCount(0)
      await expect(card(page).locator(".fe[data-selected]")).toContainText("Text (Pflichtfeld)")
      await page.keyboard.press("End")
      await page.keyboard.type(" Ehrlich.")
      await expect(canvas(page).locator("aside.hinweis")).toHaveText("Montags backen wir nur Brot. Ehrlich.")
      await expect(canvas(page).getByText("Mit Sauerteig und Zeit")).toBeVisible()
      await expect.poll(async () => JSON.stringify((await draft(page, BACKSTUBE))[`${TEXT}/text`])).toContain("nur Brot. Ehrlich.")
    })

    test("markup that no Field owns can't be edited", async ({ page, site }) => {
      await open(page, site, "Brot vom Hafen", BACKSTUBE)
      const before = await canvas(page).locator("body").innerText()

      // The template's word for an empty time, the menu's text, and the layout's footer.
      for (const [text, section] of [["geschlossen", 2], ["Termine", null], ["Backstube Möwe", null]] as const) {
        await canvas(page).getByText(text, { exact: true }).click()
        await page.keyboard.type("xyz")
        await expect(edited(page)).toHaveCount(0)
        if (section !== null) await expect(entry(page, section)).toHaveAttribute("aria-current", "true")
      }

      expect(await canvas(page).locator("body").innerText()).toBe(before)
      await expect(status(page)).toContainText("Alles ist veröffentlicht")
    })
  })
}

test("Enter breaks the line only in a text of several lines, and Escape ends the edit", async ({ page, site }) => {
  await open(page, site, "Brotbackkurs", KURS)
  await shows(page, "untertitel").click()
  await page.keyboard.press("ControlOrMeta+End")
  await page.keyboard.press("Enter")
  await page.keyboard.type("Zweimal")
  await page.keyboard.press("Enter")
  await page.keyboard.press("Enter")
  await page.keyboard.type("im Jahr")
  await expect(input(page, "Untertitel")).toHaveValue("Sauerteig von Grund auf\nmit Anna aus der Backstube\nZweimal\n\nim Jahr")
  await page.keyboard.press("Escape")
  await expect(edited(page)).toHaveCount(0)

  await canvas(page).locator("h1").click()
  await page.keyboard.press("End")
  await page.keyboard.type(" 2")
  await page.keyboard.press("Enter")
  await expect(edited(page)).toHaveCount(0)
  await saved(page)
  expect(await draft(page, KURS)).toMatchObject({ title: "Brotbackkurs 2", untertitel: "Sauerteig von Grund auf\nmit Anna aus der Backstube\nZweimal\n\nim Jahr" })

  // Beside the template's own words, only the value is the Field's. A time is picked in the card.
  await shows(page, "telefon").click()
  await expect(edited(page)).toHaveText("+49 4298 123456")
  await shows(page, "einlass").click()
  await expect(edited(page)).toHaveCount(0)
  await expect(card(page).locator(".fe[data-selected]")).toContainText("Einlass")
})

test.describe("on a phone", () => {
  test.use({ viewport: { width: 390, height: 844 } })

  test("a text stays under the finger while the card moves to its Section", async ({ page, site }) => {
    await open(page, site, "Brot vom Hafen", BACKSTUBE)
    const top = async (path: string) => Math.round((await shows(page, path).boundingBox())?.y ?? Number.NaN)
    await shows(page, `${HERO}/titel`).click()
    // Each has the card somewhere else: under the third Section, under the second, and above the page.
    for (const path of [`${TEXT}/text`, `${ZEITEN}/titel`, "title", `${ZEITEN}/titel`]) {
      await shows(page, path).evaluate((element) => {
        const frame = element.ownerDocument.defaultView?.frameElement
        window.scrollTo(0, 0)
        element.ownerDocument.defaultView?.parent.scrollTo(0, (frame?.getBoundingClientRect().top ?? 0) + (element.ownerDocument.defaultView?.parent.scrollY ?? 0) + element.getBoundingClientRect().top - 300)
      })
      const before = await top(path)
      await shows(page, path).click({ position: { x: 4, y: 6 } })
      await expect(edited(page)).toHaveAttribute("data-leporello-field", path)
      await expect(card(page)).toBeVisible()
      await expect.poll(async () => Math.abs((await top(path)) - before), path).toBeLessThanOrEqual(2)
    }
  })
})

test("a question in a <summary> takes spaces and opens its answer", async ({ page, site }) => {
  const file = "releases/test/site/sections/oeffnungszeiten.php"
  await site.write(file, `<details><summary><?= $section->titel ?></summary>Antwort</details>${await site.read(file)}`)
  await open(page, site, "Brot vom Hafen", BACKSTUBE)
  const summary = canvas(page).locator("summary")
  await summary.click()
  await page.keyboard.press("End")
  await page.keyboard.type(" im Mai")
  await expect(summary).toHaveText("Öffnungszeiten im Mai")
  await expect(input(page, "Überschrift")).toHaveValue("Öffnungszeiten im Mai")
  await expect(canvas(page).getByText("Antwort")).toBeVisible()
})

test("a click on an image selects its Field in the card", async ({ page, site }) => {
  await open(page, site, "Brot vom Hafen", BACKSTUBE)
  await canvas(page).locator("picture img").click()
  await expect(card(page).locator(".fe[data-selected]")).toContainText("Bild hochladen")
  await expect(edited(page)).toHaveCount(0)
})

test("an emptied text stays open while the page is rendered without it, and undo brings it back", async ({ page, site }) => {
  const file = "releases/test/site/sections/oeffnungszeiten.php"
  await site.write(file, (await site.read(file)).replace(/<h2.*<\/h2>/, '<?php if ($section->titel->raw() !== ""): ?>$&<?php endif ?>'))
  await open(page, site, "Brot vom Hafen", BACKSTUBE)
  const titel = shows(page, `${ZEITEN}/titel`)
  await titel.click()
  await page.keyboard.press("ControlOrMeta+a")
  const rendered = page.waitForResponse((response) => response.url().endsWith("/preview"))
  await page.keyboard.press("Delete")
  await rendered
  await saved(page)
  await expect(titel).toBeFocused()
  expect((await draft(page, BACKSTUBE))[`${ZEITEN}/titel`]).toBeNull()
  await page.keyboard.type("Offen")
  await expect(titel).toHaveText("Offen")

  await page.keyboard.press("ControlOrMeta+z")
  await expect(titel).toHaveText("Öffnungszeiten")
  await page.keyboard.press("ControlOrMeta+a")
  await page.keyboard.press("Delete")
  await page.keyboard.press("Escape")
  await expect(titel, "The template leaves out an empty heading.").toHaveCount(0)
})

test("focusing a Field in the card marks it on the page", async ({ page, site }) => {
  await open(page, site, "Brot vom Hafen", BACKSTUBE)
  await entry(page, 2).click()
  await card(page).getByRole("textbox", { name: "Tage (Pflichtfeld)", exact: true }).first().focus()
  await expect(canvas(page).locator("[data-current]")).toHaveText("Mo–Fr")
  await expect(edited(page)).toHaveCount(0)
})

test("an Embed inserted on the page is edited in its dialog and shows as the Site renders it", async ({ page, site }) => {
  await open(page, site, "Neu in der Backstube", ARTIKEL)
  await canvas(page).getByText("Ab Montag frisch.").click()
  await page.keyboard.press("End")
  await tools(page).getByRole("button", { name: "Einfügen" }).click()
  await tools(page).getByRole("menuitem", { name: "Hinweis" }).click()
  const dialog = page.getByRole("dialog", { name: "Hinweis" })
  await dialog.getByRole("textbox", { name: "Text (Pflichtfeld)" }).fill("Montags zu")
  await dialog.getByRole("button", { name: "Fertig" }).click()

  await expect(edited(page).locator("aside.hinweis")).toHaveText("Montags zu")
  await expect(card(page).locator(".rt-body .embed")).toContainText("Montags zu")
})

test("no script of the Site runs on the canvas, and the canvas never leaves the preview", async ({ page, site }) => {
  const file = "releases/test/site/layout.php"
  const evil = "try { parent.document.documentElement.dataset.ran = '1' } catch {}"
  await site.write(
    file,
    (await site.read(file)).replace(
      "<main>",
      `<main><script>${evil}</script><img src="/x" onerror="${evil}"><svg onload="${evil}"></svg><a href="javascript:${evil}">Los</a><meta http-equiv="refresh" content="0;url=/kontakt/">`,
    ),
  )
  await open(page, site, "Brot vom Hafen", BACKSTUBE)
  await canvas(page).getByRole("link", { name: "Los" }).click()
  await shows(page, `${HERO}/titel`).click()
  await page.keyboard.press("End")
  await page.keyboard.type("!")
  // The render after the autosave brings the same markup into the open document.
  await page.waitForResponse((response) => response.url().endsWith("/preview"))
  await saved(page)

  await expect(edited(page)).toHaveText("Brot vom Hafen!")
  await expect(page.locator("html")).not.toHaveAttribute("data-ran")
  await expect(page.locator('iframe[title="Vorschau der Seite"]')).toHaveAttribute("sandbox", "allow-same-origin")

  // Even with scripts allowed, as WebKit needs it, the previews' policy and the panel's hold.
  const reached = await page.evaluate(async () => {
    const open = (path: string) =>
      new Promise<string>((done) => {
        const frame = document.createElement("iframe")
        frame.setAttribute("sandbox", "allow-same-origin allow-scripts")
        frame.src = path
        document.body.append(frame)
        setTimeout(() => {
          let at = "blocked"
          try {
            at = frame.contentDocument?.querySelector("main") === null || frame.contentDocument === null ? "blocked" : "shown"
          } catch {}
          frame.remove()
          done(at)
        }, 1500)
      })
    return Promise.all([open("/kontakt/"), open("/panel/api/pages/pg_01JFQ9ABSCHN1TTE0000000000/preview")])
  })
  expect(reached[0]).toBe("blocked")
  await expect(page.locator("html")).not.toHaveAttribute("data-ran")
})
