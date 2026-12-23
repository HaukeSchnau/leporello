import type { Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test } from "./site.ts"

// Variant and Tone in the fields card: the choices the Section's type offers, the Tones as swatches
// from the Schema dump. The fixture's "Über die Backstube" holds a hero (two Variants, both Tones),
// opening hours (one Variant, both Tones) and a text (two Variants, only the Tone Hell).

const BACKSTUBE = "pg_01JFQ9ABSCHN1TTE0000000000"
const HERO = "se_01JFQA0HER0000000000000000"
const ZEITEN = "se_01JFQA0ZTS0000000000000000"
const CONTENT = "content/backstube/page.json"

const openBackstube = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: "Über die Backstube" }).click()
}

const select = (page: Page, position: number) =>
  page
    .getByRole("navigation", { name: "Abschnitte" })
    .getByRole("button", { name: new RegExp(`^Abschnitt ${position}:`) })
    .click()
const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const variants = (page: Page) => card(page).getByRole("radiogroup", { name: "Darstellung" })
const tones = (page: Page) => card(page).getByRole("radiogroup", { name: "Hintergrund" })
const onPage = (page: Page, section: string) => page.frameLocator('iframe[title="Vorschau der Seite"]').locator(`[data-section="inhalt/${section}"]`)
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })

const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen" }).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
}

/** The Changes of the Change log's entry `seq`. */
const logged = async (site: Site, seq: number) => JSON.parse(await site.read(`content/.changes/log/0000/${String(seq).padStart(8, "0")}.json`)).changes

const live = async (site: Site, id: string) => {
  const sections: ReadonlyArray<{ readonly id: string; readonly variant: string; readonly tone: string }> = JSON.parse(await site.read(CONTENT)).fields.inhalt
  const section = sections.find((candidate) => candidate.id === id)
  return [section?.variant, section?.tone]
}

/** The hero's Variant as an older Schema offered it, which the Schema no longer declares. */
const withOldVariant = async (site: Site) => site.write(CONTENT, (await site.read(CONTENT)).replace('"variant": "geteilt"', '"variant": "vollbild"'))

for (const viewport of [
  { width: 1440, height: 900 },
  { width: 390, height: 844 },
]) {
  test.describe(`at ${viewport.width} px`, () => {
    test.use({ viewport })

    test("the card offers only the Variants and Tones the Section's type accepts, each swatch in its Tone's colours with a text label", async ({ page, site }) => {
      await openBackstube(page, site)

      await select(page, 1)
      await expect(variants(page).locator("label")).toHaveText(["Bild daneben", "Nur Text"])
      await expect(variants(page).getByRole("radio", { name: "Bild daneben" })).toBeChecked()
      await expect(tones(page).locator("label")).toHaveText(["Hell", "Dunkel"])
      await expect(tones(page).getByRole("radio", { name: "Dunkel" })).toBeChecked()
      for (const [label, bg] of [
        ["Hell", "rgb(255, 250, 241)"],
        ["Dunkel", "rgb(30, 58, 76)"],
      ] as const) {
        const option = tones(page).locator("label", { hasText: label })
        await expect(option.getByText(label)).toBeVisible()
        await expect(option.locator(".vt-swatch")).toHaveCSS("background-color", bg)
      }

      await select(page, 3)
      await expect(variants(page).locator("label")).toHaveText(["Normal", "Zentriert"])
      await expect(tones(page).locator("label")).toHaveText(["Hell"])
    })

    test("switching re-renders the Section, undo reverts it, and Publish writes $variant and $tone", async ({ page, site }) => {
      await openBackstube(page, site)
      await select(page, 1)

      await variants(page).getByRole("radio", { name: "Nur Text" }).check()
      await expect(onPage(page, HERO)).toHaveAttribute("data-variant", "schlicht")
      await expect(onPage(page, HERO).locator("img")).toHaveCount(0)
      await tones(page).getByRole("radio", { name: "Hell" }).check()
      await expect(onPage(page, HERO)).toHaveAttribute("data-tone", "hell")
      await expect(onPage(page, HERO)).toHaveCSS("background-color", "rgb(255, 250, 241)")
      await expect(status(page)).toContainText("2 Änderungen, nicht veröffentlicht")

      // Each choice is a step of its own.
      await page.keyboard.press("Control+z")
      await expect(tones(page).getByRole("radio", { name: "Dunkel" })).toBeChecked()
      await expect(onPage(page, HERO)).toHaveAttribute("data-tone", "dunkel")
      await expect(status(page)).toContainText("1 Änderung, nicht veröffentlicht")
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(variants(page).getByRole("radio", { name: "Bild daneben" })).toBeChecked()
      await expect(onPage(page, HERO)).toHaveAttribute("data-variant", "geteilt")
      await expect(status(page)).toContainText("Alles ist veröffentlicht")

      await variants(page).getByRole("radio", { name: "Nur Text" }).check()
      await tones(page).getByRole("radio", { name: "Hell" }).check()
      await expect(status(page)).toContainText("2 Änderungen, nicht veröffentlicht")
      await publish(page)

      expect(await logged(site, 1)).toEqual([
        { page: BACKSTUBE, field: `inhalt/${HERO}/$variant`, before: "geteilt", after: "schlicht" },
        { page: BACKSTUBE, field: `inhalt/${HERO}/$tone`, before: "dunkel", after: "hell" },
      ])
      expect(await live(site, HERO)).toEqual(["schlicht", "hell"])

      await page.getByRole("button", { name: "Rückgängig" }).click()
      await page.getByRole("button", { name: "Ja, zurücknehmen" }).click()
      await expect(status(page)).toContainText("Rückgängig gemacht")
      expect(await live(site, HERO)).toEqual(["geteilt", "dunkel"])
    })

    test("a stored Variant the Schema no longer has is named, none is chosen, and picking one repairs the Section", async ({ page, site }) => {
      await withOldVariant(site)
      await openBackstube(page, site)
      await select(page, 1)

      // The hero's template reads its Variant, so the preview has no Section to put the card under.
      await expect(variants(page)).toBeVisible()
      await expect(variants(page)).toHaveAccessibleDescription(/Die Darstellung „vollbild“ gibt es für diesen Abschnitt nicht mehr\. Wähl eine andere\./)
      await expect(variants(page).locator("label")).toHaveText(["Bild daneben", "Nur Text"])
      await expect(variants(page).getByRole("radio", { checked: true })).toHaveCount(0)
      await expect(tones(page)).toHaveAccessibleDescription("")

      await variants(page).getByRole("radio", { name: "Nur Text" }).check()

      await expect(onPage(page, HERO)).toHaveAttribute("data-variant", "schlicht")
      await expect(variants(page)).toHaveAccessibleDescription("")
      await publish(page)
      expect(await live(site, HERO)).toEqual(["schlicht", "dunkel"])
    })
  })
}

test("the choices are radio groups: Tab goes from group to group, the arrows choose, and the focus stays while the page re-renders", async ({ page, site }) => {
  await openBackstube(page, site)
  await select(page, 1)

  await variants(page).getByRole("radio", { name: "Bild daneben" }).focus()
  await page.keyboard.press("Tab")
  await expect(tones(page).getByRole("radio", { name: "Dunkel" })).toBeFocused()
  await page.keyboard.press("ArrowUp")

  await expect(tones(page).getByRole("radio", { name: "Hell" })).toBeChecked()
  await expect(onPage(page, HERO)).toHaveAttribute("data-tone", "hell")
  await expect(tones(page).getByRole("radio", { name: "Hell" })).toBeFocused()
  await page.keyboard.press("Tab")
  await expect(card(page).getByRole("textbox", { name: "Überschrift (Pflichtfeld)", exact: true })).toBeFocused()
})

test("a stored Tone the type no longer accepts is named by its label, and other Fields still publish", async ({ page, site }) => {
  // The Text Section accepts only Hell.
  const content = JSON.parse(await site.read(CONTENT))
  content.fields.inhalt[2].tone = "dunkel"
  await site.write(CONTENT, JSON.stringify(content, null, 4))
  await openBackstube(page, site)
  await select(page, 3)

  await expect(tones(page)).toHaveAccessibleDescription(/Den Hintergrund „Dunkel“ gibt es für diesen Abschnitt nicht mehr\. Wähl einen anderen\./)
  await expect(tones(page).getByRole("radio", { checked: true })).toHaveCount(0)
  await variants(page).getByRole("radio", { name: "Zentriert" }).check()
  await publish(page)
  expect((await logged(site, 1)).map((change: { readonly field: string }) => change.field)).toEqual(["inhalt/se_01JFQA0TXT0000000000000000/$variant"])
})

test.describe("on a host that reads a changed Schema at once", () => {
  test.use({ ini: { "opcache.revalidate_freq": "0" } })

  test("a Tone the server refuses, because the Schema changed since the panel loaded, says so until another is chosen", async ({ page, site }) => {
    await openBackstube(page, site)
    await select(page, 2)
    const schema = "releases/test/site/schema.php"
    await site.write(schema, (await site.read(schema)).replace("->variants(tabelle: 'Tabelle')\n            ->tones('hell', 'dunkel')", "->variants(tabelle: 'Tabelle')\n            ->tones('hell')"))

    await tones(page).getByRole("radio", { name: "Dunkel" }).check()
    await expect(tones(page)).toHaveAccessibleDescription(/Den Hintergrund „Dunkel“ gibt es für diesen Abschnitt nicht mehr\./)
    await expect(page.getByRole("button", { name: "Veröffentlichen" })).toBeDisabled()

    await tones(page).getByRole("radio", { name: "Hell" }).check()
    await expect(tones(page)).toHaveAccessibleDescription("")
    await card(page).getByRole("textbox", { name: "Überschrift", exact: true }).fill("Wann wir backen")
    await expect(onPage(page, ZEITEN)).toContainText("Wann wir backen")
    await publish(page)
  })
})

test("a colleague's switch of the same Variant is a conflict that names the Section and both Variants", async ({ page, site }) => {
  await withOldVariant(site)
  await openBackstube(page, site)
  await select(page, 1)
  await variants(page).getByRole("radio", { name: "Bild daneben" }).check()
  await expect(onPage(page, HERO)).toHaveAttribute("data-variant", "geteilt")

  await site.publishAsColleague(BACKSTUBE, { [`inhalt/${HERO}/$variant`]: ["vollbild", "schlicht"] })
  await page.getByRole("button", { name: "Veröffentlichen" }).click()

  const conflict = page.getByRole("radiogroup", { name: "Titelbild: Darstellung" })
  await expect(conflict.getByRole("radio")).toHaveText([/Jetzt online.*Nur Text/, /Dein Entwurf.*Bild daneben/])
})
