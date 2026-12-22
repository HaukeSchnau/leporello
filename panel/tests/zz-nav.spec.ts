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

test("slow first request after opening the next Page",async({page,site})=>{
 await logIn(page,site)
 const hold=Promise.withResolvers<void>(), started=Promise.withResolvers<void>()
 await page.route('**/panel/api/pages/'+KURS,async route=>{started.resolve(); await hold.promise;await route.continue()})
 const rail=page.getByRole('navigation',{name:'Seiten'})
 await rail.getByRole('link',{name:'Brotbackkurs'}).click()
 await started.promise
 await rail.getByRole('link',{name:'Kontakt'}).click()
 await expect(titel(page)).toHaveValue("Kontakt")
 hold.resolve()
 await expect(titel(page)).toHaveValue("Brotbackkurs")
 console.log('URL',page.url(),'TITLE',await page.locator('.bar-page').textContent(),'FORM',await titel(page).inputValue())
 await titel(page).fill('Updated Contact')
 const put=page.waitForRequest(r=>r.method()==='PUT')
 await titel(page).blur()
 console.log('PUT',(await put).url())
})
