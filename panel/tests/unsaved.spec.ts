import type { Page } from "@playwright/test"
import { EMAIL, expect, KURS, PASSWORD, type Site, test } from "./site.ts"

// "Gespeichert" is true, and the notice that something unsaved is back shows only when something was
// unsaved. What the server does not hold yet stays in the browser; what it took is dropped there.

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
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: title }).click()
  await expect(page.getByRole("region", { name: "Formular" })).toBeVisible()
}

const titel = (page: Page) => page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const back = (page: Page) => page.getByText(/ist wieder da|sind wieder da/)

const draftTitle = (page: Page) =>
  page.evaluate(async (id) => {
    const body: { changeSet: { changes: ReadonlyArray<{ field: string; after: unknown }> } | null } = await (await fetch(`/panel/api/pages/${id}`)).json()
    return body.changeSet?.changes.find((change) => change.field === "title")?.after
  }, KURS)

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("the bar does not say Gespeichert while a value waits in the browser", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      await page.getByRole("textbox", { name: "Raum", exact: true }).fill("Hafenspeicher")
      await expect(status(page)).toContainText("Gespeichert")

      // A required title can't be empty, so the server never gets this one.
      await titel(page).fill("")
      await titel(page).blur()

      await expect(status(page)).toContainText("Noch nicht alles gespeichert")
      await expect(status(page)).not.toContainText("Gespeichert")
    })
  })
}

test("a save that arrives after the person left the Page leaves nothing behind to bring back", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  const held = Promise.withResolvers<void>()
  await page.route(`**/panel/api/pages/${KURS}/change-set`, async (route) => {
    if (route.request().method() === "PUT") await held.promise
    await route.continue()
  })
  await titel(page).fill("Brotbackkurs am Hafen")
  const answered = page.waitForResponse((response) => response.request().method() === "PUT" && response.url().endsWith("/change-set"))
  await openPage(page, "Kontakt")
  held.resolve()
  await answered
  await expect.poll(() => draftTitle(page)).toBe("Brotbackkurs am Hafen")
  await page.unrouteAll({ behavior: "wait" })

  // The person goes on in another browser.
  const csrf = await page.evaluate(async () => {
    const body: { csrf: string } = await (await fetch("/panel/api/session")).json()
    return body.csrf
  })
  await page.evaluate(
    async ([id, token]) => {
      const { changeSet }: { changeSet: { id: string; rev: number } } = await (await fetch(`/panel/api/pages/${id}/change-set`)).json()
      await fetch(`/panel/api/pages/${id}/change-set`, {
        method: "PUT",
        headers: { "Content-Type": "application/json", "X-Leporello-Csrf": token ?? "" },
        body: JSON.stringify({ changeSet: changeSet.id, rev: changeSet.rev, changes: [{ field: "title", after: "Brotbackkurs im Winter" }] }),
      })
    },
    [KURS, csrf],
  )

  await openPage(page, "Brotbackkurs")
  await expect(titel(page)).toHaveValue("Brotbackkurs im Winter")
  await expect(back(page)).toHaveCount(0)
})

test("an edit goes to the server when the browser's back button leaves the Page", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Kontakt")
  await openPage(page, "Brotbackkurs")
  await titel(page).fill("Brotbackkurs am Hafen")
  await page.goBack()
  await expect.poll(() => draftTitle(page)).toBe("Brotbackkurs am Hafen")

  await openPage(page, "Brotbackkurs")
  await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")
  await expect(back(page)).toHaveCount(0)
})

test("a Translation the server holds does not come back as unsaved after a reload", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  await page.getByRole("group", { name: "Sprache der Seite" }).getByRole("button", { name: "Englisch" }).click()
  const title = page.getByRole("region", { name: "Formular" }).getByRole("textbox", { name: "Titel (Englisch)", exact: true })
  await title.fill("Bread class")
  await page.reload()

  await expect(status(page)).toContainText("Gespeichert")
  await expect(back(page)).toHaveCount(0)
})
