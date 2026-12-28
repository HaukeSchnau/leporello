import { readdir } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import * as Schema from "effect/Schema"
import { EMAIL, expect, PASSWORD, type Site, test } from "./site.ts"

// The preview's frame is as tall as its page. A Section as tall as the visitor's screen stays that tall in
// it, and the frame ends where the page does.

const BACKSTUBE = "pg_01JFQ9ABSCHN1TTE0000000000"
const HERO = "inhalt/se_01JFQA0HER0000000000000000"
const ZEITEN = "inhalt/se_01JFQA0ZTS0000000000000000"
const Proposed = Schema.Struct({ id: Schema.String })

const canvas = (page: Page) => page.frameLocator('iframe[title="Vorschau der Seite"]')
const section = (page: Page, path: string) => canvas(page).locator(`[data-section="${path}"]`)
const heightOf = (page: Page, path: string) => section(page, path).evaluate((element) => Math.round(element.getBoundingClientRect().height))
/** How tall the frame is, and where its page ends: with the footer, or with Sections that reach past a `main` as tall as the screen. */
const frame = (page: Page) =>
  canvas(page)
    .locator("body")
    .evaluate((body) => ({
      height: body.ownerDocument.defaultView?.innerHeight ?? 0,
      end: Math.round(Math.max(...[...body.querySelectorAll("footer, [data-section]")].map((element) => element.getBoundingClientRect().bottom))),
    }))

const addCss = async (site: Site, css: string) => {
  const folder = "releases/test/build/assets"
  const bundle = (await readdir(join(site.root, folder))).find((name) => name.endsWith(".css"))
  await site.write(`${folder}/${bundle}`, `${await site.read(`${folder}/${bundle}`)}\n${css}\n`)
}

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(page.getByRole("navigation", { name: "Bereiche" })).toBeVisible()
}

const open = async (page: Page, site: Site) => {
  await logIn(page, site)
  await page.goto(`${site.url}/panel/#/seiten/${BACKSTUBE}`)
  await expect(section(page, HERO)).toBeVisible()
}

/** The Section keeps `tall` px, and the frame ends with its page, now and a second later. */
const staysAt = async (page: Page, tall: number) => {
  for (const wait of [300, 1000]) {
    await page.waitForTimeout(wait)
    await expect.poll(() => heightOf(page, HERO)).toBe(tall)
    await expect.poll(async () => (await frame(page)).height - (await frame(page)).end).toBe(0)
  }
}

for (const [width, height] of [
  [1440, 900],
  [390, 844],
] as const) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height } })

    for (const [name, css, tall] of [
      ["min-height: 100vh", ".hero { min-height: 100vh; box-sizing: border-box }", height],
      ["a calc() of svh, in a custom property", ":root { --hoch: calc(100svh - 60px) } .hero { height: var(--hoch); box-sizing: border-box }", height - 60],
      ["dvh in a media query", "@media (min-width: 1px) { .hero { min-height: 50dvh; min-height: max(50dvh, 10px); max-height: 50dvh; overflow: hidden; box-sizing: border-box } }", height / 2],
      ["height: 100% from the root down", "html, body, main { height: 100% } .hero { min-height: 100%; box-sizing: border-box }", height],
    ] as const)
      test(`a Section with ${name} is as tall as on the visitor's screen`, async ({ page, site }) => {
        await addCss(site, css)
        await open(page, site)
        await staysAt(page, tall)
      })

    for (const [name, css] of [
      ["min-height: 100vh", ".hero { min-height: 100vh; box-sizing: border-box }"],
      ["height: 100% from the root down", "html, body, main { height: 100% } .hero { min-height: 100%; box-sizing: border-box }"],
    ] as const)
      test(`with ${name}, the frame follows its page while the card opens, moves and closes and a text gets longer`, async ({ page, site }) => {
        await addCss(site, css)
        await open(page, site)
        await staysAt(page, height)
        const closed = await frame(page)
        for (const path of [HERO, ZEITEN]) {
          await section(page, path).click({ position: { x: 3, y: 3 } })
          await expect(section(page, path)).toHaveAttribute("data-selected", "")
          await staysAt(page, height)
          if (width === 390) expect((await frame(page)).height).toBeGreaterThan(closed.height)
        }
        const selected = await frame(page)
        await page.getByRole("region", { name: "Formular" }).getByRole("textbox", { name: "Überschrift" }).fill("Wann wir für euch backen ".repeat(30))
        await expect.poll(async () => (await frame(page)).height).toBeGreaterThan(selected.height)
        await staysAt(page, height)
        await page.getByRole("button", { name: "Schritt zurück" }).click()
        await expect.poll(() => frame(page)).toEqual(selected)
        await page.getByRole("button", { name: "Seite", exact: true }).click()
        await expect.poll(() => frame(page)).toEqual(closed)
      })

    test("a Proposal's preview is as tall as its page too", async ({ page, site }) => {
      await addCss(site, ".hero { min-height: 100vh; box-sizing: border-box }")
      const { id } = Schema.decodeUnknownSync(Proposed)(
        await site.assistant("propose_change", { note: "Ein neuer Titel", changes: [{ op: "set", page: BACKSTUBE, field: "title", value: "Brot vom Hafen, jeden Tag" }] }),
      )
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/vorschlaege/${id}`)
      await expect(section(page, HERO)).toBeVisible()
      await staysAt(page, height)
    })
  })
}

test("the hero follows the height of the window", async ({ page, site }) => {
  await addCss(site, ".hero { min-height: 100vh; box-sizing: border-box }")
  await open(page, site)
  await staysAt(page, 900)
  await page.setViewportSize({ width: 1440, height: 700 })
  await staysAt(page, 700)
})
