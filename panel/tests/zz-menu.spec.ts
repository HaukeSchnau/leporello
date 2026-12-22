import type { Locator, Page } from "@playwright/test"
import { ARTIKEL, EMAIL, expect, KURS, PASSWORD, type Site, test } from "./site.ts"

// Rich text in the Formular: one TipTap editor per Field, limited to what the Field allows.

const open = async (page: Page, site: Site, title: string) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: title }).click()
  return page.getByRole("region", { name: "Formular" })
}

const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const saved = (page: Page) => expect(status(page)).toContainText("Gespeichert")
const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen" }).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
}

/** The `after` of a Field in the editing Change set. */
const after = (page: Page, id: string, field: string) =>
  page.evaluate(
    async ([id, field]) => {
      const response = await fetch(`/panel/api/pages/${id}`)
      const body: { changeSet: { changes: ReadonlyArray<{ field: string; after: unknown }> } | null } = await response.json()
      return body.changeSet?.changes.find((change) => change.field === field)?.after
    },
    [id, field] as const,
  )

const live = async (site: Site, path: string): Promise<Record<string, unknown>> => JSON.parse(await site.read(`content/${path}/page.json`)).fields

/** Pastes as the browser does from another program: HTML and its plain text on the clipboard. */
const paste = (editor: Locator, html: string, text: string) =>
  editor.evaluate(
    (element, [html, text]) => {
      const data = new DataTransfer()
      data.setData("text/html", html)
      data.setData("text/plain", text)
      element.dispatchEvent(new ClipboardEvent("paste", { clipboardData: data, bubbles: true, cancelable: true }))
    },
    [html, text] as const,
  )

const clear = async (page: Page, editor: Locator) => {
  await editor.click()
  await page.keyboard.press("ControlOrMeta+a")
  await page.keyboard.press("Delete")
}

const text = (value: string, ...marks: ReadonlyArray<object>) => (marks.length === 0 ? { type: "text", text: value } : { type: "text", marks, text: value })
const paragraph = (...content: ReadonlyArray<object>) => (content.length === 0 ? { type: "paragraph" } : { type: "paragraph", content })
const heading = (level: number, value: string) => ({ type: "heading", attrs: { level }, content: [text(value)] })

const EM = /^em_[0-9A-HJKMNP-TV-Z]{26}$/
const ulidTime = (id: string) => [...id.slice(3, 13)].reduce((ms, char) => ms * 32 + "0123456789ABCDEFGHJKMNPQRSTVWXYZ".indexOf(char), 0)

test.use({viewport:{width:390,height:844},hasTouch:true,isMobile:true})
test("mobile insert menu",async({page,site})=>{
 const form=await open(page,site,'Neu in der Backstube')
 const button=form.getByRole('button',{name:'Einfügen'})
 await button.focus()
 await page.keyboard.press('Enter')
 const menu=form.getByRole('menu')
 await expect(menu).toBeVisible()
 console.log('menu',await menu.ariaSnapshot(),await menu.getByRole('menuitem').evaluateAll(all=>all.map(x=>[x.textContent,x.getBoundingClientRect().height,x.getBoundingClientRect().right])))
 console.log('focus after enter',await page.evaluate(()=>document.activeElement?.textContent?.slice(0,20)))
 await page.keyboard.press('ArrowDown')
 console.log('focus after arrow',await page.evaluate(()=>document.activeElement?.textContent?.slice(0,20)))
 await page.keyboard.press('Escape')
 console.log('visible after escape',await menu.isVisible())
})
