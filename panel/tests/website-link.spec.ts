import type { Page } from "@playwright/test"
import { chooseKind, EMAIL, expect, newPage, openPage, PASSWORD, type Site, test } from "./site.ts"

// The way from the panel to the website: the public Page at the address visitors use, and no link
// while visitors can't see it. With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(page.getByRole("navigation", { name: "Bereiche" })).toBeVisible()
}

const open = async (page: Page, title: string) => {
  await openPage(page, title)
  await expect(page.getByRole("region", { name: "Formular" })).toBeVisible()
}

const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
/** The one way to the website: a second one beside it made people ask which to take. */
const website = (page: Page) => page.getByRole("link", { name: "Auf der Website ansehen" })
const titel = (page: Page) => page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })

const shot = async (page: Page, name: string, width: number) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots !== undefined) await page.screenshot({ path: `${shots}/${name}-${width}.png` })
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("the open Page leads to its public address, and so does the message after publishing", async ({ page, site }) => {
      await logIn(page, site)
      await open(page, "Backstube Möwe")
      await expect(website(page)).toHaveAttribute("href", "/")
      await expect(page.getByRole("region", { name: "Formular" }).getByRole("link", { name: `${new URL(site.url).host}/`, exact: true })).toHaveAttribute("href", "/")
      await expect(page.getByText("/home/")).toHaveCount(0)
      await shot(page, "website-home", width)

      await open(page, "Brotbackkurs")
      await expect(website(page)).toHaveAttribute("href", "/termine/brotbackkurs/")
      await titel(page).fill("Brotbackkurs am Hafen")
      await expect(status(page)).toContainText("Gespeichert")
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      await shot(page, "website-published", width)
      const opened = page.waitForEvent("popup")
      await website(page).click()
      const visitor = await opened
      await expect(visitor).toHaveURL(`${site.url}/termine/brotbackkurs/`)
      await expect(visitor.getByRole("heading", { level: 1 })).toHaveText("Brotbackkurs am Hafen")
    })

    test("a new Page offers no link until it is online, and goes off the website again without being lost", async ({ page, site }) => {
      await logIn(page, site)
      await newPage(page)
      await chooseKind(page, "Seite")
      await page.getByRole("textbox", { name: "Titel" }).fill("Osterbacken")
      await page.getByRole("button", { name: "Weiter" }).click()
      await expect(status(page)).toContainText("Entwurf, noch nicht online")
      await expect(website(page)).toHaveCount(0)

      const frame = page.locator(".seite-frame")
      const top = async () => frame.evaluate((element) => element.getBoundingClientRect().top + window.scrollY)
      const before = await top()
      // The list of Pages, which knows the address, never comes: the link must not wait for it.
      await page.route("**/panel/api/pages", (route) => (route.request().method() === "GET" ? new Promise(() => {}) : route.continue()))
      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      await expect(website(page)).toHaveAttribute("href", "/osterbacken/")
      if (width === 1440) expect(await top(), "Nothing pushes the page down.").toBe(before)
      await page.unroute("**/panel/api/pages")

      await page.locator(".bar").getByRole("button", { name: "Von der Website nehmen" }).click()
      await page.getByRole("button", { name: "Jetzt von der Website nehmen" }).click()
      await expect(status(page)).toContainText("Nicht mehr online. Besucher sehen die Seite nicht.")
      await expect(page.getByRole("textbox", { name: "Titel (Pflichtfeld)" })).toHaveValue("Osterbacken")
      expect((await fetch(`${site.url}/osterbacken/`)).status, "It is offline, not deleted.").toBe(404)
    })
  })
}

test("a Page visitors can't see has no link", async ({ page, site }) => {
  const file = "content/kontakt/page.json"
  await site.write(file, (await site.read(file)).replace('"status": "listed"', '"status": "draft"'))
  await logIn(page, site)
  await open(page, "Kontakt")
  await expect(status(page)).toHaveText("Nicht online")
  await expect(website(page)).toHaveCount(0)
})
