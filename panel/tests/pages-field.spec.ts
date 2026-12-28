import { execFile } from "node:child_process"
import { resolve } from "node:path"
import { promisify } from "node:util"
import type { Page } from "@playwright/test"
import { EMAIL, expect, KONTAKT, KURS, PASSWORD, type Site, test, unfold } from "./site.ts"

const HOME = "pg_01JFQ9H0ME0000000000000000"
const TERMINE = "pg_01JFQ9TERM0000000000000000"
const file = "content/termine/brotbackkurs/page.json"

const open = async (page: Page, site: Site) => {
  const schema = "releases/test/site/schema.php"
  const before = "Text::make('untertitel', 'Untertitel')"
  await site.write(schema, (await site.read(schema)).replace(before, `\\Leporello\\Schema\\Pages::make('ziele', 'Gehört zu')->of('seite')->max(3), ${before}`))
  await promisify(execFile)(process.env.PHP ?? "php", [resolve(import.meta.dirname, "../../bin/leporello"), "build"], { cwd: site.root })
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await unfold(page)
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: "Brotbackkurs" }).click()
  const field = page.getByRole("group", { name: "Gehört zu" })
  await expect(field).toBeVisible()
  return field
}

const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(page.getByRole("status").filter({ has: page.locator(".dot") })).toContainText("online")
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    for (const keyboard of [true, false]) {
      test(`choose and move three Pages by ${keyboard ? "keyboard" : "mouse"}`, async ({ page, site }) => {
        const field = await open(page, site)
        const add = field.getByRole("button", { name: "Seite hinzufügen" })
        const search = field.getByRole("combobox")
        const shots = process.env.LEPORELLO_SHOTS
        const theme = keyboard ? "light" : "dark"
        await page.emulateMedia({ colorScheme: theme })
        await add.focus()
        const start = Date.now()
        if (keyboard) await page.keyboard.press("Enter")
        else await add.click()
        await expect(search).toBeFocused()
        await expect(field.getByRole("option")).toHaveCount(3)
        if (shots !== undefined) await page.screenshot({ path: `${shots}/search-${width}-${theme}.png` })
        for (const word of ["Kontakt", "Termine", "Möwe"]) {
          if (keyboard) {
            await page.keyboard.type(word.slice(0, 3))
            await page.keyboard.press("Enter")
          } else await field.getByRole("option", { name: new RegExp(word) }).click()
        }
        await expect(field.getByRole("button", { name: /entfernen/ })).toHaveCount(3)
        if (shots !== undefined) {
          console.log(`Three Pages in ${Date.now() - start} ms`)
          await page.screenshot({ path: `${shots}/tokens-${width}-${theme}.png` })
        }
        const move = field.getByRole("button", { name: /verschieben/ })
        if (keyboard) await move.first().press("ArrowRight")
        else {
          const from = await move.first().boundingBox()
          const to = await move.nth(1).boundingBox()
          if (from === null || to === null) throw new Error("Missing drag handle")
          await page.mouse.move(from.x + 10, from.y + 10)
          await page.mouse.down()
          await page.mouse.move(to.x + 10, to.y + 10, { steps: 12 })
          await page.mouse.up()
        }
        await expect(move.first()).toHaveAccessibleName("Termine verschieben")
        await publish(page)
        expect(JSON.parse(await site.read(file)).fields.ziele).toEqual([TERMINE, KONTAKT, HOME])
      })
    }

    test("a conflict shows the titles on both sides", async ({ page, site }) => {
      const field = await open(page, site)
      await site.publishAsColleague(KURS, { ziele: [null, [TERMINE, HOME]] })
      await field.getByRole("button", { name: "Seite hinzufügen" }).click()
      await field.getByRole("option", { name: /Kontakt/ }).click()
      const conflict = page.getByRole("radiogroup", { name: "Gehört zu" })
      await expect(conflict.getByRole("radio", { name: /Diese Fassung/ })).toContainText("Termine, Backstube Möwe")
      await expect(conflict.getByRole("radio", { name: /Meine Fassung/ })).toContainText("Kontakt")
      await expect(conflict).not.toContainText("pg_")
    })

    test("deleted, offline and disallowed Pages stay removable and never block saving", async ({ page, site }) => {
      const kontakt = JSON.parse(await site.read("content/kontakt/page.json"))
      kontakt.status = "draft"
      await site.write("content/kontakt/page.json", JSON.stringify(kontakt))
      const course = JSON.parse(await site.read(file))
      course.fields.ziele = [KONTAKT, "pg_01JFQ9ABSCHN1TTE0000000000", "pg_01JFQ9FEST0000000000000000"]
      await site.write(file, JSON.stringify(course))
      const field = await open(page, site)
      await expect(field).toContainText("Nicht online")
      await expect(field).toContainText("Nicht mehr erlaubt")
      await field.getByRole("button", { name: "Seite gelöscht entfernen" }).click()
      await field.getByRole("button", { name: "Seite hinzufügen" }).click()
      await expect(field.getByRole("option")).toHaveCount(2)
      await page.keyboard.press("Escape")
      await publish(page)
      expect(JSON.parse(await site.read(file)).fields.ziele).toEqual(course.fields.ziele.slice(0, 2))
    })
  })
}
