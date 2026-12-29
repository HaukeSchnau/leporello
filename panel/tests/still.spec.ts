import { execFile } from "node:child_process"
import { mkdir, readFile, rm } from "node:fs/promises"
import { join, resolve } from "node:path"
import { promisify } from "node:util"
import type { Locator, Page } from "@playwright/test"
import { EMAIL, expect, openPage, PASSWORD, type Site, test } from "./site.ts"
import { movedBy, settle, watch } from "./still.ts"

// What one is about to press doesn't move. Fills every kind of Field, opens every window, chooses, saves and
// publishes, and measures after each keystroke and press where everything lies that was on the screen before it.

const ALLES = "pg_01JFQ9A11ES000000000000000"
const BROT = "md_01JFQB00000000000000000000"
const PREISLISTE = "md_01JFQD00000000000000000000"
const LONG = "Ein Satz, der über den Rand seiner Zeile hinausgeht und deshalb noch eine zweite und eine dritte braucht, bis er zu Ende ist. "

/** A Template with every kind of Field, each with a help and a neighbour below it. */
const withEverything = async (site: Site) => {
  const schema = "releases/test/site/schema.php"
  await site.write(
    schema,
    (await site.read(schema))
      .replace("    ->embeds(\n", () => `    ->colours(blau: '#1e3a4c')->crops(\\Leporello\\Schema\\Crop::make('karte', 'Karte', 3, 2)->onPhones('Karte am Handy', 1, 1))
    ->embeds(
        Embed::make('galerie', 'Bildergalerie')->fields(Items::make('bilder', 'Fotos')->required()->fields(Image::make('bild', 'Bild')->required()->crops('karte')), Text::make('unterschrift', 'Bildunterschrift')),
`)
      .replace("    ->templates(\n", () => `    ->templates(
        Template::make('alles', 'Alles')->fields(
            $titel(),
            Text::make('zeile', 'Zeile')->help('Eine Zeile.'),
            Text::make('absatz', 'Absatz')->multiline()->maxLength(400),
            Email::make('mail', 'E-Mail')->required(),
            Tel::make('tel', 'Telefon'),
            Number::make('preis', 'Preis')->unit('€')->decimals(2)->help('Mit Komma.'),
            Date::make('beginn', 'Beginn')->required()->withTime(optional: true),
            Time::make('einlass', 'Einlass'),
            Select::make('art', 'Art')->options(kurs: 'Kurs', fest: 'Fest'),
            Select::make('tage', 'Tage')->options(mo: 'Montag', mi: 'Mittwoch')->multiple(),
            \\Leporello\\Schema\\Colour::make('farbe', 'Farbe')->options(blau: 'Blau')->free(),
            Toggle::make('voll', 'Ausgebucht'),
            Link::make('ziel', 'Führt zu')->help('Wohin der Klick führt.'),
            Link::make('netz', 'Website')->website(),
            \\Leporello\\Schema\\Pages::make('dazu', 'Gehört zu')->of('seite', 'termin'),
            RichText::make('text', 'Text')->marks('bold', 'italic', 'link')->nodes('paragraph', 'heading', 'bulletList')->headingLevels(2, 3)->embeds('hinweis', 'galerie'),
            Image::make('foto', 'Großes Foto')->crops('karte')->help('Steht oben.'),
            \\Leporello\\Schema\\File::make('blatt', 'Merkblatt'),
            Custom::make('gilt', 'Gilt')->of('zeitraum'),
            Items::make('zutaten', 'Zutaten')->fields(Text::make('zutat', 'Zutat')->required()),
            Items::make('leute', 'Leute')->entry('Person')->fields(Text::make('name', 'Name')->required(), Text::make('fach', 'Fach'), Tel::make('tel', 'Durchwahl'), Email::make('mail', 'Post'), Image::make('bild', 'Foto')->crops('karte')),
            Items::make('bilder', 'Bilder')->fields(Image::make('bild', 'Bild')->required()->crops('karte')),
            Text::make('schluss', 'Schluss'),
        ),
`),
  )
  await site.write("releases/test/site/templates/alles.php", `<h1><?= $page->title ?></h1><p><?= $page->zeile ?></p><p><?= $page->absatz ?></p><?= $page->text ?><?= $page->foto->img(crop: \\Site\\Crop::Karte) ?><?php foreach ($page->leute as $l): ?><p><?= $l->name ?></p><?= $l->bild->img(crop: \\Site\\Crop::Karte) ?><?php endforeach ?><?php foreach ($page->bilder as $b): ?><?= $b->bild->img(crop: \\Site\\Crop::Karte) ?><?php endforeach ?>`)
  await site.write("releases/test/site/embeds/galerie.php", `<?php foreach ($embed->bilder as $b): ?><?= $b->bild->img(crop: \\Site\\Crop::Karte) ?><?php endforeach ?>`)
  await promisify(execFile)(process.env.PHP ?? "php", [resolve(import.meta.dirname, "../../bin/leporello"), "build"], { cwd: site.root }).catch((error: { readonly stdout?: string }) => {
    throw new Error(error.stdout)
  })
  await mkdir(join(site.root, "content/alles"), { recursive: true })
  const person = (n: number, name: string) => ({ id: `it_01JFQ9PERS0N0000000000000${n}`, fields: { name } })
  await site.write("content/alles/page.json", `${JSON.stringify({ format: 2, id: ALLES, template: "alles", status: "listed", fields: { title: "Alles", mail: "a@example.org", beginn: "2027-03-01", leute: [person(1, "Ada"), person(2, "Ben")], bilder: [{ id: "it_01JFQ9B11D0000000000000001", fields: { bild: BROT } }] } }, null, 4)}\n`)
}

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
}

/**
 * What an act may move. Nothing, but for three: what lies below the hand, where a press makes room for what it was asked
 * for; what lies above the hand, where someone leaves a text that outgrew its box; and everything, where what was asked
 * for comes into view, or a list in a window closes that had it scrolled.
 */
type May = "nothing" | "below" | "above" | "all"

/** Uploads into the first box for files, until each has arrived and its line is gone, which is part of the act. */
const upload = async (within: Locator, files: string | ReadonlyArray<string>, arrived: Locator, count = 1) => {
  await within.locator("input[type=file]").first().setInputFiles(typeof files === "string" ? files : [...files])
  await expect(arrived).toHaveCount(count)
  await expect(within.getByRole("list", { name: "Hochladen" })).toHaveCount(0)
}

/** Measures act after act. What moved is told and the test goes on, so that one run tells everything there is to mend. */
const measuring = (page: Page) => {
  const act = async (name: string, on: Locator, how: (on: Locator) => Promise<unknown>, may: May = "nothing") => {
    await on.evaluate((element) => {
      const box = element.getBoundingClientRect()
      // On a phone a row of the bar goes with the page, and one scrolls up to it.
      if (element.closest(".bar") !== null) return void (box.top < 0 && scrollTo({ top: 0, behavior: "instant" }))
      if (box.top < 160 || box.bottom > innerHeight - 160) element.scrollIntoView({ block: "center" })
    })
    const moved = await movedBy(page, () => how(on))
    const wrong = moved.filter(({ below }) => may === "nothing" || may === (below ? "above" : "below")).map(({ what, by }) => `${what} by ${by.join(" / ")}`)
    expect.soft(wrong, name).toEqual([])
  }
  return {
    act,
    press: (name: string, on: Locator, may?: May) => act(`press ${name}`, on, (it) => it.click(), may),
    /** Presses into a box and writes at its end. `leaving` is what the press may move where a long text was left. */
    type: async (name: string, on: Locator, text: string, leaving: May = "nothing") => {
      await act(`go to ${name}`, on, (it) => it.click(), leaving)
      await act(`type in ${name}`, on, async () => {
        await page.keyboard.press("ControlOrMeta+End")
        // Word by word, since each letter is a round trip.
        for (const word of text.split(/(?<= )/)) await page.keyboard.insertText(word)
      })
    },
  }
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })
    test.beforeEach(async ({ page, site }) => {
      await watch(page)
      await withEverything(site)
      await logIn(page, site)
      await openPage(page, "Alles")
      await expect(page.locator("iframe").contentFrame().getByRole("heading", { level: 1 })).toHaveText("Alles")
      await settle(page)
    })

    test("what comes after a text stays in sight while one writes it, and the column says that it goes on", async ({ page }) => {
      test.skip(width === 390, "A phone has one column, which scrolls with the page.")
      const form = page.getByRole("region", { name: "Formular" })
      const text = form.getByRole("textbox", { name: "Text", exact: true })
      await text.evaluate((box) => box.closest(".fe")?.scrollIntoView({ block: "start" }))
      const next = form.getByRole("group", { name: "Großes Foto", exact: true }).getByText("Foto hochladen")
      await expect(next).toBeInViewport()
      await text.click()
      for (const sentence of [LONG, LONG, LONG, LONG, LONG]) await page.keyboard.insertText(sentence)
      await expect(next).toBeInViewport()
      const isLineShown = () =>
        text.evaluate((box) => {
          const line = getSelection()?.getRangeAt(0).getBoundingClientRect()
          return line !== undefined && line.bottom <= box.getBoundingClientRect().bottom && line.top >= box.getBoundingClientRect().top
        })
      await expect.poll(isLineShown).toBe(true)
      const shade = () => page.locator(".ws-card").evaluate((card) => Number(getComputedStyle(card, "::after").opacity))
      expect(await shade()).toBe(1)
      // The wheel over the column moves it, also from over a text.
      const box = await next.boundingBox()
      await page.mouse.move(box?.x ?? 0, box?.y ?? 0)
      await page.mouse.wheel(0, 20_000)
      await expect(form.getByLabel("Schluss")).toBeInViewport()
      await expect.poll(shade).toBe(0)
    })

    test("the page keeps the place of what a search found while its fonts and photos still come", async ({ page, site }) => {
      const words = "Nachzügler melden sich im Sekretariat."
      const paragraph = (text: string) => ({ type: "paragraph", content: [{ type: "text", text }] })
      const at = "content/alles/page.json"
      const record = JSON.parse(await site.read(at)) as { fields: Record<string, unknown> }
      record.fields.text = { type: "doc", content: [...Array.from({ length: 14 }, () => paragraph(LONG.repeat(2))), paragraph(words), ...Array.from({ length: 14 }, () => paragraph(LONG))] }
      await site.write(at, JSON.stringify(record))
      const template = "releases/test/site/templates/alles.php"
      // A photo from elsewhere, without its size, as a template may have one.
      await site.write(template, `<img src="/spaet.svg" alt="">${await site.read(template)}`)
      let come = () => {}
      const late = new Promise<void>((done) => (come = done))
      await page.route(/spaet\.svg|\.woff2/, async (route) => {
        if (route.request().frame() === page.mainFrame()) return route.continue()
        await late
        return route.request().url().endsWith(".svg") ? route.fulfill({ contentType: "image/svg+xml", body: '<svg xmlns="http://www.w3.org/2000/svg" width="300" height="240"/>' }) : route.continue()
      })
      await page.goto(`${site.url}/panel/#/`)
      await page.reload()
      await page.getByRole("navigation", { name: "Bereiche" }).waitFor()
      await page.keyboard.press("ControlOrMeta+k")
      await page.getByRole("dialog").getByRole("combobox").fill("Nachzügler")
      await page.getByRole("option").filter({ hasText: "Alles" }).first().click()
      const found = page.locator("iframe").contentFrame().getByText(words)
      await expect(found).toBeVisible()
      await expect(page.locator(".seite:not([data-loading])")).toBeVisible()
      // In the middle of the screen, where someone reads it, on a phone too.
      await found.evaluate((element) => {
        const frame = element.ownerDocument.defaultView?.frameElement
        window.parent.scrollBy(0, (frame?.getBoundingClientRect().top ?? 0) + element.getBoundingClientRect().top - 420)
      })
      // From the panel, since nothing runs in the frame itself.
      await page.evaluate((words) => {
        const frame = document.querySelector("iframe")
        const element = [...(frame?.contentDocument?.querySelectorAll("p") ?? [])].find((one) => one.textContent === words)
        const panel = window as Window & { tops?: Array<number> }
        const tops: Array<number> = (panel.tops = [])
        // An observer of sizes runs last in each frame, after whatever scrolls, so it reads what is painted then.
        const pulse = document.body.appendChild(document.createElement("i"))
        pulse.style.cssText = "position: fixed; display: block; height: 1px"
        new ResizeObserver(() => tops.push((frame?.getBoundingClientRect().top ?? 0) + (element?.getBoundingClientRect().top ?? Number.NaN))).observe(pulse)
        const beat = () => {
          pulse.style.width = pulse.style.width === "1px" ? "2px" : "1px"
          requestAnimationFrame(beat)
        }
        beat()
      }, words)
      const height = await found.evaluate((element) => element.ownerDocument.body.scrollHeight)
      // The person has come to rest there before anything arrives.
      const painted = () => page.evaluate(() => (window as Window & { tops?: Array<number> }).tops?.length ?? 0)
      await expect.poll(painted).toBeGreaterThan(5)
      const before = await painted()
      come()
      await expect.poll(() => found.evaluate((element) => element.ownerDocument.fonts.status === "loaded" && [...element.ownerDocument.images].every((image) => image.complete))).toBe(true)
      await expect.poll(() => found.evaluate((element) => element.ownerDocument.body.scrollHeight), "What came moved the page.").toBeGreaterThan(height + 100)
      await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(() => setTimeout(done)))))
      const tops = await page.evaluate(() => (window as Window & { tops?: Array<number> }).tops ?? [])
      expect(tops.length).toBeGreaterThan(before + 2)
      expect(Math.max(...tops) - Math.min(...tops)).toBeLessThan(1)
    })

    test("a window has the height its content needs, and what one writes in is in sight whole", async ({ page, site }) => {
      const at = "content/alles/page.json"
      const record = JSON.parse(await site.read(at)) as { fields: Record<string, unknown> }
      const photos = Array.from({ length: width === 390 ? 5 : 8 }, (_, n) => ({ id: `it_01JFQ9GA1ER1E000000000000${n}`, fields: { bild: BROT } }))
      record.fields.text = { type: "doc", content: [{ type: "embed", attrs: { id: "em_01JFQ9GA1ER1E0000000000000", type: "galerie", fields: { bilder: photos, unterschrift: null } } }] }
      await site.write(at, JSON.stringify(record))
      await page.reload()
      await page.getByRole("region", { name: "Formular" }).getByRole("group", { name: "Bildergalerie" }).getByRole("button", { name: "Bearbeiten" }).click()
      const window = page.getByRole("dialog", { name: "Bildergalerie" })
      const boxes = window.locator(".cap textarea")
      await expect(boxes).toHaveCount(photos.length)
      expect((await window.boundingBox())?.height).toBeGreaterThan(800)
      const shade = () => window.locator(".dlg-scroll").evaluate((content) => Number(getComputedStyle(content, "::after").opacity))
      expect(await shade()).toBe(1)

      // The wheel beside the window moves nothing behind it, nor at the window's own end.
      const before = await page.evaluate(() => scrollY)
      await page.mouse.move(3, 450)
      await page.mouse.wheel(0, 600)
      await page.mouse.move(width / 2, 450)
      await page.mouse.wheel(0, 5000)
      await page.mouse.wheel(0, 5000)
      await expect.poll(shade).toBe(0)
      expect(await page.evaluate(() => scrollY)).toBe(before)

      // Enter leads from photo to photo, each with its words in sight, and Shift+Enter back.
      await boxes.first().focus()
      for (let n = 1; n < photos.length; n++) {
        await page.keyboard.press("Enter")
        await expect(boxes.nth(n)).toBeFocused()
        await expect(window.locator(".tile").nth(n)).toBeInViewport({ ratio: 1 })
      }
      const isClear = await boxes.last().evaluate((box) => box.getBoundingClientRect().bottom <= (box.closest(".dlg-scroll")?.getBoundingClientRect().bottom ?? 0))
      expect(isClear).toBe(true)
      await page.keyboard.press("Shift+Enter")
      await expect(boxes.nth(photos.length - 2)).toBeFocused()
      await expect(boxes.nth(photos.length - 2), "No line comes into it.").not.toHaveValue(/\n/)
    })

    test("a new entry folds the one before and comes into sight whole, with room below", async ({ page }) => {
      const people = page.getByRole("region", { name: "Formular" }).getByRole("group", { name: "Leute", exact: true })
      await people.getByRole("button", { name: "Ada" }).click()
      await expect(people.getByRole("group", { name: "Person 1" }).getByLabel("Fach")).toBeVisible()
      await people.getByRole("button", { name: /^Person hinzufügen$/ }).click()
      const added = people.getByRole("group", { name: "Person 3" })
      const name = added.getByLabel("Name (Pflichtfeld)")
      await expect(name).toBeFocused()
      await expect(people.getByRole("button", { name: "Ada" })).toHaveAttribute("aria-expanded", "false")
      const free = await name.evaluate((box) => {
        const column = box.closest(".ws-card")
        const end = column !== null && getComputedStyle(column).position === "sticky" ? column.getBoundingClientRect().bottom : innerHeight
        const start = document.querySelector(".bar")?.getBoundingClientRect().bottom ?? 0
        const { top, bottom } = box.getBoundingClientRect()
        return { above: top - start, below: end - bottom }
      })
      expect(free.above).toBeGreaterThan(0)
      expect(free.below).toBeGreaterThan(90)
    })

    test("the large photo is first offered from those the Page shows, with one press", async ({ page, site }) => {
      const photo = page.getByRole("region", { name: "Formular" }).getByRole("group", { name: "Großes Foto", exact: true })
      const own = photo.getByRole("group", { name: "Von dieser Seite" })
      await expect(own.getByRole("button")).toHaveCount(1)
      await measuring(page).press("one of them", own.getByRole("button"), "below")
      await expect(own.getByRole("button")).toHaveAttribute("aria-pressed", "true")
      await expect(photo.getByRole("button", { name: "Entfernen" })).toBeVisible()
      await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("Gespeichert")
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("online")
      expect((JSON.parse(await site.read("content/alles/page.json")) as { fields: { foto: string } }).fields.foto).toBe(BROT)
    })

    test("the toolbar of a text on the page hides no other words, and what one is on has no black frame", async ({ page, site }) => {
      test.skip(width === 390, "A phone has the toolbar under the bar.")
      const at = "content/alles/page.json"
      const record = JSON.parse(await site.read(at)) as { fields: Record<string, unknown> }
      Object.assign(record.fields, { leute: null, bilder: null, absatz: LONG, text: { type: "doc", content: [{ type: "paragraph", content: [{ type: "text", text: "Kommt einfach vorbei." }] }] } })
      await site.write(at, JSON.stringify(record))
      await page.reload()
      const canvas = page.locator("iframe").contentFrame()
      const before = canvas.getByText(LONG.trim())
      await page.getByRole("region", { name: "Formular" }).getByLabel("Absatz", { exact: true }).click()
      await expect(canvas.locator("[data-current]")).toHaveText(LONG.trim())
      await expect(canvas.locator("[data-current]")).toHaveCSS("outline-style", "none")
      await expect(canvas.locator("[data-current]")).not.toHaveCSS("box-shadow", "none")

      await canvas.getByText("Kommt einfach vorbei.").click()
      const bar = page.locator(".canvas-bar")
      await expect(bar).toBeInViewport({ ratio: 1 })
      const tools = await bar.evaluate((element) => element.getBoundingClientRect().toJSON() as DOMRect)
      const hidden = await before.evaluate((element, tools) => {
        const range = element.ownerDocument.createRange()
        range.selectNodeContents(element)
        const { left, top } = element.ownerDocument.defaultView?.frameElement?.getBoundingClientRect() ?? { left: 0, top: 0 }
        return [...range.getClientRects()].filter((line) => left + line.left < tools.right && left + line.right > tools.left && top + line.top < tools.bottom && top + line.bottom > tools.top).length
      }, tools)
      expect(hidden).toBe(0)
    })

    test("words, numbers and choices", async ({ page }) => {
      const form = page.getByRole("region", { name: "Formular" })
      const field = (label: string) => form.getByLabel(label, { exact: true })
      const { act, press, type } = measuring(page)
      await type("a title", field("Titel (Pflichtfeld)"), " zum Frühlingsanfang mit Brot und Musik")
      await type("a line", field("Zeile"), LONG)
      await type("a paragraph", field("Absatz"), LONG + LONG, "above")
      await act("empty what is required", field("E-Mail (Pflichtfeld)"), (it) => it.fill(""), "above")
      await press("the next Field after a mistake", field("Telefon"))
      await type("what is required", field("E-Mail (Pflichtfeld)"), "neu@example.org")
      await type("a phone number", field("Telefon"), "04298 1234")
      await type("a number with a mistake", field("Preis"), "12,345")
      await press("the next Field after a wrong number", field("Einlass"))
      await act("mend a number", field("Preis"), (it) => it.fill("12,30"))
      await act("say a time", field("Einlass"), (it) => it.fill("18:00"))
      await act("a time for a date", field("Uhrzeit für „Beginn“"), (it) => it.fill("14:30"))
      await act("choose one of two", field("Art"), (it) => it.selectOption({ label: "Fest" }))
      await press("one of several", form.getByRole("checkbox", { name: "Mittwoch" }))
      await press("a colour", form.getByRole("radio", { name: "Blau" }))
      await press("a switch", form.getByRole("switch", { name: "Ausgebucht" }))
      await type("a website", field("Website"), "www.example.org")
    })

    test("links, texts and their windows", async ({ page }) => {
      const form = page.getByRole("region", { name: "Formular" })
      const { act, press, type } = measuring(page)
      const target = form.getByRole("group", { name: "Führt zu", exact: true }).first()
      await press("choose a target", target.getByRole("button", { name: "Ziel wählen" }), "all")
      const search = form.getByRole("combobox", { name: "Wohin soll der Link führen?" })
      await type("the search for a target", search, "Brot")
      await act("search for nothing there is", search, (it) => it.fill("xyzxyz"))
      await press("the photos", form.getByRole("group", { name: "Zeigen" }).getByRole("button", { name: "Fotos" }))
      await press("the Pages", form.getByRole("group", { name: "Zeigen" }).getByRole("button", { name: "Seiten" }))
      await act("search again", search, (it) => it.fill("Kontakt"))
      await press("a hit", form.getByRole("option", { name: /Kontakt/ }).first(), "below")

      const text = form.getByRole("textbox", { name: "Text", exact: true })
      await type("a text", text, "Am Montag kamen alle. ")
      await type("a long text", text, LONG.repeat(4))
      await press("bold", form.getByRole("button", { name: "Fett" }))
      await press("a heading", form.getByRole("combobox", { name: "Textart" }))
      await press("a link in the text", form.getByRole("button", { name: "Link", exact: true }))
      const window = page.getByRole("dialog")
      const inWindow = window.getByRole("combobox", { name: "Wohin soll der Link führen?" })
      await type("the search in the window", inWindow, "Brot")
      await act("nothing found in the window", inWindow, (it) => it.fill("xyzxyz"))
      await press("another website in the window", window.getByRole("button", { name: "Andere Website" }))
      await act("an address in the window", inWindow, (it) => it.fill("www.example.org"))
      await press("the Pages in the window", window.getByRole("button", { name: "Seiten" }))
      await act("a Page in the window", inWindow, (it) => it.fill("Backstube"))
      await press("a hit in the window", window.getByRole("option").first())
      await press("another target in the window", window.getByRole("button", { name: "Anderes Ziel wählen" }))
      await act("a Page once more", inWindow, (it) => it.fill("Kontakt"))
      await press("a hit once more", window.getByRole("option").first())
      await press("set the link", window.getByRole("button", { name: "Link setzen" }))
      await press("insert", form.getByRole("button", { name: "Einfügen" }))
      await press("a note", form.getByRole("menuitem", { name: "Hinweis" }))
      await type("a note's text", window.getByLabel("Text (Pflichtfeld)"), LONG)
      await press("a note's target", window.getByRole("button", { name: "Ziel wählen" }), "all")
      await act("a note's search", inWindow, (it) => it.fill("Kontakt"))
      await press("a note's hit", window.getByRole("option").first(), "all")
      await press("the note is done", window.getByRole("button", { name: "Fertig" }))
    })

    test("photos, lists and going online", async ({ page, site }) => {
      const form = page.getByRole("region", { name: "Formular" })
      const { act, press, type } = measuring(page)
      const [lauf, chor] = [await site.photo("Lauf.jpg", 900, 300), await site.photo("Chor.jpg", 600, 900)]
      const photo = form.getByRole("group", { name: "Großes Foto", exact: true })
      await act("upload a photo", photo.locator("label:has(input[type=file])"), () => upload(photo, lauf, photo.getByLabel("Beschreibung")), "below")
      await press("a spot of the photo", photo.getByRole("button", { name: /^Was immer/ }))
      await press("the whole photo", photo.getByRole("button", { name: "Ganzes Foto zeigen" }))
      await press("a spot again", photo.getByRole("button", { name: /^Was immer/ }))
      await press("back to the middle", photo.getByRole("button", { name: "Zurück zur Mitte" }))
      await type("a photo's description", photo.getByLabel("Beschreibung"), LONG)
      await press("the library", photo.getByRole("button", { name: "Aus den Fotos wählen" }))
      const window = page.getByRole("dialog")
      await type("the search for a photo", window.getByRole("searchbox"), "Brot")
      await press("a photo", window.getByRole("radio").first())
      await press("take the photo out", photo.getByRole("button", { name: "Entfernen" }), "below")

      const lines = form.getByRole("group", { name: "Zutaten" })
      await type("a line of a list", lines.getByRole("textbox").first(), "Mehl")
      await act("the next line", lines.getByRole("textbox").first(), (it) => it.press("Enter"), "below")
      await type("that line", lines.getByRole("textbox").last(), LONG)

      const people = form.getByRole("group", { name: "Leute", exact: true })
      await press("open an entry", people.getByRole("button", { name: "Ada" }), "all")
      await press("add a person", people.getByRole("button", { name: /^Person hinzufügen$/ }), "all")
      const added = people.getByRole("group", { name: "Person 3" })
      await type("the name", added.getByLabel("Name (Pflichtfeld)"), "Ines Wolter")
      await type("the subject", added.getByLabel("Fach"), "Biologie")
      await act("upload a portrait", added.locator("label:has(input[type=file])"), () => upload(added, chor, added.getByLabel("Beschreibung")), "below")
      await act("empty the name", added.getByLabel("Name (Pflichtfeld)"), (it) => it.fill(""))
      await press("the subject after it", added.getByLabel("Fach"))
      await act("the name again", added.getByLabel("Name (Pflichtfeld)"), (it) => it.fill("Ines"))
      await press("take the person out", added.getByRole("button", { name: /^Person 3 entfernen/ }), "below")

      const gallery = form.getByRole("group", { name: "Bilder", exact: true })
      await type("a caption in the grid", gallery.getByRole("textbox").first(), ` ${LONG}`)
      const text = form.getByRole("textbox", { name: "Text", exact: true })
      await type("a text", text, "Hier.")
      await press("insert", form.getByRole("button", { name: "Einfügen" }))
      await press("a gallery", form.getByRole("menuitem", { name: "Bildergalerie" }))
      await act("photos for the gallery", window.locator("label:has(input[type=file])").first(), () => upload(window, [lauf, chor], window.locator(".cap"), 2), "below")
      await type("the first caption", window.getByRole("textbox").first(), LONG)
      // It stands beside the first, so what lies below both makes the room.
      await type("the second caption", window.getByRole("textbox").nth(1), "Der Chor", "all")
      await press("the gallery is done", window.getByRole("button", { name: "Fertig" }))

      const bar = page.getByRole("banner")
      await press("Veröffentlichen", bar.getByRole("button", { name: "Veröffentlichen", exact: true }))
      await type("something after it", form.getByLabel("Schluss"), "Ende")
      await press("a step back", bar.getByRole("button", { name: "Schritt zurück" }))
      await type("something again", form.getByLabel("Schluss"), "Ende")
      // On a phone the bar's row of names goes with the page, so one scrolls up to it first.
      await page.evaluate(() => scrollTo({ top: 0, behavior: "instant" }))
      await press("drop the draft", bar.getByRole("button", { name: /verwerfen$/ }))
      await press("don't drop it", page.getByRole("dialog").getByRole("button", { name: "Abbrechen" }))
      await press("plan it", bar.getByRole("button", { name: /^Später/ }), "below")
    })
    test("settings, the other windows and the screens around the Page", async ({ page, site }) => {
      const form = page.getByRole("region", { name: "Formular" })
      const { act, press, type } = measuring(page)
      await press("the settings", form.getByRole("tab", { name: "Einstellungen" }), "below")
      const address = form.getByLabel("Adresse", { exact: true })
      await act("another address", address, (it) => it.fill("alles-neu"))
      await act("one that is taken", address, (it) => it.fill("kontakt"))
      await act("leave it", address, (it) => it.blur())
      await act("a free one again", address, (it) => it.fill("alles"))
      await press("who sees it", form.getByRole("radio").nth(1))
      await press("everyone sees it", form.getByRole("radio").first())
      await press("the Page's own Fields", form.getByRole("tab", { name: "Alles" }), "below")

      await page.keyboard.press("ControlOrMeta+k")
      const search = page.getByRole("dialog").getByRole("combobox")
      await type("the search", search, "Brot")
      await act("nothing found", search, (it) => it.fill("xyzxyz"))
      await page.keyboard.press("Escape")

      await page.goto(`${site.url}/panel/#/seiten/neu`)
      const title = page.getByLabel("Titel")
      await expect(title).toBeVisible()
      await settle(page)
      await type("a new Page's title", title, "Hoffest zum Frühlingsanfang mit Brot, Butterkuchen und Musik im Hof")
      await press("another Template", page.getByRole("radio", { name: "Artikel" }))
    })
    test("a document's new version, asked about and offered at a link", async ({ page, site }) => {
      const id = "pg_01JFQ9B1ATT000000000000000"
      await mkdir(join(site.root, "content/blatt"), { recursive: true })
      await site.write("content/blatt/page.json", `${JSON.stringify({ format: 2, id, template: "alles", status: "listed", fields: { title: "Blatt", mail: "a@example.org", beginn: "2027-03-01", ziel: PREISLISTE } }, null, 4)}\n`)
      await rm(join(site.root, "storage/state/media-uses.json"), { force: true })
      const { act } = measuring(page)

      const answer = Promise.withResolvers<void>()
      await page.route((url) => url.pathname === "/panel/api/media", async (route) => {
        await answer.promise
        await route.continue()
      })
      // The library is read once, so a new visit asks for it again.
      await page.goto(`${site.url}/panel/#/seiten/${id}`)
      await page.reload()
      const link = page.getByRole("region", { name: "Formular" }).getByRole("group", { name: "Führt zu" }).first()
      await expect(link).toBeVisible()
      // All else is there after the reload and lies where it will, and only the library is on its way.
      await page.waitForFunction(() => window.stillness.flying() === 1 && document.fonts.status === "loaded" && !window.stillness.gliding())
      await act("the library arrives", link, async () => {
        answer.resolve()
        await expect(page.getByLabel("Neue Fassung für Preisliste")).toBeAttached()
      })

      await page.goto(`${site.url}/panel/#/dokumente`)
      const documents = page.getByRole("region", { name: "Dokumente", exact: true })
      await expect(documents.getByRole("listitem")).toHaveCount(1)
      await settle(page)
      const question = page.getByRole("dialog", { name: "Ist das die neue Fassung von „Preisliste“?" })
      await act("a likely new version", documents, async () => {
        await documents.getByLabel("Dokumente hochladen").setInputFiles({ name: "Preisliste_2027.pdf", mimeType: "application/pdf", buffer: await readFile(resolve(import.meta.dirname, "../../tests/fixtures/media/flyer.pdf")) })
        await expect(question).toBeVisible()
        await page.keyboard.press("Escape")
        await expect(question).toHaveCount(0)
      })
    })
  })
}
