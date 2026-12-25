import type { Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test, unfold } from "./site.ts"

// The way from the panel to the website: the public Page at the address visitors use, and no link
// while visitors can't see it. With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(page.getByRole("navigation", { name: "Seiten" })).toBeVisible()
}

const openPage = async (page: Page, title: string) => {
  await page.getByRole("link", { name: "Leporello" }).click()
  await unfold(page)
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: title }).click()
  await expect(page.getByRole("region", { name: "Formular" })).toBeVisible()
}

const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const website = (page: Page) => page.getByRole("link", { name: "Seite auf der Website ansehen" })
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
      await openPage(page, "Backstube Möwe")
      await expect(website(page)).toHaveAttribute("href", "/")
      await expect(page.getByRole("region", { name: "Formular" }).getByRole("link", { name: `${new URL(site.url).host}/`, exact: true })).toHaveAttribute("href", "/")
      await expect(page.getByText("/home/")).toHaveCount(0)
      await shot(page, "website-home", width)

      await openPage(page, "Brotbackkurs")
      await expect(website(page)).toHaveAttribute("href", "/termine/brotbackkurs/")
      await titel(page).fill("Brotbackkurs am Hafen")
      await expect(status(page)).toContainText("Gespeichert")
      await expect(status(page).getByRole("link")).toHaveCount(0)
      await page.getByRole("button", { name: "Veröffentlichen" }).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      await shot(page, "website-published", width)
      const opened = page.waitForEvent("popup")
      await status(page).getByRole("link", { name: "Seite ansehen" }).click()
      const visitor = await opened
      await expect(visitor).toHaveURL(`${site.url}/termine/brotbackkurs/`)
      await expect(visitor.getByRole("heading", { level: 1 })).toHaveText("Brotbackkurs am Hafen")
    })

    test("a new Page offers no link until it is online, and Rückgängig says it goes away again", async ({ page, site }) => {
      await logIn(page, site)
      await page.getByRole("link", { name: "+ Neue Seite" }).click()
      await page.getByRole("combobox", { name: "Vorlage" }).selectOption({ label: "Seite" })
      await page.getByRole("textbox", { name: "Titel" }).fill("Osterbacken")
      await page.getByRole("button", { name: "Anlegen" }).click()
      await expect(page.getByText("Diese Seite ist noch nicht auf der Website.")).toBeVisible()
      await expect(website(page)).toHaveCount(0)

      await page.getByRole("button", { name: "Veröffentlichen" }).click()
      await expect(status(page).getByRole("link", { name: "Seite ansehen" })).toHaveAttribute("href", "/osterbacken/")
      await expect(website(page)).toHaveAttribute("href", "/osterbacken/")

      await page.getByRole("button", { name: "Rückgängig" }).click()
      const asks = page.getByRole("dialog", { name: "Veröffentlichung zurücknehmen?" })
      await expect(asks).toContainText("verschwindet die neue Seite von der Website")
      await asks.getByRole("button", { name: "Ja, zurücknehmen" }).click()
      await expect(page.getByText("Rückgängig gemacht. Die neue Seite ist nicht mehr auf der Website.")).toBeVisible()
      expect((await fetch(`${site.url}/osterbacken/`)).status).toBe(410)
    })
  })
}

test("a Page visitors can't see has no link", async ({ page, site }) => {
  const file = "content/kontakt/page.json"
  await site.write(file, (await site.read(file)).replace('"status": "listed"', '"status": "draft"'))
  await logIn(page, site)
  await openPage(page, "Kontakt")
  await expect(page.getByText("Diese Seite ist auf der Website gerade nicht zu sehen.")).toBeVisible()
  await expect(website(page)).toHaveCount(0)
})
