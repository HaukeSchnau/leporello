import { readdir, readFile, writeFile } from "node:fs/promises"
import { join } from "node:path"
import type { Browser, Page } from "@playwright/test"
import { renderSVG } from "uqr"
import { EMAIL, expect, go, openOwn, openPage, openSetting, PASSWORD, places, type Site, test } from "./site.ts"

const BEN = "ben@backstube-moewe.test"
const BENS_PASSWORD = "Roggen und Dinkel 42"
const SITE_NAME = "Backstube Möwe"

const logIn = async (page: Page, site: Site, email: string, password: string) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(email)
  await page.getByLabel("Passwort").fill(password)
  await page.getByRole("button", { name: "Anmelden", exact: true }).click()
  if (email === EMAIL) await site.secondFactor(page)
}

/** A second person on their own device: a fresh context, so no cookie is shared with the first. */
const device = async (browser: Browser, width: number) => (await browser.newContext({ viewport: { width, height: 900 }, locale: "de-DE" })).newPage()

const openTeam = async (page: Page) => {
  await openSetting(page, "Team")
  await expect(page.getByRole("heading", { level: 1, name: "Team", exact: true })).toBeVisible()
}

const shot = async (page: Page, name: string) => {
  const folder = process.env.LEPORELLO_SHOTS
  if (folder === undefined) return
  const width = page.viewportSize()?.width
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme })
    await page.screenshot({ path: `${folder}/${name}-${width}-${colorScheme}.png`, animations: "disabled" })
  }
  await page.emulateMedia({ colorScheme: "light" })
}

/** The day `days` from now, as the panel writes it. */
const inDays = (days: number) => new Intl.DateTimeFormat("de-DE", { weekday: "long", day: "numeric", month: "long" }).format(Date.now() + days * 86_400_000)
const dialog = (page: Page) => page.getByRole("dialog")

/** Prints the sheet and closes it: one that was neither printed nor copied asks first. */
const closeSheet = async (page: Page) => {
  await page.evaluate(() => void (window.print = () => {}))
  await dialog(page).getByRole("button", { name: "Drucken" }).click()
  await dialog(page).getByRole("button", { name: "Fertig" }).click()
}
const row = (page: Page, who: string) => page.getByRole("listitem").filter({ hasText: who })
const titel = (page: Page) => page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })

/** The link the open sheet's QR code holds, as a phone's camera reads it: the code is the one of the copied link. */
const linkOnSheet = async (page: Page) => {
  await page.context().grantPermissions(["clipboard-read", "clipboard-write"])
  await dialog(page).getByRole("button", { name: "Link kopieren" }).click()
  await expect(dialog(page).getByRole("button", { name: "Link kopiert" })).toBeVisible()
  const link = await page.evaluate(() => navigator.clipboard.readText())
  await expect(dialog(page).getByRole("img", { name: "QR-Code mit dem Link" })).toHaveAttribute("src", `data:image/svg+xml,${encodeURIComponent(renderSVG(link))}`)
  return link
}

/** Invites someone and closes the sheet. The answer is the link on it. */
const invite = async (page: Page, name: string, email: string, admin = false) => {
  await page.getByRole("button", { name: "Jemanden einladen" }).click()
  await dialog(page).getByLabel("Name", { exact: true }).fill(name)
  await dialog(page).getByLabel(/^E-Mail-Adresse/).fill(email)
  if (admin) await dialog(page).getByLabel("auch Zugänge verwalten").check()
  await dialog(page).getByRole("button", { name: "Einladung erstellen" }).click()
  await expect(dialog(page).getByRole("article")).toBeVisible()
  const link = await linkOnSheet(page)
  await closeSheet(page)
  return link
}

/** What someone does who scanned a sheet. */
const setPassword = async (phone: Page, link: string, password = BENS_PASSWORD) => {
  await phone.goto(link)
  await phone.getByLabel(/^Neues Passwort/).fill(password)
  await phone.getByRole("button", { name: "Passwort speichern" }).click()
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("an admin invites someone with a sheet, who scans it and edits but sees no team, settings or tokens", async ({ browser, page, site }) => {
      await logIn(page, site, EMAIL, PASSWORD)
      await go(page, "Zugang")
      await shot(page, "zugang")
      await openTeam(page)
      await page.getByRole("button", { name: "Jemanden einladen" }).click()
      await dialog(page).getByLabel("Name", { exact: true }).fill("Ben Otto")
      await dialog(page).getByLabel(/^E-Mail-Adresse/).fill(BEN)
      await expect(dialog(page).getByLabel("Die ganze Website bearbeiten", { exact: true })).toBeChecked()
      await shot(page, "einladen")
      await dialog(page).getByRole("button", { name: "Einladung erstellen" }).click()

      const sheet = dialog(page).getByRole("article", { name: "Blatt für Ben Otto" })
      await expect(sheet).toContainText(SITE_NAME)
      await expect(sheet.getByRole("listitem")).toHaveCount(3)
      await expect(sheet).toContainText(BEN)
      await expect(sheet).toContainText(/Gilt bis \S+, .+ Uhr und nur einmal\./)
      const link = await linkOnSheet(page)
      expect(link).toMatch(new RegExp(`^${site.url}/panel/#/willkommen/[A-Za-z0-9_-]{43}$`))
      await shot(page, "blatt")
      await closeSheet(page)
      await expect(row(page, BEN)).toContainText(`Eingeladen, war noch nicht hier. Das Blatt gilt bis ${inDays(30)}.`)
      await shot(page, "team-eingeladen")

      const asked: Array<string> = []
      const phone = await device(browser, 390)
      phone.on("request", (request) => asked.push(request.url()))
      await phone.goto(link)
      await expect(phone.getByRole("heading", { name: "Willkommen, Ben", exact: true })).toBeVisible()
      await expect(phone.getByText(`Hier bearbeitest du die Website „${SITE_NAME}“.`)).toBeVisible()
      await expect(phone.getByText("Leporello")).toHaveCount(0)
      await expect(phone.getByLabel("Damit meldest du dich an")).toHaveValue(BEN)
      await shot(phone, "willkommen")
      await phone.getByLabel(/^Neues Passwort/).fill(BENS_PASSWORD)
      await phone.getByRole("button", { name: "Passwort speichern" }).click()

      await expect(phone.getByRole("heading", { name: /, Ben\. Was steht an\?$/ })).toBeVisible()
      expect(new URL(phone.url()).hash).not.toContain("willkommen")
      const token = link.split("/").at(-1) ?? ""
      expect(asked.filter((url) => url.includes(token)), "The token is in no request line.").toEqual([])
      await go(phone, "Dein Zugang")
      for (const word of ["Team", "Technik", "Für alle"]) await expect(phone.getByRole("main").getByText(word, { exact: true })).toHaveCount(0)

      // Typing the admin screen's address shows an editor nothing of it, and the API refuses its data.
      await phone.goto(`${site.url}/panel/#/konten`)
      await expect(phone.getByRole("heading", { name: /Was steht an\?$/ })).toBeVisible()
      await expect(phone.getByRole("heading", { name: "Team", exact: true })).toHaveCount(0)
      expect((await phone.request.get(`${site.url}/panel/api/accounts`)).status()).toBe(403)

      await openPage(phone, "Brotbackkurs")
      await titel(phone).fill("Brotbackkurs für Kinder")
      await phone.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(phone.getByRole("status").filter({ has: phone.locator(".dot") })).toContainText("Veröffentlicht. Die Seite ist online.")
      expect(await (await phone.request.get(`${site.url}/termine/brotbackkurs/`)).text()).toContain(">Brotbackkurs für Kinder</h1>")

      await page.reload()
      await expect(row(page, BEN)).toContainText("Ben Otto")
      await expect(row(page, BEN)).not.toContainText("Eingeladen")
      await phone.context().close()
    })

    test("a forgotten password: the old one works until the sheet is used", async ({ browser, page, site }) => {
      await site.createEditor(BEN, BENS_PASSWORD)
      await logIn(page, site, EMAIL, PASSWORD)
      await openTeam(page)
      await row(page, BEN).getByRole("button", { name: "Passwort zurücksetzen" }).click()
      await expect(dialog(page)).toContainText("Bis dahin gilt das alte Passwort weiter.")
      await shot(page, "passwort-zuruecksetzen")
      await dialog(page).getByRole("button", { name: "Blatt erstellen" }).click()
      const link = await linkOnSheet(page)
      await closeSheet(page)
      await expect(row(page, BEN)).toContainText(`Ein neues Passwort wartet. Das Blatt gilt bis ${inDays(14)}.`)
      await shot(page, "team-neues-passwort")

      const laptop = await device(browser, width)
      await logIn(laptop, site, BEN, BENS_PASSWORD)
      await expect(places(laptop)).toBeVisible()
      const phone = await device(browser, 390)
      await setPassword(phone, link, "Dinkelbrot am Morgen")
      await expect(places(phone)).toBeVisible()
      expect((await laptop.request.get(`${site.url}/panel/api/session`)).status(), "The new password ended the other session.").toBe(401)
      await laptop.reload()
      await logIn(laptop, site, BEN, BENS_PASSWORD)
      await expect(laptop.getByRole("alert")).toContainText("E-Mail-Adresse oder Passwort stimmt nicht.")
      await page.reload()
      await expect(row(page, BEN)).toBeVisible()
      await expect(row(page, BEN)).not.toContainText("wartet")
      await laptop.context().close()
      await phone.context().close()
    })

    test("a sheet nobody needs any more is ended, and the old password goes on", async ({ browser, page, site }) => {
      await site.createEditor(BEN, BENS_PASSWORD)
      await logIn(page, site, EMAIL, PASSWORD)
      await openTeam(page)
      await row(page, BEN).getByRole("button", { name: "Passwort zurücksetzen" }).click()
      await dialog(page).getByRole("button", { name: "Blatt erstellen" }).click()
      const link = await linkOnSheet(page)
      await closeSheet(page)
      await row(page, BEN).getByRole("button", { name: "Ungültig machen" }).click()
      await expect(row(page, BEN)).not.toContainText("wartet")

      const ben = await device(browser, width)
      await ben.goto(link)
      await expect(ben.getByRole("alert")).toContainText("Dieser Link gilt nicht mehr")
      await expect(ben.getByRole("alert")).toContainText("Dann sag gleich Bescheid, von wem du ihn hast.")
      await shot(ben, "link-ungueltig")
      await logIn(ben, site, BEN, BENS_PASSWORD)
      await expect(places(ben)).toBeVisible()
      await ben.context().close()
    })

    test("an invitation that ran out says so and is made again in one press, or taken back", async ({ page, site }) => {
      await logIn(page, site, EMAIL, PASSWORD)
      await openTeam(page)
      await invite(page, "Ben Otto", BEN)
      const folder = join(site.root, "storage/accounts")
      for (const name of await readdir(folder)) {
        const account = JSON.parse(await readFile(join(folder, name), "utf8"))
        if (account.email === BEN) await writeFile(join(folder, name), JSON.stringify({ ...account, passwordLink: { ...account.passwordLink, expiresAt: "2026-01-04T08:00:00Z" } }))
      }
      await page.reload()
      await expect(row(page, BEN)).toContainText("Das Blatt ist am Sonntag, 4. Januar abgelaufen.")
      await shot(page, "team-abgelaufen")
      await row(page, BEN).getByRole("button", { name: "Neues Blatt" }).click()
      await expect(dialog(page).getByRole("article", { name: "Blatt für Ben Otto" })).toBeVisible()
      await closeSheet(page)
      await expect(row(page, BEN)).toContainText(`Das Blatt gilt bis ${inDays(30)}.`)

      await row(page, BEN).getByRole("button", { name: "Einladung zurückziehen" }).click()
      await expect(dialog(page)).toContainText("Das Blatt gilt dann nicht mehr, und Ben kommt nicht hinein.")
      await dialog(page).getByRole("button", { name: "Einladung zurückziehen" }).click()
      await expect(page.getByRole("list", { name: "Ohne Zugang" })).toContainText("Einladung zurückgezogen, war nie hier")
    })

    test("ending someone's access logs them out at once and says what stays, and it can be given back", async ({ browser, page, site }) => {
      await logIn(page, site, EMAIL, PASSWORD)
      await openTeam(page)
      const ben = await device(browser, width)
      await setPassword(ben, await invite(page, "Ben Otto", BEN))
      await openPage(ben, "Brotbackkurs")
      await expect(titel(ben)).toBeVisible()

      await page.reload()
      await row(page, BEN).getByRole("button", { name: "Zugang beenden" }).click()
      await expect(dialog(page)).toContainText("Alles, was Ben gemacht hat, bleibt: Seiten, Fotos, geplante Änderungen und der Name im Verlauf.")
      await shot(page, "zugang-beenden")
      expect((await ben.request.get(`${site.url}/panel/api/session`)).status(), "Asking ends nothing yet.").toBe(200)
      await dialog(page).getByRole("button", { name: "Zugang beenden" }).click()
      await expect(page.getByRole("list", { name: "Ohne Zugang" })).toContainText("Ben Otto")
      await shot(page, "team")

      expect((await ben.request.get(`${site.url}/panel/api/session`)).status()).toBe(401)
      await titel(ben).fill("Brotbackkurs am Hafen")
      await expect(ben.getByRole("button", { name: "Anmelden", exact: true })).toBeVisible()
      await expect(ben.getByRole("alert")).toContainText("Melde dich bitte neu an.")

      await ben.getByLabel("E-Mail-Adresse").fill(BEN)
      await ben.getByLabel("Passwort").fill(BENS_PASSWORD)
      await ben.getByRole("button", { name: "Anmelden", exact: true }).click()
      await expect(ben.getByRole("alert")).toContainText("E-Mail-Adresse oder Passwort stimmt nicht.")

      await row(page, BEN).getByRole("button", { name: "Wieder zulassen" }).click()
      await expect(page.getByRole("list", { name: "Team" })).toContainText("Ben Otto")
      await ben.getByRole("button", { name: "Anmelden", exact: true }).click()
      // The Page Ben had open opens again, with nothing of the edit the cut-off session tried to save.
      await expect(titel(ben)).toHaveValue("Brotbackkurs")
      await ben.context().close()
    })

    test("a person changes their own name on the page of their own things, and the team sees it", async ({ browser, page, site }) => {
      await logIn(page, site, EMAIL, PASSWORD)
      await openTeam(page)
      const ben = await device(browser, width)
      await setPassword(ben, await invite(page, "Ben Otto", BEN))
      await openOwn(ben, "Dein Name")
      await expect(ben.getByLabel("Dein Name")).toHaveValue("Ben Otto")
      await ben.getByLabel("Dein Name").fill("Ben Krause")
      await ben.keyboard.press("Enter")
      await expect(ben.getByRole("status").filter({ hasText: "Du heißt hier jetzt „Ben Krause“." })).toBeVisible()
      await shot(ben, "dein-zugang")

      await page.reload()
      await expect(row(page, BEN)).toContainText("Ben Krause")
      await ben.context().close()
    })
  })
}

test("the printed page is the sheet alone", async ({ page, site }) => {
  await logIn(page, site, EMAIL, PASSWORD)
  await openTeam(page)
  await page.getByRole("button", { name: "Jemanden einladen" }).click()
  await dialog(page).getByLabel("Name", { exact: true }).fill("Ben Otto")
  await dialog(page).getByLabel(/^E-Mail-Adresse/).fill(BEN)
  await dialog(page).getByRole("button", { name: "Einladung erstellen" }).click()
  await expect(dialog(page).getByRole("article")).toBeVisible()
  await page.evaluate(() => {
    window.print = () => void (document.title = "gedruckt")
  })
  await dialog(page).getByRole("button", { name: "Drucken" }).click()
  await expect(page).toHaveTitle("gedruckt")

  await page.emulateMedia({ media: "print" })
  await expect(page.getByRole("img", { name: "QR-Code mit dem Link" })).toBeVisible()
  await expect(page.getByRole("button")).toHaveCount(0)
  await expect(places(page)).toHaveCount(0)
  await expect(page.getByRole("heading", { name: "Team" })).toHaveCount(0)
  if (process.env.LEPORELLO_SHOTS !== undefined) await page.pdf({ path: `${process.env.LEPORELLO_SHOTS}/blatt.pdf`, format: "A4" })
})

test("a link that no longer works says so before anyone types, and an admin has no buttons for themselves", async ({ page, site }) => {
  await logIn(page, site, EMAIL, PASSWORD)
  await openTeam(page)
  await expect(row(page, EMAIL)).toContainText("Zugänge verwalten")
  await expect(row(page, EMAIL).getByRole("button")).toHaveCount(0)

  const first = await invite(page, "Ben Otto", BEN)
  await page.reload()
  await row(page, BEN).getByRole("button", { name: "Durch ein neues ersetzen" }).click()
  expect(await linkOnSheet(page)).not.toBe(first)

  await page.goto(first)
  await expect(page.getByRole("alert")).toContainText("Dieser Link gilt nicht mehr")
  await expect(page.getByLabel(/^Neues Passwort/)).toHaveCount(0)
})
