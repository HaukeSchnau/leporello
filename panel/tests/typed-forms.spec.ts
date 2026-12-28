import { readdir, readFile, rm, writeFile } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, KURS, logOut, PASSWORD, type Site, test } from "./site.ts"

// Forms that have no draft on the server, such as "Neue Seite", keep what was typed when the session runs
// out, until the same person is back. Nobody else sees it, and logging out drops it.

const BEN = "ben@backstube-moewe.test"
const BENS_PASSWORD = "Roggenmisch seit 1987"

const logIn = async (page: Page, site: Site, email = EMAIL) => {
  await page.getByLabel("E-Mail-Adresse").fill(email)
  await page.getByLabel("Passwort").fill(email === EMAIL ? PASSWORD : BENS_PASSWORD)
  await page.getByRole("button", { name: "Anmelden", exact: true }).click()
  if (email === EMAIL) await site.secondFactor(page)
  await expect(page.getByRole("button", { name: "Bestätigen" })).toHaveCount(0)
}

/** Every session runs out on the server. */
const runOut = async (site: Site) => {
  const sessions = join(site.root, "storage/sessions")
  for (const file of await readdir(sessions)) {
    const record = JSON.parse(await readFile(join(sessions, file), "utf8"))
    await writeFile(join(sessions, file), JSON.stringify({ ...record, expiresAt: Math.floor(Date.now() / 1000) - 1 }))
  }
}

const ranOut = (page: Page) => page.getByText("Deine Sitzung ist abgelaufen.")
const title = (page: Page) => page.getByRole("textbox", { name: "Titel" })
const create = (page: Page) => page.getByRole("button", { name: "Anlegen" })

for (const width of [1440, 390]) {
  test(`at ${width} px, a new Page's form is as it was after the session ran out`, async ({ page, site }) => {
    await page.setViewportSize({ width, height: 900 })
    await page.goto(`${site.url}/panel/#/seiten/neu`)
    await logIn(page, site)
    await page.getByRole("combobox", { name: "Vorlage" }).selectOption({ label: "Termin" })
    await title(page).fill("Osterbacken für Kinder")
    await page.getByRole("combobox", { name: "Liegt unter" }).fill("Kontakt")
    await page.getByRole("option", { name: /^Kontakt/ }).click()
    await page.getByRole("textbox", { name: "Adresse" }).fill("ostern")
    await runOut(site)
    await create(page).click()
    await expect(ranOut(page)).toBeVisible()

    await logIn(page, site)

    await expect(title(page)).toHaveValue("Osterbacken für Kinder")
    await expect(page.getByRole("combobox", { name: "Vorlage" })).toHaveValue("termin")
    await expect(page.locator(".addr-pre")).toHaveText("/kontakt/")
    await expect(page.getByRole("textbox", { name: "Adresse" })).toHaveValue("ostern")
    if (process.env.LEPORELLO_SHOTS !== undefined) await page.screenshot({ path: `${process.env.LEPORELLO_SHOTS}/neue-seite-wieder-da-${width}.png` })
    await create(page).click()
    await expect(page.getByRole("region", { name: "Formular" }).getByRole("heading", { name: "Osterbacken für Kinder" })).toBeVisible()

    // Made, it is not in the form of the next one.
    await page.goto(`${site.url}/panel/#/seiten/neu`)
    await expect(title(page)).toHaveValue("")
  })
}

test("the times of a draft to schedule and a new account's address are kept too", async ({ page, site }) => {
  await page.goto(`${site.url}/panel/#/konten`)
  await logIn(page, site)
  await page.getByRole("button", { name: "Jemanden einladen" }).click()
  await page.getByRole("dialog").getByLabel("Name", { exact: true }).fill("Carla Möller")
  await page.getByRole("dialog").getByLabel(/^E-Mail-Adresse/).fill("carla@backstube-moewe.test")
  await page.getByRole("dialog").getByLabel("auch Zugänge verwalten").check()
  await runOut(site)
  await page.getByRole("button", { name: "Einladung erstellen" }).click()
  await expect(ranOut(page)).toBeVisible()
  await logIn(page, site)
  await expect(page.getByRole("dialog").getByLabel("Name", { exact: true })).toHaveValue("Carla Möller")
  await expect(page.getByRole("dialog").getByLabel(/^E-Mail-Adresse/)).toHaveValue("carla@backstube-moewe.test")
  await expect(page.getByRole("dialog").getByLabel("auch Zugänge verwalten")).toBeChecked()

  await page.goto(`${site.url}/panel/#/seiten/${KURS}`)
  await page.getByRole("textbox", { name: "Raum", exact: true }).fill("Hafenspeicher")
  const plan = page.getByRole("button", { name: "Einplanen" })
  await plan.click()
  await page.getByLabel("Online ab").fill("2099-12-20T08:00")
  await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("Gespeichert")
  await runOut(site)
  await page.getByRole("region", { name: "Einplanen" }).getByRole("button", { name: "Einplanen" }).click()
  await expect(ranOut(page)).toBeVisible()
  await logIn(page, site)
  await plan.click()
  await expect(page.getByLabel("Online ab")).toHaveValue("2099-12-20T08:00")
})

test("nobody else sees what was typed, and logging out drops it", async ({ page, site }) => {
  await site.createEditor(BEN, BENS_PASSWORD)
  await page.goto(`${site.url}/panel/#/seiten/neu`)
  await logIn(page, site)
  await title(page).fill("Geheime Pläne")
  await runOut(site)
  await create(page).click()
  await expect(ranOut(page)).toBeVisible()

  await logIn(page, site, BEN)
  await expect(title(page)).toHaveValue("")
  await logOut(page)
  await logIn(page, site)
  await expect(title(page)).toHaveValue("")
})

test("a session someone ended keeps no form, unlike one that ran out", async ({ page, site }) => {
  await page.goto(`${site.url}/panel/#/seiten/neu`)
  await logIn(page, site)
  await title(page).fill("Geheime Pläne")
  // As another tab does that logs out.
  const sessions = join(site.root, "storage/sessions")
  for (const file of await readdir(sessions)) await rm(join(sessions, file))
  await create(page).click()
  await expect(ranOut(page)).toBeVisible()

  await logIn(page, site)
  await expect(title(page)).toHaveValue("")
})

test("logging out drops a form that closes before the server has answered", async ({ page, site }) => {
  await page.goto(`${site.url}/panel/#/seiten/neu`)
  await logIn(page, site)
  await title(page).fill("Geheime Pläne")
  await runOut(site)
  let answer = () => {}
  const held = new Promise<void>((resolve) => (answer = resolve))
  await page.route("**/panel/api/logout", async (route) => {
    await held
    await route.fulfill({ status: 200, contentType: "application/json", body: "null" })
  })
  await logOut(page)
  await create(page).click()
  await expect(ranOut(page)).toBeVisible()
  answer()
  await expect(ranOut(page)).toHaveCount(0)

  await logIn(page, site)
  await expect(page.getByRole("combobox", { name: "Vorlage" })).toBeVisible()
  await expect(title(page)).toHaveValue("")
})

test("a kind of Page that an update removed meanwhile gives way to one there is, and the rest is kept", async ({ page, site }) => {
  await page.goto(`${site.url}/panel/#/seiten/neu`)
  await logIn(page, site)
  const kind = page.getByRole("combobox", { name: "Vorlage" })
  await kind.selectOption({ label: "Artikel" })
  await title(page).fill("Neues vom Hafen")
  await runOut(site)
  await create(page).click()
  await expect(ranOut(page)).toBeVisible()
  // The panel hears of the update with the next login.
  await page.route("**/panel/api/schema", async (route) => {
    const response = await route.fetch()
    const { artikel: _, ...templates } = (await response.json()).templates
    await route.fulfill({ response, json: { ...(await response.json()), templates } })
  })

  await logIn(page, site)
  await expect(title(page)).toHaveValue("Neues vom Hafen")
  await expect(kind).not.toHaveValue("artikel")
  await create(page).click()
  await expect(page.getByRole("region", { name: "Formular" }).getByRole("heading", { name: "Neues vom Hafen" })).toBeVisible()
})
