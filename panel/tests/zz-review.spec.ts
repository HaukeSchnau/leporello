import type { Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test } from "./site.ts"

// Variant and Tone in the fields card: the choices the Section's type offers, the Tones as swatches
// from the Schema dump. The fixture's "Über die Backstube" holds a hero (two Variants, both Tones),
// opening hours (one Variant, both Tones) and a text (two Variants, only the Tone Hell).

const BACKSTUBE = "pg_01JFQ9ABSCHN1TTE0000000000"
const HERO = "se_01JFQA0HER0000000000000000"
const ZEITEN = "se_01JFQA0ZTS0000000000000000"
const CONTENT = "content/backstube/page.json"

const openBackstube = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: "Über die Backstube" }).click()
}

const select = (page: Page, position: number) =>
  page
    .getByRole("navigation", { name: "Abschnitte" })
    .getByRole("button", { name: new RegExp(`^Abschnitt ${position}:`) })
    .click()
const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const variants = (page: Page) => card(page).getByRole("radiogroup", { name: "Darstellung" })
const tones = (page: Page) => card(page).getByRole("radiogroup", { name: "Hintergrund" })
const onPage = (page: Page, section: string) => page.frameLocator('iframe[title="Vorschau der Seite"]').locator(`[data-section="inhalt/${section}"]`)
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })

const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen" }).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
}

/** The Changes of the Change log's entry `seq`. */
const logged = async (site: Site, seq: number) => JSON.parse(await site.read(`content/.changes/log/0000/${String(seq).padStart(8, "0")}.json`)).changes

const live = async (site: Site, id: string) => {
  const sections: ReadonlyArray<{ readonly id: string; readonly variant: string; readonly tone: string }> = JSON.parse(await site.read(CONTENT)).fields.inhalt
  const section = sections.find((candidate) => candidate.id === id)
  return [section?.variant, section?.tone]
}

/** The hero's Variant as an older Schema offered it, which the Schema no longer declares. */
const withOldVariant = async (site: Site) => site.write(CONTENT, (await site.read(CONTENT)).replace('"variant": "geteilt"', '"variant": "vollbild"'))

test.use({viewport:{width:390,height:844},hasTouch:true,isMobile:true})
test("conflict then undo",async({page,site})=>{
 await openBackstube(page,site)
 await select(page,1)
 const title=card(page).getByRole('textbox',{name:'Überschrift (Pflichtfeld)',exact:true})
 await title.fill('Mine')
 console.log('BAR',await status(page).textContent(),'SERVER',await page.evaluate(async(id)=>(await (await fetch('/panel/api/pages/'+id)).json()).changeSet,BACKSTUBE))
 await expect(onPage(page,HERO)).toContainText('Mine')
 await tones(page).getByRole('radio',{name:'Hell'}).check()
 await expect(onPage(page,HERO)).toHaveAttribute('data-tone','hell')
 await site.publishAsColleague(BACKSTUBE,{['inhalt/'+HERO+'/titel']:['Brot vom Hafen','Theirs']})
 await page.getByRole('button',{name:'Veröffentlichen'}).click()
 await page.getByRole('radio',{name:/Diese Fassung behalten/}).click()
 await page.getByRole('button',{name:'Übernehmen',exact:true}).click()
 await expect(title).toHaveValue('Theirs')
 console.log('CHOSEN',await title.inputValue(),await status(page).textContent())
 await page.keyboard.press('Control+z')
 console.log('UNDO',await title.inputValue(),await status(page).textContent())
 await publish(page)
 console.log('LIVE',JSON.parse(await site.read(CONTENT)).fields.inhalt[0])
})
