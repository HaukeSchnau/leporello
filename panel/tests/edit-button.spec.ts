import type { Page } from "@playwright/test"
import { EMAIL, expect, KURS, PASSWORD, places, type Site, test } from "./site.ts"

// "Seite bearbeiten" on the website, for whoever is logged in to the panel. With LEPORELLO_SHOTS set to
// a folder, each run saves screenshots there.

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}

const button = (page: Page) => page.getByRole("link", { name: "Seite bearbeiten" })

/** Where each element of the Page lies, the button's own left out, and how large the document is. */
const layout = (page: Page) =>
  page.evaluate(() => ({
    size: [document.documentElement.scrollWidth, document.documentElement.scrollHeight],
    boxes: [...document.body.querySelectorAll("*")]
      .filter((element) => element.closest("leporello-edit") === null)
      .map((element) => {
        const { x, y, width, height } = element.getBoundingClientRect()
        return `${element.tagName} ${x} ${y} ${width} ${height}`
      }),
  }))

const shot = async (page: Page, name: string) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots !== undefined) await page.screenshot({ path: `${shots}/${name}-${page.viewportSize()?.width}.png` })
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("the button opens the Page it stands on, and leaves the Page as it was", async ({ page, site, browser }) => {
      // A Page that gives everything in its body a place, under a policy that allows the Site's own files alone.
      const file = "releases/test/site/layout.php"
      const source = await site.read(file)
      await site.write(file, source.replace("<meta charset", `<head><meta http-equiv="Content-Security-Policy" content="default-src 'self'"><meta charset`).replace("<nav>", "</head><body><nav>"))
      const styles = (/href="([^"]+\.css)"/.exec(await (await fetch(`${site.url}/termine/brotbackkurs/`)).text()) ?? [])[1] ?? ""
      const css = `releases/test/build${styles}`
      await site.write(css, `${await site.read(css)}\nbody{display:grid;gap:24px}a,button,form{display:block;width:100%;background:red}`)
      const visitor = await (await browser.newContext({ viewport: { width, height: 900 } })).newPage()
      await visitor.goto(`${site.url}/termine/brotbackkurs/`)
      const before = await layout(visitor)
      await expect(button(visitor)).toHaveCount(0)
      await visitor.context().close()

      const refused: Array<string> = []
      page.on("console", (message) => message.text().includes("Content Security Policy") && refused.push(message.text()))
      await logIn(page, site)
      await page.goto(`${site.url}/termine/brotbackkurs/`)
      await expect(button(page)).toBeVisible()
      expect(await layout(page)).toEqual(before)
      expect(refused).toEqual([])
      await shot(page, "edit-button")

      await button(page).focus()
      await page.keyboard.press("Tab")
      await expect(page.getByRole("button", { name: "Für heute ausblenden" })).toBeFocused()
      await shot(page, "edit-button-focus")
      await page.keyboard.press("Shift+Tab")
      await page.keyboard.press("Enter")
      await expect(page).toHaveURL(`${site.url}/panel/#/seiten/${KURS}`)
      await expect(page.getByRole("region", { name: "Formular" })).toBeVisible()
    })

    test("it can be put away for the day, and a logout takes it and its cookie", async ({ page, site }) => {
      await logIn(page, site)
      const names = async () => (await page.context().cookies(site.url)).map((cookie) => cookie.name)
      await page.goto(`${site.url}/kontakt/`)
      expect(await names()).toContain("leporello_edit")
      await page.getByRole("button", { name: "Für heute ausblenden" }).click()
      await expect(page).toHaveURL(`${site.url}/kontakt/`)
      await expect(page.getByRole("heading", { level: 1 })).toBeVisible()
      await expect(button(page)).toHaveCount(0)
      await page.goto(site.url)
      await expect(button(page)).toHaveCount(0)

      await page.goto(`${site.url}/panel/`)
      await page.getByRole("button", { name: "Abmelden" }).click()
      await expect(page.getByRole("button", { name: "Anmelden" })).toBeVisible()
      expect(await names()).not.toContain("leporello_edit")
    })

    test("it opens the Page at the passage the person was looking at", async ({ page, site }) => {
      const file = "content/backstube/page.json"
      const content = JSON.parse(await site.read(file))
      const text = content.fields.inhalt.find((section: { readonly type: string }) => section.type === "text")
      text.fields.text.content = Array.from({ length: 60 }, (_, at) => ({ type: "paragraph", content: [{ type: "text", text: at % 2 === 0 ? "Wir backen jeden Tag." : `Absatz ${at} von sechzig.` }] }))
      await site.write(file, JSON.stringify(content))
      await logIn(page, site)
      await page.goto(`${site.url}/backstube/`)
      const passage = page.getByText("Absatz 41 von sechzig.")
      await passage.evaluate((element) => window.scrollBy(0, element.getBoundingClientRect().top - 300))
      await button(page).click()

      const there = page.frameLocator('iframe[title="Vorschau der Seite"]')
      await expect(there.getByText("Absatz 41 von sechzig.")).toBeInViewport()
      await expect(there.getByRole("heading", { level: 1 })).not.toBeInViewport()
      if (width > 900) await expect(page.getByRole("navigation", { name: "Abschnitte" }).locator("[aria-current]")).toContainText("Wir backen jeden Tag.")

      // From the top of the Page it opens at its top.
      await page.goto(`${site.url}/backstube/`)
      await page.evaluate(() => window.scrollTo(0, 0))
      await button(page).click()
      await expect(page.getByRole("region", { name: "Formular" }).getByRole("textbox", { name: "Titel (Pflichtfeld)" })).toBeInViewport()
    })
  })
}
