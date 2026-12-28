import { readdir } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, newPage, openPage, PASSWORD, type Site, test } from "./site.ts"

// A photo and what it shows, in one go: where a Field requires alt text, the person describes the photo
// right under it, as part of the Page's draft. On the starter Site, whose Titelbild requires it. With
// LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

test.use({ fixture: "starter" })

const HOME = "content/home/page.json"
const DESCRIPTION = "Drei runde Dinkelbrote auf einem Holzbrett"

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
  await expect(formular(page)).toBeVisible()
}

const formular = (page: Page) => page.getByRole("region", { name: "Formular" })
const bild = (page: Page) => formular(page).getByRole("group", { name: /^Bild/ })
const description = (page: Page) => bild(page).getByRole("textbox", { name: "Beschreibung (Pflichtfeld)" })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const publishButton = (page: Page) => page.getByRole("button", { name: "Veröffentlichen", exact: true })

const openTitelbild = async (page: Page) => {
  await open(page, "Backstube Möwe")
  await page.getByRole("button", { name: /^Abschnitt 1: Titelbild/ }).click()
  await expect(bild(page)).toBeVisible()
}

const live = async (site: Site) => {
  const page: { fields: { inhalt: ReadonlyArray<{ fields: { bild: string } }> } } = JSON.parse(await site.read(HOME))
  return page.fields.inhalt[0]?.fields.bild ?? ""
}
const alt = async (site: Site, file: string): Promise<string | null> => JSON.parse(await site.read(`media/${file}/media.json`)).fields.alt
const logged = async (site: Site) => (await readdir(join(site.root, "content/.changes/log/0000"))).length

const shot = async (page: Page, name: string, width: number) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots !== undefined) await page.screenshot({ path: `${shots}/${name}-${width}.png` })
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("one Veröffentlichen puts a photo and its description online, and Rückgängig takes both back", async ({ page, site }) => {
      await logIn(page, site)
      await openTitelbild(page)
      const before = await live(site)
      await bild(page).getByLabel("Foto hochladen").setInputFiles(await site.photo("dinkelbrot.jpg", 1200, 800))

      await expect(description(page)).toBeVisible()
      await expect(bild(page).getByRole("alert")).toContainText("Bitte beschreib das Foto kurz.")
      await expect(status(page)).toContainText("Noch nicht alles gespeichert")
      await description(page).scrollIntoViewIfNeeded()
      await shot(page, "photo-missing", width)

      await description(page).fill(DESCRIPTION)
      await expect(bild(page).getByRole("alert")).toHaveCount(0)
      await expect(status(page)).toContainText("Gespeichert: 2 Änderungen")
      await expect(status(page)).toContainText("Gespeichert")
      // The page preview shows the photo with its description before it is online.
      await expect(page.frameLocator(".seite-frame").getByRole("img", { name: DESCRIPTION })).toBeVisible()
      await shot(page, "photo-described", width)

      const entries = await logged(site).catch(() => 0)
      await publishButton(page).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      const file = await live(site)
      expect(file).not.toBe(before)
      expect(await alt(site, file)).toBe(DESCRIPTION)
      // The upload itself is in the log already; the photo and its description are one entry.
      expect(await logged(site)).toBe(entries + 1)
      expect(await (await fetch(site.url)).text()).toContain(`alt="${DESCRIPTION}"`)
      // Once online, it stands where it can be changed.
      await expect(description(page)).toHaveValue(DESCRIPTION)

      await page.getByRole("button", { name: /^Letzte Änderung(en)? zurücknehmen$/ }).click()
      const asks = page.getByRole("dialog", { name: /^Letzte Änderung(en)? zurücknehmen\?$/ })
      await expect(asks.getByRole("listitem")).toHaveText([/^Bild im Abschnitt „.+“: Foto ohne Titel statt „dinkelbrot“$/, `Beschreibung beim Foto „dinkelbrot“: jetzt leer, vorher „${DESCRIPTION}“`])
      await shot(page, "revert-asks", width)
      await asks.getByRole("button", { name: "Ja, zurücknehmen" }).click()
      await expect(status(page)).toContainText("Zurückgenommen.")
      expect(await live(site)).toBe(before)
      expect(await alt(site, file)).toBeNull()
    })
  })
}

test("Schritt zurück takes back the description, then the photo, and an emptied description never goes online", async ({ page, site }) => {
  await logIn(page, site)
  await openTitelbild(page)
  await bild(page).getByLabel("Foto hochladen").setInputFiles(await site.photo("dinkelbrot.jpg", 1200, 800))
  await description(page).fill(DESCRIPTION)
  await description(page).blur()
  await expect(status(page)).toContainText("Gespeichert")
  const saves: Array<string> = []
  page.on("request", (request) => request.method() === "PUT" && saves.push(request.url()))

  await description(page).fill("")
  await expect(bild(page).getByRole("alert")).toContainText("Bitte beschreib das Foto kurz.")
  await description(page).blur()
  await page.waitForTimeout(1500)
  expect(saves.length, "A refused value is not sent over and over.").toBeLessThanOrEqual(1)

  const back = page.getByRole("button", { name: "Schritt zurück" })
  await back.click()
  await expect(description(page)).toHaveValue(DESCRIPTION)
  await back.click()
  await expect(description(page)).toHaveValue("")
  await back.click()
  await expect(bild(page)).not.toContainText("dinkelbrot")
  await expect(status(page)).toHaveText("Online")
})

test("a description typed while the server still refuses the photo without one goes out with it", async ({ page, site }) => {
  await logIn(page, site)
  await openTitelbild(page)
  let answer = () => {}
  const typed = new Promise<void>((resolve) => (answer = resolve))
  const saves: Array<number> = []
  await page.route(/\/panel\/api\/pages\/[^/]+\/change-set$/, async (route) => {
    const response = await route.fetch()
    if (saves.push(response.status()) === 1) await typed
    await route.fulfill({ response })
  })
  await bild(page).getByLabel("Foto hochladen").setInputFiles(await site.photo("dinkelbrot.jpg", 1200, 800))
  await expect.poll(() => saves).toEqual([422])
  await description(page).fill(DESCRIPTION)
  await description(page).blur()
  answer()

  await expect(status(page)).toContainText("Gespeichert")
  await expect(publishButton(page)).toBeEnabled()
})

test("a photo and its description survive a reload, and a description without its photo stays out of the draft", async ({ page, site }) => {
  await logIn(page, site)
  await openTitelbild(page)
  await bild(page).getByLabel("Foto hochladen").setInputFiles(await site.photo("dinkelbrot.jpg", 1200, 800))
  await description(page).fill(DESCRIPTION)
  await expect(status(page)).toContainText("Gespeichert")
  await page.reload()
  await page.getByRole("button", { name: /^Abschnitt 1: Titelbild/ }).click()
  await expect(description(page)).toHaveValue(DESCRIPTION)
  await expect(status(page)).toContainText("2 Änderungen")

  await bild(page).getByRole("button", { name: "Entfernen" }).click()
  await expect(status(page)).toContainText("Gespeichert: 1 Änderung")
  await expect(status(page)).toContainText("Gespeichert")
  await publishButton(page).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
  await expect(page.getByText("sind wieder da")).toHaveCount(0)
})

test("a new Page goes online with its photo and the description, in one go", async ({ page, site }) => {
  await logIn(page, site)
  await newPage(page)
  await page.getByRole("textbox", { name: "Titel" }).fill("Osterbacken")
  await page.getByRole("button", { name: "Weiter" }).click()
  await page.getByRole("button", { name: "Abschnitt hinzufügen" }).click()
  await page.getByRole("menuitem", { name: /^Bild(?!reihe)/ }).click()
  await bild(page).getByLabel("Foto hochladen").setInputFiles(await site.photo("dinkelbrot.jpg", 1200, 800))
  await description(page).fill(DESCRIPTION)
  await expect(status(page)).toContainText("Gespeichert")
  await publishButton(page).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
  expect(await (await fetch(`${site.url}/osterbacken/`)).text()).toContain(`alt="${DESCRIPTION}"`)
})

test("a photo other Pages show says that its description changes there too", async ({ page, site }) => {
  await logIn(page, site)
  await open(page, "Brotbackkurs für Einsteiger")
  const files: { media: ReadonlyArray<{ title: string | null; alt: string | null; uses: ReadonlyArray<{ title: string }> }> } = await (await page.request.get(`${site.url}/panel/api/media`)).json()
  const elsewhere = files.media.find((file) => file.alt !== null && file.uses.length > 0 && !file.uses.some((use) => use.title === "Backstube Möwe"))
  test.skip(elsewhere === undefined, "The starter has no photo on another Page alone.")
  await openTitelbild(page)
  await bild(page).getByRole("button", { name: "Aus den Fotos wählen" }).click()
  await bild(page).getByRole("radio", { name: elsewhere?.title ?? elsewhere?.alt ?? "" }).click()
  await expect(description(page)).toHaveValue(elsewhere?.alt ?? "")
  await expect(bild(page)).toContainText("Gilt auch auf:")
  await expect(bild(page)).toContainText(elsewhere?.uses[0]?.title ?? "")
})

test("a press on a photo's button counts, though its description arrives in the middle of it", async ({ page, site }) => {
  await logIn(page, site)
  let arrive = () => {}
  const arrived = new Promise<void>((resolve) => (arrive = resolve))
  await page.route("**/panel/api/media", async (route) => {
    await arrived
    await route.continue()
  })
  await openTitelbild(page)
  await bild(page).getByRole("button", { name: "Aus den Fotos wählen" }).hover()
  await page.mouse.down()
  arrive()
  await expect(description(page)).not.toHaveValue("")
  await page.mouse.up()
  await expect(bild(page).getByRole("radiogroup", { name: "Fotos" })).toBeVisible()
})

test("a press on a photo's button counts, though the page beside it arrives in the middle of it", async ({ page, site }) => {
  await logIn(page, site)
  let arrive = () => {}
  const arrived = new Promise<void>((resolve) => (arrive = resolve))
  await page.route(/\/panel\/api\/pages\/[^/]+\/preview/, async (route) => {
    await arrived
    await route.continue()
  })
  await openTitelbild(page)
  await expect(description(page)).not.toHaveValue("")
  // As far down as the panel goes without its page, where the card had no room to be pinned.
  await page.evaluate(() => window.scrollTo({ top: document.body.scrollHeight, behavior: "instant" }))
  await bild(page).getByRole("button", { name: "Aus den Fotos wählen" }).hover()
  await page.mouse.down()
  arrive()
  const selected = page.frameLocator('iframe[title="Vorschau der Seite"]').locator("[data-selected]").first()
  // The page is there, and takes its place once the press is over.
  await expect(selected).toBeAttached()
  await page.mouse.up()
  await expect(selected).toBeVisible()
  await expect(bild(page).getByRole("radiogroup", { name: "Fotos" })).toBeVisible()
})

test("a press on a photo's button counts, though the page beside it scrolls to the photo", async ({ page, site }) => {
  await page.setViewportSize({ width: 1280, height: 460 })
  await logIn(page, site)
  await openTitelbild(page)
  await expect(description(page)).not.toHaveValue("")
  await page.waitForFunction(() => window.scrollY > 0)
  // At the page's very top the card isn't pinned yet, so scrolling the page moves it.
  await page.evaluate(() => window.scrollTo({ top: 0, behavior: "instant" }))
  const pick = bild(page).getByRole("button", { name: "Aus den Fotos wählen" })
  await pick.evaluate((button) => button.closest(".ws-card")?.scrollTo(0, 1000))
  await pick.hover()
  await page.mouse.down()
  await page.waitForTimeout(200)
  await page.mouse.up()
  await expect(bild(page).getByRole("radiogroup", { name: "Fotos" })).toBeVisible()
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(0)
})

for (const width of [1440, 390])
  test(`at ${width} px, choosing a photo shows the photos at once, and the wheel moves nothing else`, async ({ page, site }) => {
    await page.setViewportSize({ width, height: 600 })
    await logIn(page, site)
    await openTitelbild(page)
    const pick = bild(page).getByRole("button", { name: "Aus den Fotos wählen" })
    await pick.click()
    const window = page.getByRole("dialog", { name: "Aus den Fotos wählen" })
    await expect(window.getByRole("searchbox", { name: "Foto suchen" })).toBeFocused()
    await expect(window.getByRole("radio").first()).toBeInViewport({ ratio: 1 })
    await shot(page, "photo-window", width)
    const place = () => page.evaluate(() => [globalThis.scrollY, document.querySelector(".ws-card")?.scrollTop])
    const before = await place()
    const box = await window.boundingBox()
    await page.mouse.move((box?.x ?? 0) + 60, (box?.y ?? 0) + (box?.height ?? 0) / 2)
    for (let i = 0; i < 5; i++) await page.mouse.wheel(0, 600)
    await page.waitForTimeout(300)
    expect(await place()).toEqual(before)
    await window.getByRole("button", { name: "Abbrechen" }).click()
    await expect(window).toBeHidden()
    await expect(pick).toBeFocused()
  })

test("the wheel over the form leaves the page beside it where it is, also at the form's end", async ({ page, site }) => {
  await page.setViewportSize({ width: 1440, height: 500 })
  await logIn(page, site)
  await openTitelbild(page)
  await expect(description(page)).not.toHaveValue("")
  const card = page.locator(".ws-card")
  await card.evaluate((element) => element.scrollTo(0, element.scrollHeight))
  const before = await page.evaluate(() => window.scrollY)
  await card.hover()
  await page.mouse.wheel(0, 800)
  await page.waitForTimeout(300)
  expect(await page.evaluate(() => window.scrollY)).toBe(before)
})

test("while another photo is on its way, nothing is described that would be the one before", async ({ page, site }) => {
  await logIn(page, site)
  await openTitelbild(page)
  await expect(description(page)).not.toHaveValue("")
  const held = Promise.withResolvers<void>()
  await page.route("**/panel/api/media", async (route) => {
    if (route.request().method() === "PUT") await held.promise
    await route.fallback()
  })
  await bild(page).getByLabel("Foto hochladen").setInputFiles(await site.photo("dinkelbrot.jpg", 1200, 800))
  await expect(description(page)).toHaveCount(0)
  held.resolve()
  await expect(description(page)).toHaveValue("")
})
