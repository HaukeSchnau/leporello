import type { Page } from "@playwright/test"
import { chooseKind, EMAIL, expect, go, KONTAKT, leave, newPage, openPage, openSettings, PASSWORD, places, type Site, test, tree } from "./site.ts"

// Whether visitors see a Page, the one button that changes it, and the way to what keeps a draft from going online:
// the states and transitions of docs/spec.md, "What is online".

const row = (page: Page, title: string) => tree(page).getByRole("link", { name: new RegExp(`^${title}`) })
const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const visibility = (page: Page) => card(page).getByRole("radiogroup", { name: "Wo finden Besucher die Seite?" })
const act = (page: Page, name: string) => page.locator(".bar").getByRole("button", { name, exact: true })
const publish = (page: Page) => act(page, "Veröffentlichen")
const title = (page: Page) => card(page).getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}

const home = leave
const answers = async (page: Page, site: Site, path: string) => (await page.request.get(`${site.url}${path}`, { maxRedirects: 0 })).status()
const takeOffline = async (page: Page) => {
  await openSettings(page)
  await card(page).getByRole("button", { name: "Von der Website nehmen" }).click()
  await page.getByRole("dialog", { name: "Von der Website nehmen?" }).getByRole("button", { name: "Jetzt von der Website nehmen" }).click()
  await expect(status(page)).toContainText("Nicht mehr online. Besucher sehen die Seite nicht.")
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("a new Page is a draft, has nothing to switch, and is online once it is published", async ({ page, site }) => {
      await logIn(page, site)
      await newPage(page)
      await chooseKind(page, "Seite")
      await page.getByRole("textbox", { name: "Titel" }).fill("Anfahrt")
      await page.getByRole("button", { name: "Weiter" }).click()
      await expect(status(page)).toContainText("Entwurf, noch nicht online")
      await openSettings(page)
      await expect(visibility(page).getByRole("radio")).toHaveCount(2)
      await expect(card(page)).not.toContainText("ffentlich")
      expect(await answers(page, site, "/anfahrt/")).toBe(404)

      await publish(page).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      expect(await answers(page, site, "/anfahrt/")).toBe(200)
    })

    test("a Page goes offline at once while its draft waits, and Veröffentlichen brings both back", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Kontakt")
      await expect(status(page)).toHaveText("Online")
      await title(page).fill("Anfahrt")
      await expect(status(page)).toContainText(/Online ist noch die bisherige Fassung\s*Gespeichert: 1 Änderung/)
      await expect(status(page)).toContainText("Gespeichert")

      await takeOffline(page)
      expect(await answers(page, site, "/kontakt/")).toBe(404)
      await page.getByRole("tab", { name: "Seite", exact: true }).click()
      await expect(title(page)).toHaveValue("Anfahrt")

      await page.reload()
      await expect(status(page)).toContainText(/Nicht online\s*Gespeichert: 1 Änderung/)
      await publish(page).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      expect(await (await page.request.get(`${site.url}/kontakt/`)).text()).toContain("Anfahrt")
    })

    test("Rückgängig right after puts it back as it was", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Kontakt")
      await takeOffline(page)
      await act(page, "Wieder online stellen").click()
      await expect(status(page)).toContainText("Zurückgenommen.")
      expect(await answers(page, site, "/kontakt/")).toBe(200)
    })

    test("a Page only a link leads to comes back as one", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Kontakt")
      await openSettings(page)
      await visibility(page).getByRole("radio", { name: "Nur mit Link" }).check()
      await expect(visibility(page)).toContainText("Steht nirgends, auch nicht in der Suche.")
      await expect(status(page)).toContainText(/Online ist noch die bisherige Fassung\s*Gespeichert: 1 Änderung/)
      await publish(page).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      expect(await (await page.request.get(`${site.url}/`)).text()).not.toContain('href="/kontakt/"')

      await takeOffline(page)
      await page.reload()
      await openSettings(page)
      await expect(visibility(page).getByRole("radio", { name: "Nur mit Link" })).toBeChecked()
      await publish(page).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      expect(await answers(page, site, "/kontakt/")).toBe(200)
      expect(await (await page.request.get(`${site.url}/`)).text()).not.toContain('href="/kontakt/"')
      await home(page)
      await expect(row(page, "Kontakt")).toContainText("Nur mit Link")
    })

    test("a Page goes offline at a time, and giving that up leaves no trace", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Kontakt")
      await openSettings(page)
      const later = async () => {
        await card(page).getByRole("button", { name: "Von der Website nehmen" }).click()
        await page.getByRole("dialog").getByRole("button", { name: "Später von der Website nehmen" }).click()
      }
      const planning = page.getByRole("region", { name: "Später von der Website nehmen" })
      await later()
      await expect(planning).toContainText("Wann soll die Seite von der Website?")
      await expect(status(page)).toContainText("Online, soll von der Website")
      await expect(act(page, "Von der Website nehmen")).toBeEnabled()
      await planning.getByRole("button", { name: "Abbrechen" }).click()
      await expect(status(page)).toHaveText("Online")

      await later()
      await planning.getByLabel("Nicht mehr online ab").fill("2030-01-01T08:00")
      await planning.getByRole("button", { name: "Später von der Website nehmen", exact: true }).click()
      await expect(status(page)).toContainText("Online. Eine Änderung ist geplant")
      await expect(page.getByRole("region", { name: "Auf dieser Seite geplant" })).toContainText("nicht mehr online")
      await site.wakeUpAt("2030-01-01T07:00:01Z")
      expect(await answers(page, site, "/kontakt/")).toBe(404)
    })

    test("a Page that goes offline later takes along nothing that waits, as the question says", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      const words = "Ein Laib, der noch nicht fertig beschrieben ist"
      const described = card(page).getByRole("textbox", { name: /^Beschreibung/ })
      await described.fill(words)
      await expect(status(page)).toContainText("Gespeichert")
      await openSettings(page)
      await card(page).getByRole("button", { name: "Von der Website nehmen" }).click()
      await expect(page.getByRole("dialog")).toContainText("Dein Entwurf bleibt liegen.")
      await page.getByRole("dialog").getByRole("button", { name: "Später von der Website nehmen" }).click()
      const planning = page.getByRole("region", { name: "Später von der Website nehmen" })
      await planning.getByLabel("Nicht mehr online ab").fill("2030-01-01T08:00")
      await planning.getByRole("button", { name: "Später von der Website nehmen", exact: true }).click()

      const planned = page.getByRole("region", { name: "Auf dieser Seite geplant" })
      await expect(planned).toContainText("nicht mehr online")
      await expect(planned).not.toContainText(words)
      await site.wakeUpAt("2030-01-01T07:00:01Z")
      expect(await answers(page, site, "/termine/brotbackkurs/")).toBe(404)
      // The other Page that shows the photo says of it what it said before.
      expect(await (await page.request.get(`${site.url}/backstube/`)).text()).not.toContain(words)
      await page.reload()
      await expect(card(page).getByRole("textbox", { name: /^Beschreibung/ })).toHaveValue(words)
    })

    test("a Site's own menu switch and who sees the Page are one question", async ({ page, site }) => {
      const schema = "releases/test/site/schema.php"
      await site.write(
        schema,
        (await site.read(schema)).replace("Template::make('termin', 'Termin')->fields(", "Template::make('termin', 'Termin')->menuField('nurListe', hides: true)->cardField('karte')->fields(Toggle::make('karte', 'Karte zeigen')->default(true)->setting(), Toggle::make('nurListe', 'Nur in Listen, nicht im Menü')->help('Am Rand steht sie weiter.'),"),
      )
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      await expect(card(page).getByRole("switch", { name: "Nur in Listen, nicht im Menü" })).toHaveCount(0)
      await openSettings(page)
      await expect(visibility(page).getByRole("radio", { name: /^Im Menü/ })).toBeChecked()
      await expect(visibility(page).getByRole("radio", { name: /^Nicht im Menü/ })).toHaveAccessibleName(/zeigen sie weiter\. Am Rand steht sie weiter\.$/)
      await visibility(page).getByRole("radio", { name: /^Nicht im Menü/ }).check()
      await publish(page).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      const stored = JSON.parse(await site.read("content/termine/brotbackkurs/page.json")) as { status: string; fields: Record<string, unknown> }
      expect([stored.status, stored.fields.nurListe]).toEqual(["listed", true])
      await expect(visibility(page).getByRole("radio", { name: /^Nicht im Menü/ })).toBeChecked()
      await home(page)
      await openPage(page, "Startseite")
      await home(page)
      await expect(page.getByRole("main").getByRole("link", { name: /^Brotbackkurs/ })).toContainText("Nicht im Menü, keine Karte")

      await openPage(page, "Brotbackkurs")
      await openSettings(page)
      await card(page).getByRole("switch", { name: "Karte zeigen" }).check()
      await publish(page).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      await home(page)
      await openPage(page, "Startseite")
      await home(page)
      await expect(page.getByRole("main").getByRole("link", { name: /^Brotbackkurs/ })).toContainText("Nicht im Menü, nur als Karte")
    })

    test("the panel says that the Pages below stay online, and the start page has nothing to settle", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Termine")
      await openSettings(page)
      await card(page).getByRole("button", { name: "Von der Website nehmen" }).click()
      await expect(page.getByRole("dialog")).toContainText("Die Seite darunter bleibt online.")
      await page.getByRole("dialog").getByRole("button", { name: "Jetzt von der Website nehmen" }).click()
      await expect(status(page)).toContainText("Nicht mehr online.")
      expect([await answers(page, site, "/termine/"), await answers(page, site, "/termine/brotbackkurs/")]).toEqual([404, 200])
      await home(page)
      await expect(row(page, "Termine")).toContainText("Nicht online")

      await openPage(page, "Startseite")
      await expect(card(page)).toBeVisible()
      await expect(card(page).getByRole("tab")).toHaveCount(0)
    })

    test("what is missing is said once someone has left it or wants to publish, and a press goes there", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      const ablauf = card(page).getByRole("group", { name: "Ablauf" })
      const step = ablauf.getByRole("textbox", { name: "Schritt (Pflichtfeld)" }).nth(1)
      await step.fill("")
      await expect(ablauf.getByRole("alert")).toHaveCount(0)
      await page.evaluate(() => window.scrollTo(0, 0))
      // Leaving the Field says so in the bar, too, and nothing there moves from under the press that left it.
      const at = await publish(page).boundingBox()
      await title(page).focus()
      await expect(ablauf.getByRole("alert")).toHaveCount(1)
      await expect(page.locator(".bar-why")).toBeVisible()
      if (width === 1440) expect(await publish(page).boundingBox()).toEqual(at)

      await page.getByRole("button", { name: "„Ablauf, Eintrag 2: Schritt“ fehlt noch" }).click()
      await expect(step).toBeFocused()
      await expect(step).toBeInViewport({ ratio: 1 })
      await page.keyboard.type("Brote backen")
      await expect(page.locator(".bar-why")).toHaveCount(0)

      await openSettings(page)
      const address = card(page).getByRole("textbox", { name: "Adresse", exact: true })
      await address.fill("Brot kurs")
      await page.getByRole("tab", { name: "Termin", exact: true }).click()
      await publish(page).click()
      await expect(address).toBeFocused()
      await expect(card(page).getByRole("alert")).toContainText("Eine Adresse besteht aus Kleinbuchstaben")
      expect(await answers(page, site, "/termine/brotbackkurs/")).toBe(200)
    })
  })

  test.describe(`on the starter Site at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 }, fixture: "starter" })

    test("a new piece of news lies where news lie and starts with today", async ({ page, site }) => {
      await logIn(page, site)
      await go(page, "Start")
      await page.getByRole("list", { name: "Was steht an?" }).getByRole("link", { name: "Neuigkeit schreiben" }).click()
      await page.getByRole("textbox", { name: "Titel" }).fill("Hoffest")
      await page.getByRole("button", { name: "Weiter" }).click()
      const today = new Intl.DateTimeFormat("sv-SE", { timeZone: "Europe/Berlin" }).format(new Date())
      await card(page).getByRole("tab", { name: "Neuigkeit" }).click()
      await expect(card(page).getByLabel("Datum (Pflichtfeld)")).toHaveValue(today.split("-").reverse().join("."))
      await publish(page).click()
      await expect(status(page)).toContainText("Die Seite ist online.")
      expect(await answers(page, site, "/aktuelles/hoffest/")).toBe(200)
    })

    test("a new Page that can't be without a Section is sent to the text of the one it starts with, or to where the first one is added", async ({ page, site }) => {
      await logIn(page, site)
      await newPage(page)
      await page.getByRole("textbox", { name: "Titel" }).fill("Anfahrt")
      await page.getByRole("button", { name: "Weiter" }).click()
      await expect(status(page)).toContainText("Entwurf, noch nicht online")
      await expect(page.locator(".bar-why")).toHaveCount(0)
      await publish(page).click()
      await expect(card(page).locator('[contenteditable="true"]')).toBeFocused()
      await expect(card(page).getByRole("alert")).toContainText("Bitte füll dieses Feld aus.")

      const outline = page.getByRole("navigation", { name: "Abschnitte" }).first()
      if (width < 900) await page.getByRole("button", { name: "Alle Abschnitte" }).click()
      await page.getByRole("button", { name: "Abschnitt 1 entfernen" }).click()
      if (width < 900) await page.getByRole("button", { name: "Schließen" }).click()
      await expect(outline).toBeVisible()
      await publish(page).click()
      const add = page.getByRole("button", { name: "Abschnitt hinzufügen" })
      await expect(add).toBeFocused()
      await expect(add).toHaveAccessibleDescription("Hier fehlt noch der erste Abschnitt.")
      await page.keyboard.press("Enter")
      await page.getByRole("menuitem", { name: /^Text/ }).click()
      await expect(card(page).getByRole("alert")).toHaveCount(0)
      // The new Section's own required text is next.
      await publish(page).click()
      await expect(card(page).locator('[contenteditable="true"]')).toBeFocused()
      await expect(card(page).getByRole("alert")).toContainText("Bitte füll dieses Feld aus.")
    })
  })
}

test.describe("on the starter Site", () => {
  test.use({ fixture: "starter" })

  test("a new Page keeps its Sections when it is left, opened again, changed and published", async ({ page, site }) => {
    await logIn(page, site)
    await newPage(page)
    await page.getByRole("textbox", { name: "Titel" }).fill("Anfahrt")
    await page.getByRole("button", { name: "Weiter" }).click()
    await openSettings(page)
    await visibility(page).getByRole("radio", { name: "Nur mit Link" }).check()
    await page.getByRole("button", { name: "Abschnitt hinzufügen" }).click()
    await page.getByRole("menuitem", { name: /^Text/ }).click()
    await card(page).locator('[contenteditable="true"]').fill("Mit dem Bus bis zum Hafen.")
    await expect(status(page)).toContainText("Gespeichert")

    await home(page)
    await openPage(page, "Startseite")
    await expect(card(page).getByRole("heading", { name: "Backstube Möwe" })).toBeVisible()
    await openPage(page, "Anfahrt")
    await openSettings(page)
    await visibility(page).getByRole("radio", { name: /^Auf der Website/ }).check()
    await expect(status(page)).toContainText("Gespeichert")
    await expect(page.frameLocator("iframe").first().getByText("Mit dem Bus bis zum Hafen.")).toBeVisible()
    await publish(page).click()

    await expect(status(page)).toContainText("Die Seite ist online.")
    expect(await (await page.request.get(`${site.url}/anfahrt/`)).text()).toContain("Mit dem Bus bis zum Hafen.")
  })
})

test("a colleague's other choice shows both by name", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Kontakt")
  await openSettings(page)
  await visibility(page).getByRole("radio", { name: "Nur mit Link" }).check()
  await expect(status(page)).toContainText("Gespeichert")
  await site.publishAsColleague(KONTAKT, { $status: ["listed", "draft"] })
  await publish(page).click()

  const asks = page.getByRole("region", { name: "Inzwischen online geändert" })
  await expect(asks.getByRole("radiogroup", { name: "Wo finden Besucher die Seite?" })).toContainText("Nur mit Link")
  await expect(asks.getByRole("radiogroup", { name: "Wo finden Besucher die Seite?" })).toContainText("Nirgends")
})

test("both wanting the same is nothing to decide", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Kontakt")
  await title(page).fill("Anfahrt")
  await openSettings(page)
  await visibility(page).getByRole("radio", { name: "Nur mit Link" }).check()
  await expect(status(page)).toContainText("Gespeichert")
  await site.publishAsColleague(KONTAKT, { $status: ["listed", "unlisted"] })
  await publish(page).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
})

test("a Page a colleague took offline does not come back unasked", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Kontakt")
  await title(page).fill("Anfahrt")
  await expect(status(page)).toContainText("Gespeichert")
  await site.publishAsColleague(KONTAKT, { $status: ["listed", "draft"] })
  await publish(page).click()
  await expect(page.getByText("Jemand hat die Seite inzwischen von der Website genommen.")).toBeVisible()
  await expect(status(page)).toContainText(/Nicht online\s*Gespeichert: 1 Änderung/)
  expect(await answers(page, site, "/kontakt/")).toBe(404)
  await publish(page).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
  expect(await answers(page, site, "/kontakt/")).toBe(200)
})
