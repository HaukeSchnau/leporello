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

test("unsaved value after logout",async({page,site})=>{
 await logIn(page,site)
 await openPage(page,"Brotbackkurs")
 const email=page.getByRole('region',{name:'Formular'}).getByLabel("E-Mail", {exact:true})
 await email.fill('confidential-rough-copy')
 await email.blur()
 await expect(status(page)).toContainText('Noch nicht alles gespeichert')
 await page.getByRole('button',{name:'Abmelden'}).click()
 await expect(page.getByRole("button",{name:"Anmelden",exact:true})).toBeVisible()
 console.log('AFTER LOGOUT',await page.evaluate(()=>Object.entries(localStorage).filter(([k])=>k.startsWith('leporello.unsaved.')).map(([_,v])=>v)))
 await logIn(page,site)
 await openPage(page,"Brotbackkurs")
 console.log('RESTORED AFTER LOGIN',await email.inputValue())
})
