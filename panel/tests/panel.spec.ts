import type { Page } from "@playwright/test"
import { EMAIL, expect, KONTAKT, KURS, leave, logOut, openPage, PASSWORD, type Site, test } from "./site.ts"

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
}

const openKurs = async (page: Page, site: Site) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  await expect(page.getByRole("region", { name: "Formular" })).toBeVisible()
}

const titel = (page: Page) => page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })
const raum = (page: Page) => page.getByRole("textbox", { name: "Raum", exact: true })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const saved = (page: Page) => expect(status(page)).toContainText("Gespeichert")

/** The editor's editing Change set as the API holds it. */
const changeSet = (page: Page) =>
  page.evaluate(async (id) => {
    const response = await fetch(`/panel/api/pages/${id}`)
    const body: { changeSet: { changes: ReadonlyArray<unknown> } | null } = await response.json()
    return body.changeSet
  }, KURS)

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("a slow answer for the Page opened before leaves the Page opened now alone", async ({ page, site }) => {
      await logIn(page, site)
      const [asked, held] = [Promise.withResolvers<void>(), Promise.withResolvers<void>()]
      await page.route(`**/panel/api/pages/${KURS}`, async (route) => {
        asked.resolve()
        await held.promise
        await route.continue()
      })
      await openPage(page, "Brotbackkurs")
      await asked.promise
      await leave(page)
      await openPage(page, "Kontakt")
      await expect(titel(page)).toHaveValue("Kontakt")
      const answered = page.waitForResponse((response) => response.url().endsWith(`/panel/api/pages/${KURS}`))
      held.resolve()
      await (await answered).finished()

      const saving = page.waitForRequest((request) => request.method() === "PUT")
      await titel(page).fill("Schreib uns")
      await titel(page).blur()
      expect((await saving).url()).toContain(`/pages/${KONTAKT}/`)
      await expect(page.getByRole("banner")).toContainText("Kontakt")
    })

    test("a client changes a text Field, reloads, keeps the edit and publishes it to the live page", async ({ page, site }) => {
      // The page's timers stand still, so the autosave's pause never ends: only the closing tab can save the edit.
      await page.clock.install()
      await openKurs(page, site)
      await titel(page).fill("Brotbackkurs am Hafen")
      await expect(status(page)).toContainText("Gespeichert: 1 Änderung")

      await page.reload()
      await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")
      await expect(status(page)).toContainText("Gespeichert: 1 Änderung")

      await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      const live = await page.request.get(`${site.url}/termine/brotbackkurs/`)
      expect(live.status()).toBe(200)
      expect(await live.text()).toContain(">Brotbackkurs am Hafen</h1>")
      expect(await changeSet(page)).toBeNull()
    })
  })
}

test("edits count per Field, and undo steps back until a Field drops out at its before", async ({ page, site }) => {
  await openKurs(page, site)
  await titel(page).fill("Brotbackkurs am Hafen")
  await titel(page).blur()
  await titel(page).fill("Brotbackkurs am Deich")
  await raum(page).fill("Hafenspeicher")
  await expect(status(page)).toContainText("Gespeichert: 2 Änderungen")

  const undo = page.getByRole("button", { name: "Schritt zurück" })
  await undo.click()
  await expect(raum(page)).toHaveValue("Backstube")
  await expect(status(page)).toContainText("Gespeichert: 1 Änderung")
  await undo.click()
  await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")
  await expect(status(page)).toContainText("Gespeichert: 1 Änderung")
  await undo.click()
  await expect(titel(page)).toHaveValue("Brotbackkurs")
  await expect(status(page)).toHaveText("Online")
  await expect(undo).toBeDisabled()
  await expect(page.getByRole("button", { name: "Veröffentlichen", exact: true })).toBeDisabled()
  // The set is empty again, so the server deleted it.
  await expect.poll(() => changeSet(page)).toBeNull()
})

test("a second tab's stale autosave is refused, and that tab reloads", async ({ context, page, site }) => {
  await openKurs(page, site)
  const second = await context.newPage()
  await second.goto(page.url())
  await expect(titel(second)).toHaveValue("Brotbackkurs")

  await titel(page).fill("Brotbackkurs am Hafen")
  await titel(page).blur()
  await saved(page)

  // The person leaves the Field only after the refusal, while the newest state is still on its way.
  const [asked, held] = [Promise.withResolvers<void>(), Promise.withResolvers<void>()]
  await second.route(`**/panel/api/pages/${KURS}`, async (route) => {
    asked.resolve()
    await held.promise
    await route.continue()
  })
  await raum(second).fill("Keller")
  await asked.promise
  await raum(second).blur()
  held.resolve()
  await expect(second.getByText("In einem anderen Tab wurde diese Seite inzwischen gespeichert.")).toBeVisible()
  await expect(titel(second)).toHaveValue("Brotbackkurs am Hafen")
  await expect(raum(second)).toHaveValue("Backstube")
  expect((await changeSet(page))?.changes).toEqual([{ field: "title", before: "Brotbackkurs", after: "Brotbackkurs am Hafen" }])
})

test("a tab still open on a draft that was published since does not write into the next draft", async ({ context, page, site }) => {
  await openKurs(page, site)
  await titel(page).fill("Brotbackkurs am Hafen")
  await titel(page).blur()
  await saved(page)
  const second = await context.newPage()
  await second.goto(page.url())
  await expect(titel(second)).toHaveValue("Brotbackkurs am Hafen")

  // The next draft counts its revs from 1 again, as the one the second tab still shows did.
  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
  await raum(page).fill("Keller")
  await raum(page).blur()
  await saved(page)

  await titel(second).fill("Aus dem alten Tab")
  await titel(second).blur()
  await expect(second.getByText("In einem anderen Tab wurde diese Seite inzwischen gespeichert.")).toBeVisible()
  await expect(raum(second)).toHaveValue("Keller")
  await expect(titel(second)).toHaveValue("Brotbackkurs am Hafen")
  expect((await changeSet(page))?.changes).toEqual([{ field: "raum", before: "Backstube", after: "Keller" }])
})

test("the panel never autosaves a value its own schema rejects", async ({ page, site }) => {
  const sent: Array<string> = []
  page.on("request", (request) => request.method() === "PUT" && sent.push(request.postData() ?? ""))
  await openKurs(page, site)

  await titel(page).fill("x".repeat(71))
  await expect(page.getByRole("alert")).toHaveText("! Höchstens 70 Zeichen, jetzt 71.")
  await raum(page).fill("Keller")
  await raum(page).blur()
  await expect(status(page)).toContainText("Noch nicht alles gespeichert")

  await page.getByRole("button", { name: "Veröffentlichen", exact: true }).click()
  await expect(titel(page), "The press leads to what is wrong.").toBeFocused()
  expect((await changeSet(page))?.changes).toEqual([{ field: "raum", before: "Backstube", after: "Keller" }])
  expect(sent.length).toBeGreaterThan(0)
  expect(sent.filter((body) => body.includes("x".repeat(71)))).toEqual([])
})

test("the panel follows the system's light and dark setting", async ({ page, site }) => {
  const background = () => page.evaluate(() => getComputedStyle(document.body).backgroundColor)
  await page.emulateMedia({ colorScheme: "light" })
  await page.goto(`${site.url}/panel/`)
  expect(await background()).toBe("rgb(229, 230, 226)")
  await page.emulateMedia({ colorScheme: "dark" })
  expect(await background()).toBe("rgb(22, 23, 24)")
})

for (const reducedMotion of ["no-preference", "reduce"] as const) {
  test(`with reducedMotion ${reducedMotion}, ${reducedMotion === "reduce" ? "no" : "a"} transition runs`, async ({ page, site }) => {
    await page.emulateMedia({ reducedMotion })
    await openKurs(page, site)
    // What follows the scroll, such as the shade at the card's foot, is never finished, and moves only with the hand.
    await page.evaluate(() => Promise.all(document.getAnimations().filter(({ timeline }) => timeline === document.timeline).map((animation) => animation.finished)))

    // In one step, since a transition can be over before a slow machine asks a second time.
    const running = await titel(page).evaluate((input) => {
      input.focus()
      return document.getAnimations().filter(({ timeline }) => timeline === document.timeline).length
    })
    if (reducedMotion === "reduce") expect(running).toBe(0)
    else expect(running).toBeGreaterThan(0)
  })
}

test("the tab says what the Site is called before anyone logs in, and leaves no Page's title behind", async ({ page, site }) => {
  await page.goto(`${site.url}/panel/`)
  await expect(page.getByLabel("E-Mail-Adresse")).toBeVisible()
  expect(await page.title()).toBe("Backstube Möwe")

  await openKurs(page, site)
  await expect(page).toHaveTitle("Brotbackkurs · Backstube Möwe")
  await logOut(page)
  await expect(page.getByLabel("E-Mail-Adresse")).toBeVisible()
  await expect(page).toHaveTitle("Backstube Möwe")
})

test("the Site serves the prebuilt panel as static files", async ({ page, site }) => {
  const index = await page.request.get(`${site.url}/panel/`)
  expect(index.headers()["content-type"]).toBe("text/html; charset=utf-8")
  expect(index.headers()["cache-control"]).toBe("no-cache")
  const script = /src="(\/panel\/assets\/[^"]+\.js)"/.exec(await index.text())?.[1]
  expect(script).toBeDefined()

  const asset = await page.request.get(`${site.url}${script}`)
  expect(asset.status()).toBe(200)
  expect(asset.headers()["content-type"]).toBe("text/javascript; charset=utf-8")
  expect(asset.headers()["cache-control"]).toBe("public, max-age=31536000, immutable")
  expect((await page.request.get(`${site.url}/panel/assets/..%2Fbootstrap.php`)).status()).toBe(404)
  expect((await page.request.get(`${site.url}/panel/nichts`)).status()).toBe(404)
})
