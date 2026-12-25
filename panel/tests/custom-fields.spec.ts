import { mkdir, writeFile } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test, unfold } from "./site.ts"

// Custom Field types in the Formular: a form built from the type's value shape, and the editor
// module a Site ships for its type, which the prebuilt panel loads from the live release.

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
}

const open = async (page: Page, title: string) => {
  await unfold(page)
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: title }).click()
  return page.getByRole("region", { name: "Formular" })
}

const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const saved = (page: Page) => expect(status(page)).toContainText("Gespeichert")
const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen" }).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
}

const liveFields = async (site: Site, path: string): Promise<Record<string, unknown>> => JSON.parse(await site.read(`content/${path}/page.json`)).fields

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test.describe("the starter Site", () => {
      test.use({ fixture: "starter" })

      test("its zeitraum is edited through the form built from its shape, and each problem shows at its part", async ({ page, site }) => {
        const shots = `/srv/agent-share/leporello-shots/37`
        await logIn(page, site)
        const formular = await open(page, "Backstube Möwe")
        await page.getByRole("navigation", { name: "Abschnitte" }).getByRole("button", { name: /^Abschnitt \d+: Öffnungszeiten/ }).click()
        const eintrag = formular.getByRole("group", { name: "Sonderzeiten" }).getByRole("group", { name: "Eintrag 1" })
        await eintrag.locator("[aria-expanded]").click()
        const zeitraum = eintrag.getByRole("group", { name: "Zeitraum (Pflichtfeld)" })
        const von = zeitraum.getByLabel("Von (Pflichtfeld)")
        const bis = zeitraum.getByLabel("Bis (Pflichtfeld)")
        await expect(von).toHaveValue("2026-12-24")
        await expect(bis).toHaveValue("2026-12-26")

        // A day the shape requires, left empty, shows at that day.
        await von.fill("")
        await expect(von).toHaveAccessibleDescription("Bitte füll das aus.")
        await expect(bis).toHaveAccessibleDescription("")
        if (process.env.LEPORELLO_SHOTS !== undefined) await page.screenshot({ path: `${shots}/starter-von-${width}.png` })

        // The end before the start: the Site's own rule, which only the server knows, shows at the whole value.
        await von.fill("2027-01-10")
        await bis.fill("2027-01-05")
        await bis.blur()
        await expect(zeitraum).toHaveAccessibleDescription("Der Server nimmt das nicht an: ends before it starts")
        await expect(von).toHaveAccessibleDescription("")
        if (process.env.LEPORELLO_SHOTS !== undefined) await page.screenshot({ path: `${shots}/starter-server-${width}.png` })

        await bis.fill("2027-01-12")
        await bis.blur()
        await expect(zeitraum).toHaveAccessibleDescription("")
        await saved(page)
        await publish(page)
        const zeiten = ((await liveFields(site, "home")).inhalt as ReadonlyArray<{ type: string; fields: { sonderzeiten: ReadonlyArray<{ fields: { zeitraum: unknown } }> } }>).find(
          (section) => section.type === "oeffnungszeiten",
        )
        expect(zeiten?.fields.sonderzeiten[0]?.fields.zeitraum).toEqual({ von: "2027-01-10", bis: "2027-01-12" })
        expect(await site.check()).toEqual([])
      })
    })

    test("a Site's editor module edits its type without a panel rebuild, styled under the panel's CSP", async ({ page, site }) => {
      // The module arrives with the release the Site runs, after the panel was built and the Site started.
      await mkdir(join(site.root, "releases/test/site/editors"))
      await writeFile(join(site.root, "releases/test/site/editors/zeitraum.js"), ZEITRAUM_EDITOR)
      await logIn(page, site)
      const formular = await open(page, "Stollen")
      const gilt = formular.getByRole("group", { name: "Gilt (Pflichtfeld)" })
      const editor = gilt.locator("leporello-editor-zeitraum")
      const first = editor.getByLabel("Erster Tag")
      const last = editor.getByLabel("Letzter Tag")

      await expect(first).toHaveValue("2027-12-01")
      await expect(last).toHaveValue("2027-12-24")
      await expect(last).toHaveAttribute("required")
      await expect(editor).toHaveCSS("column-gap", "7px")

      await last.fill("2027-11-30")
      await last.blur()
      await expect(gilt).toHaveAccessibleDescription("Der Server nimmt das nicht an: ends before it starts")

      // An undo comes back into the editor.
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(last).toHaveValue("2027-12-24")
      await expect(gilt).toHaveAccessibleDescription("")

      // A value off the shape shows at its part, and autosave keeps it back.
      await first.fill("")
      await first.blur()
      await expect(gilt).toHaveAccessibleDescription("Von: Bitte füll das aus.")

      await first.fill("2027-12-02")
      await last.fill("2027-12-26")
      await last.blur()
      await saved(page)
      await publish(page)
      expect((await liveFields(site, "stollen")).gilt).toEqual({ von: "2027-12-02", bis: "2027-12-26" })
      expect(await site.check()).toEqual([])
      if (process.env.LEPORELLO_SHOTS !== undefined) await page.screenshot({ path: `/srv/agent-share/leporello-shots/37/module-${width}.png` })
    })
  })
}

test.describe("at 1440 px", () => {
  test("the generated form edits a choice, a list of parts with bounds and a switch, and shows the server's problem at its part", async ({ page, site }) => {
    await logIn(page, site)
    const formular = await open(page, "Stollen")
    const lieferung = formular.getByRole("group", { name: "Lieferung", exact: true })

    const notiz = lieferung.getByLabel("Notiz")
    await expect(notiz).toHaveAccessibleDescription("Kurz, für den Fahrer.")
    await lieferung.getByLabel("Art (Pflichtfeld)").selectOption("bringen")
    const tage = lieferung.getByRole("group", { name: "Tage (Pflichtfeld)" })
    await expect(tage).toHaveAccessibleDescription("Bitte füll das aus.")
    await tage.getByRole("button", { name: "Eintrag hinzufügen" }).click()
    const tag = tage.getByRole("group", { name: "Tage, Eintrag 1" })
    await expect(tag.getByLabel("Tag (Pflichtfeld)")).toHaveAccessibleDescription("Bitte füll das aus.")
    await expect(tage).toHaveAccessibleDescription("")
    await tag.getByLabel("Tag (Pflichtfeld)").fill("2027-12-20")
    await tag.getByLabel("Stück (Pflichtfeld)").fill("80")
    await expect(tag.getByLabel("Stück (Pflichtfeld)")).toHaveAccessibleDescription("Höchstens 50.")
    await tag.getByLabel("Stück (Pflichtfeld)").fill("12")
    await expect(lieferung.getByRole("switch", { name: "Gekühlt" })).not.toBeChecked()

    // The switch completes the value, which now fits the shape; the Site's own rule wants a note for a
    // delivery, and the server names that part.
    await lieferung.getByRole("switch", { name: "Gekühlt" }).check()
    await expect(notiz).toHaveAccessibleDescription("Der Server nimmt das nicht an: is needed for a delivery")
    await expect(lieferung).toHaveAccessibleDescription("")
    if (process.env.LEPORELLO_SHOTS !== undefined) await page.screenshot({ path: "/srv/agent-share/leporello-shots/37/lieferung-1440.png", fullPage: true })

    await notiz.fill("Hintereingang")
    await notiz.blur()
    await saved(page)

    // A shape the form cannot edit says so instead of guessing.
    await expect(formular.getByText("Dieses Feld kann das Formular nicht bearbeiten. Ein Teil ist ein Objekt ohne properties.")).toBeVisible()

    await publish(page)
    expect((await liveFields(site, "stollen")).lieferung).toEqual({ art: "bringen", tage: [{ tag: "2027-12-20", stueck: 12 }], gekuehlt: true, notiz: "Hintereingang" })
    expect(await site.check()).toEqual([])
  })

  test("an editor module that does not load leaves the generated form, with a notice", async ({ page, site }) => {
    await mkdir(join(site.root, "releases/test/site/editors"))
    await writeFile(join(site.root, "releases/test/site/editors/zeitraum.js"), "export default {}\n")
    await logIn(page, site)
    const formular = await open(page, "Stollen")

    await expect(formular.getByText("Der eigene Editor für dieses Feld ließ sich nicht laden.")).toBeVisible()
    await expect(formular.getByRole("group", { name: "Gilt (Pflichtfeld)" }).getByLabel("Von (Pflichtfeld)")).toHaveValue("2027-12-01")
  })
})

/**
 * A Site's editor for zeitraum, as a Site would write it: a custom element with its inputs in a
 * shadow root, styled through a constructed stylesheet, since the panel's CSP refuses inline styles.
 */
const ZEITRAUM_EDITOR = `
const sheet = new CSSStyleSheet()
sheet.replaceSync(":host { display: grid; grid-template-columns: 1fr 1fr; column-gap: 7px } label { display: grid; font-size: 12px }")

export default class Zeitraum extends HTMLElement {
  #inputs
  #value = null

  constructor() {
    super()
    const root = this.attachShadow({ mode: "open" })
    root.adoptedStyleSheets = [sheet]
    root.innerHTML = '<label>Erster Tag <input type="date" name="von"></label><label>Letzter Tag <input type="date" name="bis"></label>'
    this.#inputs = [...root.querySelectorAll("input")]
    root.addEventListener("change", () => {
      const next = Object.fromEntries(this.#inputs.filter((input) => input.value !== "").map((input) => [input.name, input.value]))
      this.#value = Object.keys(next).length === 0 ? null : next
      this.dispatchEvent(new CustomEvent("change", { detail: this.#value }))
    })
  }

  set config(config) {
    for (const input of this.#inputs) input.required = config.required && config.shape.required.includes(input.name)
  }

  get value() {
    return this.#value
  }

  set value(value) {
    this.#value = value
    for (const input of this.#inputs) input.value = value?.[input.name] ?? ""
  }
}
`
