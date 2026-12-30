import type { Page } from "@playwright/test"
import { EMAIL, expect, go, openSetting, PASSWORD, places, type Site, test } from "./site.ts"

// Someone who only writes news, on the starter Site with its events and news: an admin lets them in, they write a
// report with a photo and put it online, and find nothing else of the Site to change, by the panel, the website or
// the API. Later the admin gives them more. With LEPORELLO_SHOTS set to a folder, each run also saves screenshots there.

test.use({ fixture: "starter" })

const RITA = "rita@backstube-moewe.test"
const HER_PASSWORD = "Roggen und Dinkel 42"
const NEWS_ONLY = "Nur Termine und Aktuelles bearbeiten"

const dialog = (page: Page) => page.getByRole("dialog")
const row = (page: Page) => page.getByRole("listitem").filter({ hasText: RITA })

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden", exact: true }).click()
  await site.secondFactor(page)
}

const shot = async (page: Page, name: string) => {
  const folder = process.env.LEPORELLO_SHOTS
  if (folder === undefined) return
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme })
    await page.screenshot({ path: `${folder}/${name}-${page.viewportSize()?.width}-${colorScheme}.png`, animations: "disabled" })
  }
  await page.emulateMedia({ colorScheme: "light" })
}

/** The admin invites Rita with the choice that stands first, and she sets her password with the link. */
const letIn = async (page: Page, rita: Page) => {
  await openSetting(page, "Team")
  await page.getByRole("button", { name: "Jemanden einladen" }).click()
  await dialog(page).getByLabel("Name", { exact: true }).fill("Rita Sommer")
  await dialog(page).getByLabel(/^E-Mail-Adresse/).fill(RITA)
  await expect(dialog(page).getByRole("radio")).toHaveCount(3)
  await expect(dialog(page).getByLabel(NEWS_ONLY)).toBeChecked()
  await shot(page, "einladen")
  await dialog(page).getByRole("button", { name: "Einladung erstellen" }).click()
  await page.context().grantPermissions(["clipboard-read", "clipboard-write"])
  await dialog(page).getByRole("button", { name: "Link kopieren" }).click()
  await expect(dialog(page).getByRole("button", { name: "Link kopiert" })).toBeVisible()
  const link = await page.evaluate(() => navigator.clipboard.readText())
  await dialog(page).getByRole("button", { name: "Fertig" }).click()
  await expect(row(page)).toContainText("Darf nur Termine und Aktuelles bearbeiten")
  await rita.goto(link)
  await rita.getByLabel(/^Neues Passwort/).fill(HER_PASSWORD)
  await rita.getByRole("button", { name: "Passwort speichern" }).click()
  await expect(rita.getByRole("heading", { name: /, Rita\. Was steht an\?$/ })).toBeVisible()
}

const idOf = async (site: Site, path: string): Promise<string> => (JSON.parse(await site.read(`content/${path}/page.json`)) as { readonly id: string }).id

for (const width of [1440, 390]) {
  test(`who only writes news writes news, and finds nothing else, at ${width} px`, async ({ browser, page, site }) => {
    await page.setViewportSize({ width, height: 900 })
    await logIn(page, site)
    const rita = await (await browser.newContext({ viewport: { width, height: 900 }, locale: "de-DE" })).newPage()
    await letIn(page, rita)

    // The start page has her two tasks and nothing that leads elsewhere.
    await expect(rita.getByRole("list", { name: "Was steht an?" }).getByRole("listitem")).toHaveText(["Neuer Termin", "Neuigkeit schreiben"])
    for (const word of ["Seiten", "Name und Kontakt", "Anfragen", "Team und Zugang"]) await expect(rita.getByRole("link", { name: word, exact: true })).toHaveCount(0)
    await shot(rita, "start")

    // A report with a photo goes online.
    await rita.getByRole("list", { name: "Was steht an?" }).getByRole("link", { name: "Neuigkeit schreiben" }).click()
    await rita.getByRole("textbox", { name: "Titel" }).fill("Wir haben einen neuen Ofen")
    await rita.getByRole("button", { name: "Weiter" }).click()
    const formular = rita.getByRole("region", { name: "Formular" })
    if (width === 390) await rita.getByRole("button", { name: "Alle Abschnitte" }).click()
    await rita.getByRole("button", { name: "Abschnitt hinzufügen" }).first().click()
    await rita.getByRole("menuitem", { name: /^Bild\b/ }).click()
    await formular.getByLabel("Foto hochladen").setInputFiles(await site.photo("Ofen.jpg", 1600, 1200))
    await formular.getByRole("textbox", { name: /^Beschreibung/ }).fill("Der neue Ofen in der Backstube")
    await expect(rita.getByRole("status").filter({ has: rita.locator(".dot") })).toContainText("Gespeichert")
    await rita.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
    await expect(rita.getByRole("status").filter({ has: rita.locator(".dot") })).toContainText("Veröffentlicht. Die Seite ist online.")
    await shot(rita, "neuigkeit")
    const news = rita.url().split("/").at(-1) ?? ""
    await rita.goto(`${site.url}/aktuelles/`)
    await expect(rita.getByRole("main")).toContainText("Wir haben einen neuen Ofen")

    // The website has the button on her entry, and not on the Page around the list.
    await expect(rita.getByRole("link", { name: "Seite bearbeiten" })).toHaveCount(0)
    await rita.getByRole("main").getByRole("link", { name: /Wir haben einen neuen Ofen/ }).first().click()
    await rita.getByRole("link", { name: "Seite bearbeiten" }).click()

    // A click on what all Pages show says who may change it.
    await rita.goto(`${site.url}/panel/#/seiten/${news}`)
    const canvas = rita.frameLocator(".seite-frame")
    await canvas.locator("footer address").click()
    const note = rita.getByRole("group", { name: "Woher dieser Text kommt" })
    await expect(note).toContainText("Steht in Name und Kontakt, für alle Seiten")
    await expect(note).toContainText("Ändern kann das anna@backstube-moewe.test.")
    await expect(note.getByRole("button")).toHaveCount(0)
    await shot(rita, "gehoert-anderen")

    // Neither the search nor an address leads to the start page.
    await rita.goto(`${site.url}/panel/#/`)
    await places(rita).getByRole("button", { name: "Suchen" }).click()
    const search = rita.getByRole("combobox", { name: "Suchen" })
    await search.fill("Startseite")
    await expect(dialog(rita)).toContainText("Nichts passt dazu.")
    await search.fill("Ofen")
    await expect(dialog(rita).getByRole("option", { name: /Wir haben einen neuen Ofen/ })).toBeVisible()
    await rita.keyboard.press("Escape")
    const home = await idOf(site, "home")
    await rita.goto(`${site.url}/panel/#/seiten/${home}`)
    await expect(rita.getByRole("alert")).toHaveText(/Das kannst du nicht ändern\. Frag anna@backstube-moewe\.test\./)
    await shot(rita, "startseite")
    for (const hash of ["seiten", "seiten/neu", "anfragen", "konten", "server"]) {
      await rita.goto(`${site.url}/panel/#/${hash}`)
      await expect(rita.getByRole("heading", { name: /Was steht an\?$/ })).toBeVisible()
    }

    // Nor does the API, with her own session and its token.
    const before = await site.read("content/home/page.json")
    const { csrf } = (await (await rita.request.get(`${site.url}/panel/api/session`)).json()) as { readonly csrf: string }
    const send = async (method: string, route: string, data: unknown) => (await rita.request.fetch(`${site.url}/panel/api/${route}`, { method, headers: { "X-Leporello-Csrf": csrf }, data })).status()
    expect(await send("PUT", `pages/${home}/change-set`, { changeSet: null, rev: 0, changes: [{ field: "title", before: null, after: "Gehackt" }] })).toBe(403)
    expect(await send("POST", `pages/${home}/offline`, {})).toBe(403)
    expect(await send("POST", "pages/order", { under: null, pages: [] })).toBe(403)
    expect(await send("POST", "accounts", { email: "x@backstube-moewe.test", role: "admin" })).toBe(403)
    expect(await site.read("content/home/page.json")).toBe(before)
    await rita.context().close()
  })
}

test("an admin gives someone more later, and takes it back with what they had begun", async ({ browser, page, site }) => {
  await logIn(page, site)
  const rita = await (await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: "de-DE" })).newPage()
  await letIn(page, rita)
  const change = async (to: string) => {
    await row(page).getByRole("button", { name: "Rechte ändern" }).click()
    await expect(dialog(page).getByRole("heading", { name: "Was darf Rita Sommer?" })).toBeVisible()
    await dialog(page).getByLabel(to, { exact: true }).check()
  }

  await change("Die ganze Website bearbeiten")
  await dialog(page).getByRole("button", { name: "Speichern" }).click()
  await expect(row(page)).toContainText("Darf die ganze Website bearbeiten")
  await rita.reload()
  await expect(places(rita).getByRole("link", { name: "Seiten", exact: true })).toBeVisible()
  await rita.goto(`${site.url}/panel/#/seiten/${await idOf(site, "home")}`)
  await rita.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true }).fill("Backstube am Hafen")
  await expect(rita.getByRole("status").filter({ has: rita.locator(".dot") })).toContainText("Gespeichert")

  await change(NEWS_ONLY)
  await expect(dialog(page)).toContainText("Was Rita auf anderen Seiten angefangen hat, bleibt liegen. Du findest es auf „Start“ und kannst es übernehmen.")
  await shot(page, "rechte")
  await dialog(page).getByRole("button", { name: "Speichern" }).click()
  await expect(row(page)).toContainText("Darf nur Termine und Aktuelles bearbeiten")
  await shot(page, "team")
  await rita.goto(`${site.url}/panel/`)
  await rita.reload()
  await expect(rita.getByRole("list", { name: "Was steht an?" }).getByRole("listitem")).toHaveCount(2)
  await expect(rita.getByText("Alles ist online.")).toBeVisible()

  await go(page, "Start")
  await page.getByRole("list", { name: "Noch nicht online" }).getByRole("link").first().click()
  await page.getByRole("button", { name: "Ansehen" }).click()
  await page.getByRole("button", { name: "Entwurf übernehmen" }).click()
  await expect(page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })).toHaveValue("Backstube am Hafen")
  await rita.context().close()
})

test("who looks after the accounts from now on logs in with a second factor first", async ({ browser, page, site }) => {
  await logIn(page, site)
  const rita = await (await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: "de-DE" })).newPage()
  await letIn(page, rita)
  await page.reload()
  await row(page).getByRole("button", { name: "Rechte ändern" }).click()
  await dialog(page).getByLabel("auch Zugänge verwalten").check()
  await expect(dialog(page)).toContainText("Rita meldet sich danach neu an und richtet dabei das Handy oder das Gerät ein.")
  await dialog(page).getByRole("button", { name: "Speichern" }).click()
  await expect(row(page)).toContainText("Hat ein Passwort, muss aber den letzten Schritt der Anmeldung noch machen")

  await places(rita).getByRole("link", { name: "Fotos", exact: true }).click()
  await rita.reload()
  await expect(rita.getByRole("heading", { name: "Noch ein Schritt, dann bist du drin" })).toBeVisible()
  await expect(places(rita)).toHaveCount(0)
  await rita.context().close()
})

for (const width of [1440, 390]) {
  test(`what someone planned before they might do less waits for someone who lets it go on, at ${width} px`, async ({ browser, page, site }) => {
    await page.setViewportSize({ width, height: 900 })
    await logIn(page, site)
    await site.createEditor(RITA, HER_PASSWORD)
    const rita = await (await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: "de-DE" })).newPage()
    await rita.goto(`${site.url}/panel/#/seiten/${await idOf(site, "home")}`)
    await rita.getByLabel("E-Mail-Adresse").fill(RITA)
    await rita.getByLabel("Passwort").fill(HER_PASSWORD)
    await rita.getByRole("button", { name: "Anmelden", exact: true }).click()
    const title = rita.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })
    const was = await title.inputValue()
    await title.fill("Backstube im Advent")
    await expect(rita.getByRole("status").filter({ has: rita.locator(".dot") })).toContainText("Gespeichert")
    await rita.getByRole("button", { name: "Später veröffentlichen", exact: true }).click()
    const year = new Date().getFullYear() + 1
    const planning = rita.getByRole("region", { name: "Später veröffentlichen" })
    await planning.getByLabel("Online ab").fill(`${year}-12-20T08:00`)
    await planning.getByRole("button", { name: "Später veröffentlichen", exact: true }).click()
    await expect(rita.getByRole("region", { name: "Auf dieser Seite geplant" })).toBeVisible()

    await openSetting(page, "Team")
    await row(page).getByRole("button", { name: "Rechte ändern" }).click()
    await dialog(page).getByLabel(NEWS_ONLY, { exact: true }).check()
    await dialog(page).getByRole("button", { name: "Speichern" }).click()
    await expect(row(page)).toContainText("Darf nur Termine und Aktuelles bearbeiten")

    await page.goto(`${site.url}/panel/#/geplant`)
    await page.reload()
    const list = page.getByRole("region", { name: "Geplante Änderungen" })
    await expect(list.getByText("Zurückgehalten", { exact: true })).toBeVisible()
    await expect(list).toContainText(`Soll am 20.12.${year}, 08:00 Uhr online gehen, wird aber zurückgehalten: rita@backstube-moewe.test hat das geplant und darf inzwischen nicht mehr alles davon ändern.`)
    await shot(page, "zurueckgehalten")

    if (width === 390) {
      await list.getByRole("button", { name: "Freigeben" }).click()
      await expect(list).toContainText(`Geht am 20.12.${year}, 08:00 Uhr online und bleibt es.`)
    } else {
      // Its time comes and nobody has let it go on.
      await site.wakeUpAt(`${year}-12-21T08:00:00Z`)
      await page.reload()
      await expect(list).toContainText(`Sollte am 20.12.${year}, 08:00 Uhr online gehen und wurde zurückgehalten`)
      expect(JSON.parse(await site.read("content/home/page.json"))).toMatchObject({ fields: { title: was } })
      await shot(page, "zurueckgehalten-danach")
      await list.getByRole("button", { name: "Zeiten ändern" }).click()
      await list.getByLabel("Online ab").fill(`${year + 1}-01-10T08:00`)
      await list.getByRole("button", { name: "Zeiten speichern" }).click()
      await expect(list).toContainText(`Geht am 10.01.${year + 1}, 08:00 Uhr online und bleibt es.`)
    }
    await rita.context().close()
  })
}

for (const how of ["writes on, on the photo too", "publishes what the panel shows", "wrote on the photo alone"] as const) {
  test(`an entry goes on while its photo has come to a Page of somebody else's, and its author keeps their words: who ${how}`, async ({ browser, page, site }) => {
    await logIn(page, site)
    const rita = await (await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: "de-DE" })).newPage()
    await letIn(page, rita)
    await rita.getByRole("list", { name: "Was steht an?" }).getByRole("link", { name: "Neuigkeit schreiben" }).click()
    await rita.getByRole("textbox", { name: "Titel" }).fill("Wir haben einen neuen Ofen")
    await rita.getByRole("button", { name: "Weiter" }).click()
    const formular = rita.getByRole("region", { name: "Formular" })
    await rita.getByRole("button", { name: "Abschnitt hinzufügen" }).first().click()
    await rita.getByRole("menuitem", { name: /^Bild\b/ }).click()
    await formular.getByLabel("Foto hochladen").setInputFiles(await site.photo("Ofen.jpg", 1600, 1200))
    const describes = formular.getByRole("textbox", { name: /^Beschreibung/ })
    const caption = formular.getByRole("textbox", { name: "Bildunterschrift" })
    const publish = rita.getByRole("button", { name: "Veröffentlichen", exact: true })
    await describes.fill("Der neue Ofen in der Backstube")
    const status = rita.getByRole("status").filter({ has: rita.locator(".dot") })
    await expect(status).toContainText("Gespeichert")
    await publish.click()
    await expect(status).toContainText("Veröffentlicht. Die Seite ist online.")
    const isAlone = how === "wrote on the photo alone"
    if (!isAlone) await caption.fill("Er kam am Montag")
    await describes.fill("Ritas neue Beschreibung")
    await expect(status).toContainText(isAlone ? "Gespeichert: 1 Änderung" : "Gespeichert: 2 Änderungen")
    if (isAlone) {
      // Its English one she wrote at the photo itself.
      const entry = rita.url()
      await go(rita, "Fotos")
      await rita.getByRole("link", { name: /Ofen/ }).first().click()
      await formular.getByRole("group", { name: "Englisch" }).getByLabel("Beschreibung (Englisch)").fill("The new oven")
      await expect(status).toContainText("Gespeichert: 2 Änderungen")
      await rita.goto(entry)
      await expect(status).toContainText("Gespeichert: 2 Änderungen")
    }

    const { media } = (await (await page.request.get(`${site.url}/panel/api/media`)).json()) as { readonly media: ReadonlyArray<{ readonly id: string; readonly title: string }> }
    const photo = media.find((file) => file.title === "Ofen")?.id ?? ""
    const home = JSON.parse(await site.read("content/home/page.json")) as { readonly id: string; readonly fields: { readonly inhalt: ReadonlyArray<{ readonly id: string; readonly type: string; readonly fields: { readonly bild: string } }> } }
    const hero = home.fields.inhalt.find(({ type }) => type === "hero")
    await site.publishAsColleague(home.id, { [`inhalt/${hero?.id}/bild`]: [hero?.fields.bild, photo] })

    if (how === "writes on, on the photo too") await describes.fill("Und noch eine Beschreibung")
    else await publish.click()

    const words = rita.getByRole("region", { name: "Was du zu einem Foto geschrieben hast, geht nicht mit online" })
    await expect(words).toContainText(how === "writes on, on the photo too" ? "Und noch eine Beschreibung" : "Ritas neue Beschreibung")
    if (isAlone) {
      await expect(words).toContainText("The new oven")
      await rita.getByRole("navigation", { name: "Abschnitte" }).getByRole("button", { name: /^Abschnitt 1:/ }).click()
    }
    await expect(formular).toContainText("Das Foto steht auch auf anderen Seiten. Die Beschreibung ändern kann anna@backstube-moewe.test.")
    await expect(describes).toHaveCount(0)
    await expect(status).toContainText(isAlone ? /^Online/ : "Gespeichert: 1 Änderung")
    await shot(rita, `foto-woanders-${isAlone ? "allein" : how.split(" ")[0]}`)

    // The words stay until she has read them, and what she writes goes online without them.
    await rita.reload()
    await expect(words).toBeVisible()
    await rita.getByRole("navigation", { name: "Abschnitte" }).getByRole("button", { name: /^Abschnitt 1:/ }).click()
    await caption.fill("Er kam am Dienstag")
    await expect(status).toContainText("Gespeichert: 1 Änderung")
    await publish.click()
    await expect(status).toContainText("Veröffentlicht. Die Seite ist online.")
    await words.getByRole("button", { name: "Brauche ich nicht mehr" }).click()
    await expect(words).toHaveCount(0)
    expect(await (await page.request.get(`${site.url}/aktuelles/wir-haben-einen-neuen-ofen/`)).text()).toContain("Er kam am Dienstag")
    expect(await site.read(`media/${photo}/media.json`)).toContain("Der neue Ofen in der Backstube")

    // Once the other Page lets the photo go, it is hers to describe again.
    const entry = rita.url()
    await go(rita, "Start")
    await site.publishAsColleague(home.id, { [`inhalt/${hero?.id}/bild`]: [photo, hero?.fields.bild] })
    await rita.goto(entry)
    await rita.getByRole("navigation", { name: "Abschnitte" }).getByRole("button", { name: /^Abschnitt 1:/ }).click()
    await expect(describes).toHaveValue("Der neue Ofen in der Backstube")
    await rita.context().close()
  })
}

// What the server never had is in the tab alone: what she typed where the browser keeps nothing, and a photo she picked while the network was gone.
for (const how of ["in a browser that keeps nothing", "on a photo she has only just chosen"] as const) {
  test(`nothing is lost of what someone writes ${how} once the photo is on a Page of somebody else's`, async ({ browser, page, site }) => {
    await logIn(page, site)
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: "de-DE" })
    const rita = await context.newPage()
    await letIn(page, rita)
    const isNew = how === "on a photo she has only just chosen"
    if (!isNew) {
      await context.addInitScript(() => {
        Object.defineProperty(window, "localStorage", {
          get: () => {
            throw new DOMException("The operation is insecure.", "SecurityError")
          },
        })
      })
      await rita.reload()
    }
    await rita.getByRole("list", { name: "Was steht an?" }).getByRole("link", { name: "Neuigkeit schreiben" }).click()
    await rita.getByRole("textbox", { name: "Titel" }).fill("Wir haben einen neuen Ofen")
    await rita.getByRole("button", { name: "Weiter" }).click()
    const formular = rita.getByRole("region", { name: "Formular" })
    await rita.getByRole("button", { name: "Abschnitt hinzufügen" }).first().click()
    await rita.getByRole("menuitem", { name: /^Bild\b/ }).click()
    await formular.getByLabel("Foto hochladen").setInputFiles(await site.photo("Ofen.jpg", 1600, 1200))
    const describes = formular.getByRole("textbox", { name: /^Beschreibung/ })
    const caption = formular.getByRole("textbox", { name: "Bildunterschrift" })
    await describes.fill("Der neue Ofen in der Backstube")
    const status = rita.getByRole("status").filter({ has: rita.locator(".dot") })
    await expect(status).toContainText("Gespeichert")
    const publish = async () => {
      await rita.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status).toContainText("Veröffentlicht. Die Seite ist online.")
    }
    await publish()
    if (isNew) {
      await formular.getByLabel(/Foto hochladen$/).setInputFiles(await site.photo("Hafen.jpg", 1200, 800))
      await expect(describes).toHaveValue("")
      await describes.fill("Der Hafen")
      await expect(status).toContainText("Gespeichert: 2 Änderungen")
      await publish()
    }

    const { media } = (await (await page.request.get(`${site.url}/panel/api/media`)).json()) as { readonly media: ReadonlyArray<{ readonly id: string; readonly title: string }> }
    const photo = media.find((file) => file.title === "Ofen")?.id ?? ""
    const home = JSON.parse(await site.read("content/home/page.json")) as { readonly id: string; readonly fields: { readonly inhalt: ReadonlyArray<{ readonly id: string; readonly type: string; readonly fields: { readonly bild: string } }> } }
    const hero = home.fields.inhalt.find(({ type }) => type === "hero")

    // Her saves wait until the colleague's Page is online.
    const gate = Promise.withResolvers<void>()
    await rita.route("**/panel/api/pages/*/change-set", async (route) => {
      await gate.promise
      await route.fallback()
    })
    await caption.fill("Er kam am Dienstag")
    if (isNew) {
      await formular.getByRole("button", { name: "Aus den Fotos wählen" }).click()
      await formular.getByRole("radio", { name: "Ofen" }).click()
    }
    await describes.fill("Ritas neue Beschreibung")
    await site.publishAsColleague(home.id, { [`inhalt/${hero?.id}/bild`]: [hero?.fields.bild, photo] })
    gate.resolve()

    const words = rita.getByRole("region", { name: "Was du zu einem Foto geschrieben hast, geht nicht mit online" })
    await expect(words).toContainText("Ritas neue Beschreibung")
    await expect(caption).toHaveValue("Er kam am Dienstag")
    await expect(status).toContainText(isNew ? "Gespeichert: 2 Änderungen" : "Gespeichert: 1 Änderung")
    await words.getByRole("button", { name: "Brauche ich nicht mehr" }).click()
    await expect(words).toHaveCount(0)
    await publish()
    expect(await (await page.request.get(`${site.url}/aktuelles/wir-haben-einen-neuen-ofen/`)).text()).toContain("Er kam am Dienstag")
    expect(await site.read(`media/${photo}/media.json`)).toContain("Der neue Ofen in der Backstube")
    await context.close()
  })
}
