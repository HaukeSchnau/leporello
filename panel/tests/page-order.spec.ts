import { mkdir } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, go, KONTAKT, openSettings, PASSWORD, type Site, test, tree, unfold } from "./site.ts"

// The list of Pages: a handle moves a Page among its siblings, and the new order is online at once.

const rail = tree
/** The titles of the Pages in the list, from top to bottom. */
const titles = (page: Page) => rail(page).locator('a[href^="#/seiten/pg_"]')
const handle = (page: Page, title: string) => rail(page).getByRole("button", { name: `${title} verschieben`, exact: true })
const row = (page: Page, title: string) => rail(page).getByRole("link", { name: title, exact: true })
const announced = (page: Page, text: string) => expect(page.getByText(text, { exact: true })).toBeAttached()
const moved = (page: Page) => rail(page).locator(".ri-moved")

const START = ["StartseiteBackstube Möwe – Brot & Kuchen", "Neu in der Backstube", "Über die Backstube", "Kontakt", "Stollen", "Termine"]

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await go(page, "Seiten")
  await expect(titles(page).first()).toBeVisible()
}

/** Where the website's menu leads, in order. */
const menu = async (page: Page, site: Site) => [...(await (await page.request.get(`${site.url}/kontakt/`)).text()).split("</nav>")[0]!.matchAll(/<a href="([^"]*)"/g)].map((match) => match[1])

const boxOf = async (page: Page, title: string) => {
  const box = await row(page, title).boundingBox()
  if (box === null) throw new Error(`${title} is not on the screen`)
  return box
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("dragging a Page puts it online in its new place at once, and Escape leaves it where it was", async ({ page, site }) => {
      await logIn(page, site)
      await expect(titles(page)).toHaveText(START)
      const before = await menu(page, site)

      await row(page, "Termine").hover()
      const from = await handle(page, "Termine").boundingBox()
      const to = await boxOf(page, "Neu in der Backstube")
      if (from === null) throw new Error("The handle is not on the screen")
      await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2)
      await page.mouse.down()
      await page.mouse.move(from.x + from.width / 2, from.y - 20, { steps: 5 })
      await page.mouse.move(from.x + from.width / 2, to.y + 2, { steps: 15 })
      await announced(page, "„Termine“ ist jetzt an Stelle 1.")
      await page.mouse.up()

      await expect(moved(page)).toContainText("„Termine“ steht jetzt an Stelle 1. Das ist schon online.")
      await expect(moved(page)).toBeInViewport()
      const after = ["StartseiteBackstube Möwe – Brot & Kuchen", "Termine", "Neu in der Backstube", "Über die Backstube", "Kontakt", "Stollen"]
      await expect(titles(page)).toHaveText(after)
      expect(await menu(page, site)).toEqual(["/", "/termine/", "/aktuelles/", "/backstube/", "/kontakt/", "/stollen/"])
      await page.reload()
      await expect(titles(page)).toHaveText(after)

      await handle(page, "Kontakt").focus()
      await page.keyboard.press("Space")
      await announced(page, "„Kontakt“ ist jetzt an Stelle 4.")
      // dnd-kit hears no key in the first milliseconds after the lift.
      await page.waitForTimeout(100)
      await page.keyboard.press("Escape")
      await announced(page, "Verschieben abgebrochen. „Kontakt“ bleibt, wo sie war.")
      await expect(titles(page)).toHaveText(after)
      expect(before).toEqual(["/", "/aktuelles/", "/backstube/", "/kontakt/", "/stollen/", "/termine/"])
    })

    test("a Page moves by keyboard, a screen reader hears where it went, and Rückgängig puts it back", async ({ page, site }) => {
      await logIn(page, site)
      await handle(page, "Kontakt").focus()
      await expect(handle(page, "Kontakt")).toHaveCSS("opacity", "1")
      await page.keyboard.press("Space")
      await announced(page, "„Kontakt“ ist jetzt an Stelle 3.")
      // dnd-kit hears no arrow key in the first milliseconds after the lift.
      await page.waitForTimeout(100)
      await page.keyboard.press("ArrowUp")
      await announced(page, "„Kontakt“ ist jetzt an Stelle 2.")
      await page.keyboard.press("Space")
      await announced(page, "„Kontakt“ an Stelle 2 abgelegt.")

      await expect(moved(page)).toContainText("„Kontakt“ steht jetzt an Stelle 2.")
      await expect(titles(page)).toHaveText(["StartseiteBackstube Möwe – Brot & Kuchen", "Neu in der Backstube", "Kontakt", "Über die Backstube", "Stollen", "Termine"])
      await expect(handle(page, "Kontakt")).toBeFocused()

      await moved(page).getByRole("button", { name: "Rückgängig" }).click()
      await expect(moved(page)).toHaveText("Die Reihenfolge ist wieder wie vorher.")
      await expect(titles(page)).toHaveText(START)
      expect(await menu(page, site)).toEqual(["/", "/aktuelles/", "/backstube/", "/kontakt/", "/stollen/", "/termine/"])
    })

    test("a folder without a Page of its own is named above its Pages", async ({ page, site }) => {
      await mkdir(join(site.root, "content/publications/anna"), { recursive: true })
      await site.write("content/publications/anna/page.json", JSON.stringify({ format: 2, id: "pg_01JFQ9ANNA000000000000000A", template: "seite", status: "listed", fields: { title: "Annas Brotbuch" } }))
      await logIn(page, site)

      await expect(row(page, "Annas Brotbuch")).toHaveCount(0)
      await rail(page).getByRole("button", { name: "1 Seite in „publications“" }).click()
      const folder = rail(page).getByRole("listitem").filter({ has: page.getByText("publications", { exact: true }) })
      await expect(folder.getByRole("link")).toHaveText(["Annas Brotbuch", "+ Neue Seite unter „publications“"])
      await expect(rail(page).getByRole("link", { name: "publications", exact: true })).toHaveCount(0)
      await expect(titles(page)).toHaveText([...START.slice(0, 4), "Annas Brotbuch", ...START.slice(4)])
      const [name, below] = [await rail(page).getByRole("button", { name: "in „publications“" }).evaluate((element) => getComputedStyle(element).paddingInlineStart), await row(page, "Annas Brotbuch").evaluate((element) => getComputedStyle(element).paddingInlineStart)]
      expect(Number.parseInt(below)).toBeGreaterThan(Number.parseInt(name))
    })

    test("an order made on an old list changes nothing and shows the list as it is now", async ({ page, site }) => {
      const lists: Array<string> = []
      page.on("request", (request) => request.url().endsWith("/panel/api/pages") && lists.push(request.method()))
      await logIn(page, site)
      await mkdir(join(site.root, "content/anfahrt"))
      await site.write("content/anfahrt/page.json", JSON.stringify({ format: 2, id: "pg_01JFQ9ANFAHRT0000000000000", template: "seite", status: "listed", fields: { title: "Anfahrt" } }))

      await handle(page, "Kontakt").focus()
      await page.keyboard.press("Space")
      await announced(page, "„Kontakt“ ist jetzt an Stelle 3.")
      await page.waitForTimeout(100)
      await page.keyboard.press("ArrowUp")
      await announced(page, "„Kontakt“ ist jetzt an Stelle 2.")
      await page.keyboard.press("Space")

      await expect(moved(page)).toContainText("Inzwischen gibt es hier andere Seiten.")
      await expect(titles(page)).toHaveText([...START.slice(0, 2), "Anfahrt", ...START.slice(2)])
      expect(lists, "One list while the panel opens, and one after the refused order.").toEqual(["GET", "GET"])
      expect(JSON.parse(await site.read("content/kontakt/page.json"))).toMatchObject({ id: KONTAKT })
      expect(await site.read("content/kontakt/page.json")).not.toContain("sort")
    })
  })
}

test("a sorted Page can be deleted", async ({ page, site }) => {
  await site.publishAsColleague(KONTAKT, { $sort: [null, 1] })
  await logIn(page, site)
  await row(page, "Kontakt").click()
  await openSettings(page)
  await page.getByRole("button", { name: "Seite löschen" }).click()
  await expect(page.getByText("Online, soll gelöscht werden")).toBeVisible()
  await page.getByRole("button", { name: "Seite löschen" }).click()
  await expect(page.getByText("ist gelöscht und liegt im Papierkorb.")).toBeVisible()
  expect((await page.request.get(`${site.url}/kontakt/`)).status()).toBe(410)
})

test("a Page passes one sibling per key press, however many child Pages either has", async ({ page, site }) => {
  for (const [folder, id, title] of [["a", "A", "Advent"], ["b", "B", "Bier"], ["c", "C", "Christstollen"], ["d", "D", "Dinkel"]] as const) {
    await mkdir(join(site.root, `content/termine/${folder}`))
    await site.write(`content/termine/${folder}/page.json`, JSON.stringify({ format: 2, id: `pg_01JFQ9K1ND000000000000000${id}`, template: "seite", status: "listed", fields: { title } }))
  }
  await logIn(page, site)
  await unfold(page)
  await handle(page, "Termine").focus()
  await page.keyboard.press("Space")
  await announced(page, "„Termine“ ist jetzt an Stelle 5.")
  await page.waitForTimeout(100)
  for (const place of [4, 3, 2]) {
    await page.keyboard.press("ArrowUp")
    await announced(page, `„Termine“ ist jetzt an Stelle ${place}.`)
  }
  await page.keyboard.press("ArrowDown")
  await announced(page, "„Termine“ ist jetzt an Stelle 3.")
  await page.keyboard.press("Space")
  await expect(moved(page)).toContainText("„Termine“ steht jetzt an Stelle 3.")

  await handle(page, "Stollen").focus()
  await page.keyboard.press("Space")
  await announced(page, "„Stollen“ ist jetzt an Stelle 5.")
  await page.waitForTimeout(100)
  await page.keyboard.press("ArrowUp")
  await announced(page, "„Stollen“ ist jetzt an Stelle 4.")
  await page.keyboard.press("ArrowUp")
  await announced(page, "„Stollen“ ist jetzt an Stelle 3.")
  await page.keyboard.press("Escape")
})

test("a handle shows where the mouse is, and there is none on the start page or on a Page alone in its folder", async ({ page, site }) => {
  await logIn(page, site)
  await expect(handle(page, "Startseite")).toHaveCount(0)
  await unfold(page)
  await expect(row(page, "Brotbackkurs")).toBeVisible()
  await expect(handle(page, "Brotbackkurs")).toHaveCount(0)
  await expect(handle(page, "Kontakt")).toHaveCSS("opacity", "0")
  await row(page, "Kontakt").hover()
  await expect(handle(page, "Kontakt")).toHaveCSS("opacity", "1")
  await expect(handle(page, "Stollen")).toHaveCSS("opacity", "0")
})

test.describe("on a touch screen", () => {
  test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true })

  test("every handle shows, a fingertip high", async ({ page, site }) => {
    await logIn(page, site)
    await expect(handle(page, "Kontakt")).toHaveCSS("opacity", "1")
    const box = await handle(page, "Kontakt").boundingBox()
    expect(Math.min(box?.width ?? 0, box?.height ?? 0)).toBeGreaterThanOrEqual(44)
  })
})
