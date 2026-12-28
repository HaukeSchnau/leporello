import { readFile } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, go, KONTAKT, KURS, openPage, PASSWORD, places, type Site, test } from "./site.ts"

// Small things that made people stop who had everything else: a deletion that only marked, an arrow that did nothing,
// a marked hit that was not chosen, a window without a way out.

const PREISLISTE = "md_01JFQD00000000000000000000"

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}

const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const status = (page: Page) => page.locator(".bar-status")
const publish = async (page: Page, says = "Veröffentlicht. Die Seite ist online.") => {
  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(status(page)).toContainText(says)
}
const pdf = async () => Buffer.concat([await readFile(join(import.meta.dirname, "../../tests/fixtures/media/flyer.pdf")), Buffer.from("\n\n\n")])

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test.describe("with Areas", () => {
      test.use({ fixture: "starter" })

      test("an event is deleted from its list after one question, and comes back with what was begun on it", async ({ page, site }) => {
        await logIn(page, site)
        await go(page, "Termine")
        const line = page.getByRole("main").getByRole("listitem").filter({ hasText: "Hoffest" })
        await line.getByRole("link").click()
        const title = card(page).getByRole("textbox", { name: "Titel (Pflichtfeld)" })
        const was = await title.inputValue()
        await title.fill("Hoffest im Regen")
        await expect(status(page)).toContainText("Gespeichert")
        const address = await page.locator("a.card-sub").getAttribute("href")
        await page.locator(".bar-back").click()

        await line.getByRole("button", { name: `„${was}“ löschen` }).click()
        const question = page.getByRole("dialog", { name: `Termin „${was}“ löschen?` })
        await expect(question).toContainText("auch was du hier geändert und noch nicht veröffentlicht hast")
        await question.getByRole("button", { name: "Termin löschen" }).click()
        await expect(page.getByText(`„${was}“ ist gelöscht und liegt im Papierkorb.`)).toBeVisible()
        await expect(line).toHaveCount(0)
        expect((await page.request.get(`${site.url}${address}`)).status()).toBe(410)

        await page.getByRole("button", { name: "Rückgängig" }).click()
        await expect(page.getByText(`„${was}“ ist wieder da.`)).toBeVisible()
        expect((await page.request.get(`${site.url}${address}`)).status()).toBe(200)
        await expect(line).toContainText("Geändert, noch nicht online")
        await page.getByRole("link", { name: "Ansehen", exact: true }).click()
        await expect(title).toHaveValue("Hoffest im Regen")
      })
    })

    test("the trash has no arrow, and says no word of what vanishes", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Kontakt")
      await card(page).getByRole("textbox", { name: "Titel (Pflichtfeld)" }).fill("Anfahrt")
      await expect(status(page)).toContainText("Gespeichert")
      await page.getByRole("button", { name: "Änderung verwerfen" }).click()
      const question = page.getByRole("dialog", { name: "Änderung verwerfen?" })
      await expect(question).toContainText("Deine Änderung kommt in den Papierkorb. Online bleibt alles so, wie es ist.")
      await question.getByRole("button", { name: "Verwerfen" }).click()
      await expect(page.getByText("Deine Änderungen sind verworfen.")).toBeVisible()
      await page.goto(`${site.url}/panel/#/papierkorb`)
      const trash = page.getByRole("region", { name: "Papierkorb" })
      await expect(trash.getByRole("listitem")).toContainText("Kontakt")
      expect(await trash.evaluate((element) => getComputedStyle(element, "::after").content)).toBe("none")
    })

    test("the hit that is marked is the one the link gets, and nothing is marked before anyone has typed", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      const text = card(page).getByRole("textbox", { name: /^Beschreibung/ }).first()
      await text.click()
      await card(page).getByRole("button", { name: "Link", exact: true }).first().click()
      const dialog = page.getByRole("dialog", { name: "Wohin führt der Link?" })
      await expect(dialog.getByRole("option").first()).toBeVisible()
      await expect(dialog.locator('[aria-selected="true"]')).toHaveCount(0)
      await dialog.getByRole("button", { name: "Link setzen" }).click()
      await expect(dialog.getByRole("alert")).toContainText("Wähl aus, wohin der Link führen soll.")

      await dialog.getByRole("combobox").fill("Kontakt")
      await expect(dialog.locator('[aria-selected="true"]')).toContainText("Kontakt")
      await dialog.getByRole("button", { name: "Link setzen" }).click()
      await expect(dialog).toHaveCount(0)
      await expect(card(page).locator(`.rt-body a[href*="${KONTAKT}"]`)).toHaveCount(1)
    })

    test("the history closes with Escape", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      await page.getByRole("button", { name: "Verlauf" }).click()
      await expect(page.getByRole("heading", { name: "Verlauf" })).toBeFocused()
      await page.keyboard.press("Escape")
      await expect(page.getByRole("heading", { name: "Verlauf" })).toHaveCount(0)
      await expect(card(page)).toBeVisible()
    })

    test("another version of a document is said before its title, and the old link leads to it", async ({ page, site }) => {
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/medien/${PREISLISTE}`)
      const file = page.getByRole("region", { name: "Datei" })
      const old = await file.getByRole("link", { name: "PDF öffnen" }).getAttribute("href")
      const stored = new URL(old ?? "", site.url).searchParams.get("name") ?? /\/([0-9a-f]{16})\//.exec(old ?? "")?.[1] ?? ""
      let answer = () => {}
      const held = new Promise<void>((resolve) => (answer = resolve))
      await page.route("**/panel/api/media/*/file*", async (route) => {
        if (route.request().method() === "PUT") await held
        await route.continue()
      })
      await file.locator("input[type=file]").setInputFiles({ name: "Preise 2027.pdf", mimeType: "application/pdf", buffer: await pdf() })
      await expect(file.getByRole("figure", { name: "Neue Fassung" }), "There is a sign of it at once.").toContainText("Neue Fassung, wird hochgeladen …")
      answer()
      await expect(file.getByRole("figure", { name: "Neue Fassung" })).toContainText("Preise 2027.pdf")
      await card(page).getByRole("textbox", { name: "Titel", exact: true }).fill("Preise 2027")
      await expect(status(page)).toContainText("Gespeichert")

      await page.goto(`${site.url}/panel/#/`)
      await expect(page.getByRole("list", { name: "Noch nicht online" }).getByRole("listitem")).toContainText("Neue Fassung der Datei · 1 weitere Änderung")
      await page.goto(`${site.url}/panel/#/medien/${PREISLISTE}`)
      await publish(page, "Die neue Fassung ist online.")
      await expect(file).toContainText("Wer noch einen alten Link hat, bekommt jetzt auch diese Fassung.")
      const link = await file.getByRole("link", { name: "Alten Link öffnen" }).getAttribute("href")
      expect(link).toContain(stored.slice(0, 16))
      expect((await (await page.request.get(`${site.url}${link}`)).body()).equals(await pdf())).toBe(true)
    })
  })
}

test("a time nobody has to give is not wrong because the day is missing, and an end says that it moved along", async ({ page, site }) => {
  const schema = "releases/test/site/schema.php"
  await site.write(schema, (await site.read(schema)).replace("Template::make('termin', 'Termin')->fields(", "Template::make('termin', 'Termin')->fields(Date::make('von', 'Von')->withTime(optional: true)->required(), Date::make('bis', 'Bis')->after('von'),"))
  const file = "content/termine/brotbackkurs/page.json"
  const content = JSON.parse(await site.read(file))
  await site.write(file, JSON.stringify({ ...content, fields: { ...content.fields, von: "2027-02-01", bis: "2027-02-02" } }))
  await logIn(page, site)
  await page.goto(`${site.url}/panel/#/seiten/${KURS}`)
  const [day, time] = [card(page).getByLabel(/^Von/).first(), card(page).getByLabel("Uhrzeit für „Von“")]
  await day.fill("2027-02-08")
  await expect(card(page).getByText("mit dem Beginn verschoben")).toBeVisible()
  await expect(status(page), "The person changed one thing.").toContainText("Gespeichert: 1 Änderung")

  await day.fill("")
  await day.blur()
  await expect(day).toHaveAttribute("aria-invalid", "true")
  await expect(time).toHaveAttribute("aria-invalid", "false")
})

test("the window of something in a text has a way out that leaves it as it was", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Neu in der Backstube")
  const text = card(page).getByRole("textbox", { name: "Text" })
  await text.click()
  const before = await text.innerText()
  await card(page).getByRole("button", { name: "Einfügen" }).first().click()
  await page.getByRole("menuitem", { name: "Hinweis" }).click()
  const dialog = page.getByRole("dialog", { name: "Hinweis" })
  await dialog.getByRole("textbox").first().fill("Bitte Schürze mitbringen")
  await dialog.getByRole("button", { name: "Abbrechen" }).click()
  await expect(dialog).toHaveCount(0)
  await expect.poll(() => text.innerText()).toBe(before)
  await expect(status(page)).toHaveText("Online")
})

test("a sheet nobody has printed or copied asks before it goes, since it shows only once", async ({ page, site }) => {
  await logIn(page, site)
  await page.goto(`${site.url}/panel/#/konten`)
  await page.getByRole("button", { name: "Jemanden einladen" }).click()
  await page.getByLabel("Name", { exact: true }).fill("Jana Hansen")
  await page.getByLabel(/^E-Mail-Adresse/).fill("jana@backstube-moewe.test")
  await page.getByRole("button", { name: "Einladung erstellen" }).click()
  await expect(page.getByRole("article", { name: "Blatt für Jana Hansen" })).toBeVisible()
  await page.keyboard.press("Escape")
  const question = page.getByRole("dialog", { name: "Noch nicht gedruckt und kein Link kopiert" })
  await question.getByRole("button", { name: "Zurück zum Blatt" }).click()
  await expect(page.getByRole("article", { name: "Blatt für Jana Hansen" })).toBeVisible()
  await page.evaluate(() => void (window.print = () => {}))
  await page.getByRole("button", { name: "Drucken" }).click()
  await page.getByRole("button", { name: "Fertig" }).click()
  await expect(page.getByRole("dialog")).toHaveCount(0)
})

test("who sees a draft without a link is said by name", async ({ page, site }) => {
  await site.createEditor("ben@backstube-moewe.test", "Roggen und Dinkel 42")
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  await card(page).getByRole("textbox", { name: "Titel (Pflichtfeld)" }).fill("Kurs")
  await expect(status(page)).toContainText("Gespeichert")
  await page.getByRole("button", { name: "Jemandem zeigen" }).click()
  await expect(page.getByRole("region", { name: "Jemandem zeigen" })).toContainText("ben@backstube-moewe.test braucht keinen Link: Dein Entwurf steht auf der Startseite unter „Noch nicht online“.")
})

test("the line about several photos on the start page leads to them", async ({ page, site }) => {
  await logIn(page, site)
  await go(page, "Fotos")
  await page.getByRole("region", { name: "Fotos", exact: true }).locator("input[type=file]").setInputFiles([await site.photo("eins.jpg", 600, 400), await site.photo("zwei.jpg", 400, 600)])
  await expect(page.getByRole("list", { name: "Fotos" }).getByRole("listitem")).toHaveCount(3)
  await go(page, "Start")
  await page.getByRole("list", { name: "Zuletzt geändert" }).getByRole("link", { name: /2 Dateien/ }).click()
  await expect(page).toHaveURL(/#\/fotos$/)
})

test("a Section just added is in sight in the outline", async ({ page, site }) => {
  await page.setViewportSize({ width: 1440, height: 420 })
  await logIn(page, site)
  await openPage(page, "Über die Backstube")
  const outline = page.getByRole("navigation", { name: "Abschnitte" })
  for (let i = 0; i < 3; i++) {
    await outline.getByRole("button", { name: "Abschnitt hinzufügen" }).click()
    await outline.getByRole("menuitem").first().click()
  }
  await expect(outline.locator('.ol-pick[aria-current="true"]')).toBeInViewport({ ratio: 1 })
})
