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

test("two tabs on different sets with same rev",async({page,site})=>{
 await logIn(page,site)
 await openPage(page,"Brotbackkurs")
 await titel(page).fill("As reviewed")
 await expect.poll(()=>draftTitle(page)).toBe("As reviewed")
 const other=await page.context().newPage()
 await other.goto(page.url())
 await expect(titel(other)).toHaveValue("As reviewed")
 await titel(other).fill('Brotbackkurs')
 await expect.poll(()=>draftTitle(other)).toBeUndefined()
 await titel(other).fill("New unpublished edit")
 await expect.poll(()=>draftTitle(other)).toBe("New unpublished edit")
 console.log('TAB A sees',await titel(page).inputValue(),'B sees',await titel(other).inputValue())
 await page.getByRole('button',{name:'Veröffentlichen'}).click()
 await expect(status(page)).toContainText('Veröffentlicht.')
 console.log('A published live',JSON.parse(await site.read('content/termine/brotbackkurs/page.json')).fields.title)
})
