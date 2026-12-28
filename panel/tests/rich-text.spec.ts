import type { Locator, Page } from "@playwright/test"
import { chooseTarget, ARTIKEL, EMAIL, expect, KURS, openPage, PASSWORD, type Site, test } from "./site.ts"

// Rich text in the Formular: one TipTap editor per Field, limited to what the Field allows.

const open = async (page: Page, site: Site, title: string) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await openPage(page, title)
  return page.getByRole("region", { name: "Formular" })
}

const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const saved = (page: Page) => expect(status(page)).toContainText("Gespeichert")
const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
}

/** The `after` of a Field in the editing Change set. */
const after = (page: Page, id: string, field: string) =>
  page.evaluate(
    async ([id, field]) => {
      const response = await fetch(`/panel/api/pages/${id}`)
      const body: { changeSet: { changes: ReadonlyArray<{ field: string; after: unknown }> } | null } = await response.json()
      return body.changeSet?.changes.find((change) => change.field === field)?.after
    },
    [id, field] as const,
  )

const live = async (site: Site, path: string): Promise<Record<string, unknown>> => JSON.parse(await site.read(`content/${path}/page.json`)).fields

/** Pastes as the browser does from another program: HTML and its plain text on the clipboard. */
const paste = (editor: Locator, html: string, text: string) =>
  editor.evaluate(
    (element, [html, text]) => {
      const data = new DataTransfer()
      data.setData("text/html", html)
      data.setData("text/plain", text)
      element.dispatchEvent(new ClipboardEvent("paste", { clipboardData: data, bubbles: true, cancelable: true }))
    },
    [html, text] as const,
  )

const clear = async (page: Page, editor: Locator) => {
  await editor.click()
  await page.keyboard.press("ControlOrMeta+a")
  await page.keyboard.press("Delete")
}

const text = (value: string, ...marks: ReadonlyArray<object>) => (marks.length === 0 ? { type: "text", text: value } : { type: "text", marks, text: value })
const paragraph = (...content: ReadonlyArray<object>) => (content.length === 0 ? { type: "paragraph" } : { type: "paragraph", content })
const heading = (level: number, value: string) => ({ type: "heading", attrs: { level }, content: [text(value)] })

const EM = /^em_[0-9A-HJKMNP-TV-Z]{26}$/
const ulidTime = (id: string) => [...id.slice(3, 13)].reduce((ms, char) => ms * 32 + "0123456789ABCDEFGHJKMNPQRSTVWXYZ".indexOf(char), 0)

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("a rich text Field offers exactly its nodes, marks and heading levels, and a paste is reduced to them", async ({ page, site }) => {
      const formular = await open(page, site, "Brotbackkurs")
      const editor = formular.getByRole("textbox", { name: "Kurztext" })
      const toolbar = formular.getByRole("toolbar", { name: "Kurztext formatieren" })

      await expect(editor).toContainText("Brot wie früher")
      await expect(toolbar.getByRole("button")).toHaveText(["Fett", "Kursiv", "Link", "Liste"])
      await expect(toolbar.getByRole("combobox", { name: "Textart" }).getByRole("option")).toHaveText(["Absatz", "Zwischenüberschrift", "Kleinere Zwischenüberschrift"])

      await clear(page, editor)
      await paste(
        editor,
        '<h1>Großer Titel</h1><p><u>Unter</u> <s>durch</s> <code>x</code> <b>fett</b> <i>schräg</i> <a href="https://example.org/kurs" target="_blank" rel="noopener" class="ext" title="Kurs">Kurs</a></p><h5>Klein</h5><ol><li><p>eins</p></li></ol>',
        "Großer Titel\n\nUnter durch x fett schräg Kurs\n\nKlein\n\neins",
      )
      await editor.blur()
      await expect.poll(() => after(page, KURS, "teaser")).toEqual({
        type: "doc",
        content: [
          heading(2, "Großer Titel"),
          paragraph(
            text("Unter durch x "),
            text("fett", { type: "bold" }),
            text(" "),
            text("schräg", { type: "italic" }),
            text(" "),
            text("Kurs", { type: "link", attrs: { href: "https://example.org/kurs" } }),
          ),
          heading(3, "Klein"),
          { type: "bulletList", content: [{ type: "listItem", content: [paragraph(text("eins"))] }] },
        ],
      })
    })

    test("Shift+Enter starts a new line in the same paragraph, as a pasted line break does", async ({ page, site }) => {
      const formular = await open(page, site, "Brotbackkurs")
      const editor = formular.getByRole("textbox", { name: "Kurztext" })
      await clear(page, editor)
      await page.keyboard.type("Backstube Möwe")
      await page.keyboard.press("Shift+Enter")
      await page.keyboard.press("ControlOrMeta+b")
      await page.keyboard.type("Hafenstraße 12")
      await page.keyboard.press("Shift+Enter")
      await page.keyboard.type("Sylt")
      await page.keyboard.press("Enter")
      await paste(editor, "<p>Montag<br>geschlossen</p>", "Montag\ngeschlossen")
      await editor.blur()
      const stored = { type: "doc", content: [paragraph(text("Backstube Möwe\n"), text("Hafenstraße 12\nSylt", { type: "bold" })), paragraph(text("Montag\ngeschlossen"))] }
      await expect.poll(() => after(page, KURS, "teaser")).toEqual(stored)

      await publish(page)
      await page.reload()
      await expect(editor.locator("p").first().locator("br:not(.ProseMirror-trailingBreak)")).toHaveCount(2)
      await expect(status(page), "Opening the text again changes nothing.").toHaveText("Online")
      expect((await live(site, "termine/brotbackkurs")).teaser).toEqual(stored)
      expect(await site.check()).toEqual([])
    })

    test("a link is set through the picker and stores only its href, whatever is typed", async ({ page, site }) => {
      const formular = await open(page, site, "Neu in der Backstube")
      const editor = formular.getByRole("textbox", { name: "Text" })
      await clear(page, editor)
      await page.keyboard.type("Zum Kurs")
      await page.keyboard.press("ControlOrMeta+a")
      await formular.getByRole("toolbar", { name: "Text formatieren" }).getByRole("button", { name: "Link" }).click()

      const dialog = page.getByRole("dialog", { name: "Wohin führt der Link?" })
      const linked = (href: string) => ({ type: "doc", content: [paragraph(text("Zum Kurs", { type: "link", attrs: { href } }))] })
      await dialog.getByRole("button", { name: "Link setzen" }).click()
      await expect(dialog.getByRole("alert")).toContainText("Wähl aus, wohin der Link führen soll.")
      const address = dialog.getByRole("combobox", { name: "Wohin soll der Link führen?" })
      for (const typed of ["javascript:alert(1)", "ftp://example.org/", "nirgends"]) {
        await address.fill(typed)
        await expect(dialog.getByRole("option")).toHaveCount(0)
        await dialog.getByRole("button", { name: "Link setzen" }).click()
        await expect(dialog.getByRole("alert")).toContainText("Wähl aus, wohin der Link führen soll.")
      }
      // An address that was typed counts, also for whoever goes straight on.
      await address.fill("example.org/kurs")
      await dialog.getByRole("button", { name: "Link setzen" }).click()
      await expect(dialog).toBeHidden()
      await expect.poll(() => after(page, ARTIKEL, "text")).toEqual(linked("https://example.org/kurs"))

      // With the cursor in the link, the dialog edits it.
      await editor.getByRole("link", { name: "Zum Kurs" }).click()
      await page.keyboard.press("ControlOrMeta+k")
      await page.keyboard.press("Enter")
      await expect(address).toHaveValue("https://example.org/kurs")
      await page.keyboard.type("kurse@example.org")
      await page.keyboard.press("Enter")
      await expect(dialog.getByRole("button", { name: "Link setzen" })).toBeFocused()
      await page.keyboard.press("Enter")
      await expect(dialog).toBeHidden()
      await expect.poll(() => after(page, ARTIKEL, "text")).toEqual(linked("mailto:kurse@example.org"))

      await editor.getByRole("link", { name: "Zum Kurs" }).click()
      await page.keyboard.press("ControlOrMeta+k")
      await chooseTarget(dialog, "brotback", /^Brotbackkurs/)
      await dialog.getByRole("button", { name: "Link setzen" }).click()
      await expect(dialog).toBeHidden()
      await expect.poll(() => after(page, ARTIKEL, "text")).toEqual(linked(KURS))
    })

    test("with nothing marked, the word the cursor stands in or at is what gets the link", async ({ page, site }) => {
      const formular = await open(page, site, "Neu in der Backstube")
      const editor = formular.getByRole("textbox", { name: "Text" })
      await clear(page, editor)
      await page.keyboard.type("Zu den Möwen-Kursen gehen")
      const link = formular.getByRole("toolbar", { name: "Text formatieren" }).getByRole("button", { name: "Link" })
      const dialog = page.getByRole("dialog", { name: "Wohin führt der Link?" })
      const href = { type: "link", attrs: { href: KURS } }
      for (let i = 0; i < " gehen".length + 4; i++) await page.keyboard.press("ArrowLeft")
      await link.click()
      await expect(dialog.getByRole("button", { name: "Abbrechen" }), "One way out, not two.").toHaveCount(1)
      await chooseTarget(dialog, "brotback", /^Brotbackkurs/)
      await dialog.getByRole("button", { name: "Link setzen" }).click()
      await expect.poll(() => after(page, ARTIKEL, "text")).toEqual({ type: "doc", content: [paragraph(text("Zu den "), text("Möwen-Kursen", href), text(" gehen"))] })

      // Escape leaves the window with the search in it, and the cursor is back in the text.
      await editor.getByText("gehen").click()
      await page.keyboard.press("End")
      await link.click()
      await page.keyboard.press("Escape")
      await expect(dialog).toBeHidden()
      await expect(editor).toBeFocused()

      // Where no word is, the link brings its own.
      await page.keyboard.press("End")
      await page.keyboard.type(": ")
      await link.click()
      await chooseTarget(dialog, "brotback", /^Brotbackkurs/)
      await dialog.getByRole("button", { name: "Link setzen" }).click()
      await expect.poll(() => after(page, ARTIKEL, "text")).toEqual({ type: "doc", content: [paragraph(text("Zu den "), text("Möwen-Kursen", href), text(" gehen: "), text("Brotbackkurs", href))] })
    })

    test("what stands below a text moves once in several lines, not with each", async ({ page, site }) => {
      const formular = await open(page, site, "Neu in der Backstube")
      const editor = formular.getByRole("textbox", { name: "Text" })
      await clear(page, editor)
      const heights = new Set<number | undefined>()
      for (let i = 0; i < 10; i++) {
        await page.keyboard.type(`Zeile ${i}`)
        await page.keyboard.press("Shift+Enter")
        heights.add((await editor.boundingBox())?.height)
      }
      expect(heights.size).toBeLessThanOrEqual(3)
      expect(await editor.evaluate((box) => box.scrollHeight <= box.clientHeight)).toBe(true)
    })

    test("a table pasted from a spreadsheet keeps its cell texts apart", async ({ page, site }) => {
      const formular = await open(page, site, "Neu in der Backstube")
      const editor = formular.getByRole("textbox", { name: "Text" })
      await clear(page, editor)
      // What Google Sheets puts on the clipboard.
      await paste(
        editor,
        '<meta charset="utf-8"><google-sheets-html-origin><style type="text/css">td{border:1px solid #ccc}</style><table dir="ltr" border="1"><colgroup><col width="100"><col width="100"></colgroup><tbody><tr><td>Montag</td><td>8–18 Uhr</td></tr><tr><td>Dienstag</td><td></td></tr></tbody></table></google-sheets-html-origin>',
        "Montag\t8–18 Uhr\nDienstag\t",
      )
      await editor.blur()
      await expect.poll(() => after(page, ARTIKEL, "text")).toEqual({ type: "doc", content: [paragraph(text("Montag · 8–18 Uhr")), paragraph(text("Dienstag"))] })
    })

    test("an Embed without its picture says in German that one is missing, also while the library is open", async ({ page, site }) => {
      const formular = await open(page, site, "Neu in der Backstube")
      await formular.getByRole("textbox", { name: "Text" }).click()
      await page.keyboard.press("ControlOrMeta+End")
      await formular.getByRole("button", { name: "Einfügen" }).click()
      await formular.getByRole("menuitem", { name: "Bild" }).click()
      const dialog = page.getByRole("dialog", { name: "Bild" })
      await dialog.getByLabel("Alternativtext (Pflichtfeld)").fill("Ein frischer Laib")
      const bild = dialog.getByRole("group", { name: "Bild (Pflichtfeld)" })
      const library = page.getByRole("dialog", { name: "Aus den Fotos wählen" })
      await bild.getByRole("button", { name: "Aus den Fotos wählen" }).click()
      await expect(bild).toContainText("Bitte füll dieses Feld aus.")
      await page.keyboard.press("Escape")
      await expect(library).toBeHidden()
      await expect(dialog, "The window it was opened from stays.").toBeVisible()
      await expect(status(page).getByRole("button", { name: "„Bild“ fehlt noch", includeHidden: true })).toBeAttached()
      await bild.getByRole("button", { name: "Aus den Fotos wählen" }).click()
      await expect(page.getByText("is required")).toHaveCount(0)
      if (process.env.LEPORELLO_SHOTS !== undefined) await page.screenshot({ path: `${process.env.LEPORELLO_SHOTS}/bild-fehlt-${width}.png` })

      await bild.getByRole("radiogroup", { name: "Fotos" }).getByRole("radio", { name: "Ein Laib Brot" }).click()
      await expect(bild).not.toContainText("Bitte füll dieses Feld aus.")
    })

    test("an image Embed picks its image from the library, and the published page shows it", async ({ page, site }) => {
      const formular = await open(page, site, "Neu in der Backstube")
      const editor = formular.getByRole("textbox", { name: "Text" })
      await editor.click()
      await page.keyboard.press("ControlOrMeta+End")
      await formular.getByRole("button", { name: "Einfügen" }).click()
      await formular.getByRole("menuitem", { name: "Bild" }).click()

      const dialog = page.getByRole("dialog", { name: "Bild" })
      const bild = dialog.getByRole("group", { name: "Bild (Pflichtfeld)" })
      await bild.getByRole("button", { name: "Aus den Fotos wählen" }).click()
      await bild.getByRole("radiogroup", { name: "Fotos" }).getByRole("radio", { name: "Ein Laib Brot" }).click()
      await expect(bild).toContainText("Ein Laib Brot")
      await expect(dialog.getByRole("button", { name: /ntfernen$/ }), "One button takes the picture away.").toHaveText(["Aus dem Text entfernen"])
      await dialog.getByLabel("Alternativtext (Pflichtfeld)").fill("Ein frischer Laib")
      await dialog.getByRole("button", { name: "Fertig" }).click()
      await expect(dialog).toBeHidden()
      await expect(editor.getByRole("group", { name: "Bild" })).not.toContainText("Bitte ergänzen")
      await editor.blur()
      await saved(page)

      await publish(page)
      const doc = (await live(site, "aktuelles")).text
      expect(doc).toEqual({
        type: "doc",
        content: [
          paragraph(text("Ab Montag frisch.")),
          { type: "embed", attrs: { id: expect.stringMatching(EM), type: "bild", fields: { bild: "md_01JFQB00000000000000000000", alt: "Ein frischer Laib" } } },
        ],
      })
      const html = await (await fetch(`${site.url}/aktuelles/`)).text()
      expect(html).toContain(`<img src="/media/md_01JFQB00000000000000000000/06d0819da0373ed5.jpg" alt="Ein frischer Laib">`)
      expect(await site.check()).toEqual([])
    })

    test("the insert menu is worked with the keyboard alone, as the Kit's is", async ({ page, site }) => {
      const formular = await open(page, site, "Neu in der Backstube")
      const button = formular.getByRole("button", { name: "Einfügen" })
      await button.focus()
      await page.keyboard.press("Enter")
      const menu = formular.getByRole("menu", { name: "Einfügen" })
      const item = (name: string) => menu.getByRole("menuitem", { name })
      await expect(item("Hinweis")).toBeFocused()
      await page.keyboard.press("ArrowDown")
      await expect(item("Bild")).toBeFocused()
      await page.keyboard.press("ArrowUp")
      await page.keyboard.press("ArrowUp")
      await expect(item("Download")).toBeFocused()

      await page.keyboard.press("Escape")
      await expect(menu).toHaveCount(0)
      await expect(button).toBeFocused()

      await page.keyboard.press("Enter")
      await expect(item("Hinweis")).toBeFocused()
      await page.keyboard.press("Enter")
      await expect(page.getByRole("dialog", { name: "Hinweis" })).toBeVisible()
    })

    test("an inserted notice Embed is stored as an em_ node with a ULID, and the published page renders it", async ({ page, site }) => {
      const formular = await open(page, site, "Neu in der Backstube")
      const editor = formular.getByRole("textbox", { name: "Text" })
      await editor.click()
      await page.keyboard.press("ControlOrMeta+End")
      await formular.getByRole("button", { name: "Einfügen" }).click()
      await expect(formular.getByRole("menu", { name: "Einfügen" }).getByRole("menuitem")).toHaveText(["Hinweis", "Bild", "Knopf", "Download"])
      await formular.getByRole("menuitem", { name: "Hinweis" }).click()

      const dialog = page.getByRole("dialog", { name: "Hinweis" })
      const needed = dialog.getByLabel("Text (Pflichtfeld)")
      await expect(needed, "What someone is about to write is no mistake.").toHaveAccessibleDescription("")
      await needed.focus()
      await needed.blur()
      await expect(needed).toHaveAccessibleDescription("Bitte füll dieses Feld aus.")
      await dialog.getByLabel("Text (Pflichtfeld)").fill("Montags geschlossen")
      await dialog.getByRole("button", { name: "Fertig" }).click()
      await expect(dialog).toBeHidden()
      await expect(editor.getByRole("group", { name: "Hinweis" })).toContainText("Montags geschlossen")
      // The cursor waits right after the Embed, so typing goes on below it.
      await page.keyboard.type("Danach weiter.")
      await editor.blur()
      await saved(page)

      await publish(page)
      const doc = (await live(site, "aktuelles")).text
      expect(doc).toEqual({
        type: "doc",
        content: [
          paragraph(text("Ab Montag frisch.")),
          { type: "embed", attrs: { id: expect.stringMatching(EM), type: "hinweis", fields: { text: "Montags geschlossen", ziel: null } } },
          paragraph(text("Danach weiter.")),
        ],
      })
      const id = JSON.stringify(doc).match(/em_[0-9A-Z]{26}/)?.[0] ?? ""
      // A ULID starts with the milliseconds the browser minted it at.
      expect(Math.abs(ulidTime(id) - Date.now())).toBeLessThan(10 * 60_000)
      const html = await (await fetch(`${site.url}/aktuelles/`)).text()
      expect(html).toContain(`<p>Ab Montag frisch.</p><aside class="hinweis"><p data-field="text/${id}/text">Montags geschlossen</p></aside>\n<p>Danach weiter.</p>`)
      expect(await site.check()).toEqual([])
    })

    test("typed and formatted text is stored exactly as leporello richtext:from-markdown writes it", async ({ page, site }) => {
      const formular = await open(page, site, "Neu in der Backstube")
      const editor = formular.getByRole("textbox", { name: "Text" })
      const toolbar = formular.getByRole("toolbar", { name: "Text formatieren" })
      await clear(page, editor)

      await toolbar.getByRole("combobox", { name: "Textart" }).selectOption({ label: "Zwischenüberschrift" })
      await page.keyboard.type("Brot")
      await page.keyboard.press("Enter")
      await page.keyboard.type("Ab ")
      await page.keyboard.press("ControlOrMeta+b")
      await page.keyboard.type("frisch")
      await page.keyboard.press("ControlOrMeta+b")
      await page.keyboard.type(" und ")
      await page.keyboard.press("ControlOrMeta+i")
      await page.keyboard.type("warm")
      await page.keyboard.press("ControlOrMeta+i")
      await page.keyboard.type(", ")
      await toolbar.getByRole("button", { name: "Fett" }).click()
      await toolbar.getByRole("button", { name: "Kursiv" }).click()
      await page.keyboard.type("jeden Tag")
      await page.keyboard.press("ControlOrMeta+i")
      await page.keyboard.press("ControlOrMeta+b")
      await page.keyboard.type(".")
      await page.keyboard.press("ArrowLeft")
      for (let i = 0; i < "jeden Tag".length; i++) await page.keyboard.press("Shift+ArrowLeft")
      await toolbar.getByRole("button", { name: "Link" }).click()
      await page.keyboard.type("https://example.org/dinkel?sorte=1&gross=ja")
      await page.keyboard.press("Enter")
      await expect(page.getByRole("dialog").getByRole("button", { name: "Link setzen" })).toBeFocused()
      await page.keyboard.press("Enter")
      // The editor takes the focus back a frame after the dialog closes.
      await expect(editor).toBeFocused()
      await page.keyboard.press("End")
      await page.keyboard.press("Enter")
      await page.keyboard.press("Enter")
      await toolbar.getByRole("button", { name: "Nummeriert" }).click()
      await page.keyboard.type("Teig")
      await page.keyboard.press("Enter")
      await page.keyboard.type("Ofen")
      await editor.blur()
      await saved(page)
      await publish(page)

      const markdown = ["## Brot", "", "Ab **frisch** und *warm*, [***jeden Tag***](https://example.org/dinkel?sorte=1&gross=ja).", "", "<br>", "", "1. Teig", "2. Ofen", ""].join("\n")
      // Both sides as PHP wrote them; JSON.parse keeps the key order, so equal strings mean equal bytes.
      expect(JSON.stringify((await live(site, "aktuelles")).text)).toBe(await site.fromMarkdown(markdown))
    })
  })
}
