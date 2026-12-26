import { readdir, readFile, writeFile } from "node:fs/promises"
import { join } from "node:path"
import type { Page, Route } from "@playwright/test"
import { EMAIL, expect, KONTAKT, KURS, PASSWORD, type Site, test, unfold } from "./site.ts"

// "Gespeichert" is true, and the notice that something unsaved is back shows only when something was
// unsaved. What the server does not hold yet stays in the browser; what it took is dropped there, and
// so is everything at logout. What another tab saved over comes back only when the person says so. Nothing goes online while the server lacks part of the draft.
// With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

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
  await unfold(page)
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: title }).click()
  await expect(page.getByRole("region", { name: "Formular" })).toBeVisible()
}

/** Logs in again where the panel shows the login, on the Page that was open. */
const logInAgain = async (page: Page, site: Site) => {
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
}

/** Goes to another record at once, before the pause in typing ends that an autosave waits for. */
const jumpTo = (page: Page, id: string) => page.evaluate((record) => void (window.location.hash = `#/seiten/${record}`), id)

const titel = (page: Page) => page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const back = (page: Page) => page.getByText(/ist wieder da|sind wieder da/)

const draftTitle = (page: Page) =>
  page.evaluate(async (id) => {
    const body: { changeSet: { changes: ReadonlyArray<{ field: string; after: unknown }> } | null } = await (await fetch(`/panel/api/pages/${id}`)).json()
    return body.changeSet?.changes.find((change) => change.field === "title")?.after
  }, KURS)

const liveTitle = async (site: Site) => JSON.parse(await site.read("content/termine/brotbackkurs/page.json")).fields.title

const kept = (page: Page) => page.evaluate(() => Object.keys(localStorage).filter((key) => key.startsWith("leporello.unsaved.")))

/** No autosave reaches the server until the answer is called. */
const cutOff = async (page: Page) => {
  const url = "**/panel/api/pages/*/change-set"
  await page.route(url, (route) => (route.request().method() === "PUT" ? route.abort("failed") : route.fallback()))
  return () => page.unroute(url)
}

/** Holds each autosave of the Brotbackkurs for the test: `next` gives the next one the panel sends, and `letGo` holds none from then on. */
const holdSaves = async (page: Page) => {
  const arrived: Array<Route> = []
  const waiting: Array<(route: Route) => void> = []
  let holding = true
  await page.route(`**/panel/api/pages/${KURS}/change-set`, async (route) => {
    if (!holding || route.request().method() !== "PUT") return route.fallback()
    const next = waiting.shift()
    if (next === undefined) arrived.push(route)
    else next(route)
    return undefined
  })
  return {
    next: () =>
      new Promise<Route>((resolve) => {
        const route = arrived.shift()
        if (route === undefined) waiting.push(resolve)
        else resolve(route)
      }),
    letGo: async () => {
      holding = false
      for (const route of arrived.splice(0)) await route.continue()
    },
  }
}

/** The next time the Brotbackkurs is read, the answer the server gave then arrives a second late. */
const readLate = (page: Page) =>
  page.route(
    `**/panel/api/pages/${KURS}`,
    async (route) => {
      const response = await route.fetch()
      await new Promise((resolve) => setTimeout(resolve, 1000))
      await route.fulfill({ response })
    },
    { times: 1 },
  )

const draftFields = (page: Page) =>
  page.evaluate(async (id) => {
    const body: { changeSet: { changes: ReadonlyArray<{ field: string; after: unknown }> } | null } = await (await fetch(`/panel/api/pages/${id}/change-set`)).json()
    return body.changeSet?.changes.map(({ field, after }) => [field, after])
  }, KURS)

/** Hides or shows the tab, as switching to another app does. */
const setHidden = (page: Page, hidden: boolean) =>
  page.evaluate((state) => {
    Object.defineProperty(document, "visibilityState", { value: state, configurable: true })
    document.dispatchEvent(new Event("visibilitychange"))
  }, hidden ? "hidden" : "visible")

/** The same person saves the title of the Brotbackkurs in another browser, on top of what the server holds. */
const saveElsewhere = (page: Page, title: string) =>
  page.evaluate(
    async ([id, after]) => {
      const { csrf }: { csrf: string } = await (await fetch("/panel/api/session")).json()
      const { changeSet }: { changeSet: { id: string; rev: number } | null } = await (await fetch(`/panel/api/pages/${id}/change-set`)).json()
      const response = await fetch(`/panel/api/pages/${id}/change-set`, {
        method: "PUT",
        headers: { "Content-Type": "application/json", "X-Leporello-Csrf": csrf },
        body: JSON.stringify({ changeSet: changeSet?.id ?? null, rev: changeSet?.rev ?? 0, changes: [{ field: "title", before: "Brotbackkurs", after }] }),
      })
      if (!response.ok) throw new Error(`The other browser's save answered ${response.status}`)
    },
    [KURS, title],
  )

/** The sessions run out on the server. The browser's clock knows nothing of it. */
const runOut = async (site: Site) => {
  const sessions = join(site.root, "storage/sessions")
  for (const file of await readdir(sessions)) {
    const record = JSON.parse(await readFile(join(sessions, file), "utf8"))
    await writeFile(join(sessions, file), JSON.stringify({ ...record, expiresAt: Math.floor(Date.now() / 1000) - 1 }))
  }
}

const ranOut = (page: Page) => page.getByText("Deine Sitzung ist abgelaufen.")
const elsewhere = (page: Page) => page.getByText("In einem anderen Tab wurde diese Seite inzwischen gespeichert.")
const offer = (page: Page) => page.getByRole("region", { name: "Hier steht noch etwas, das nicht gespeichert ist" })

const shot = async (page: Page, name: string, width: number) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots !== undefined) await page.screenshot({ path: `${shots}/${name}-${width}.png`, animations: "disabled" })
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("the bar does not say Gespeichert while a value waits in the browser", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      await page.getByRole("textbox", { name: "Raum", exact: true }).fill("Hafenspeicher")
      await expect(status(page)).toContainText("Gespeichert")

      // A required title can't be empty, so the server never gets this one.
      await titel(page).fill("")
      await titel(page).blur()

      await expect(status(page)).toContainText("Noch nicht alles gespeichert")
      await expect(status(page)).not.toContainText("Gespeichert")
    })

    test("the bar does not say Gespeichert between an edit and its autosave", async ({ page, site }) => {
      await page.clock.install()
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      await expect(titel(page)).toHaveValue("Brotbackkurs")
      // The page's timers stand still, so the pause before the autosave never ends.
      await page.clock.pauseAt(Date.now() + 60_000)
      await titel(page).fill("Brotbackkurs am Hafen")

      await expect(status(page)).toContainText("1 Änderung, nicht veröffentlicht")
      await expect(status(page)).toContainText("Wird gespeichert …")
      expect(await draftTitle(page)).toBeUndefined()

      await page.clock.resume()
      await expect(status(page)).toContainText("Gespeichert")
      expect(await draftTitle(page)).toBe("Brotbackkurs am Hafen")
    })

    test("Publish puts nothing online while the last edit is not saved, and says why", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      await titel(page).fill("Brotbackkurs am Hafen")
      await expect(status(page)).toContainText("Gespeichert")
      const reconnect = await cutOff(page)
      await titel(page).fill("Brotbackkurs am Deich")
      await page.getByRole("button", { name: "Veröffentlichen" }).click()

      const why = page.getByText("Noch nicht veröffentlicht. Deine letzten Änderungen ließen sich gerade nicht speichern.")
      await expect(why).toBeInViewport()
      await expect(status(page)).toContainText("Nicht gespeichert")
      await expect(titel(page)).toHaveValue("Brotbackkurs am Deich")
      expect(await liveTitle(site)).toBe("Brotbackkurs")
      await shot(page, "veroeffentlichen-nicht-gespeichert", width)

      await reconnect()
      await page.getByRole("button", { name: "Veröffentlichen" }).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      await expect(why).toHaveCount(0)
      expect(await liveTitle(site)).toBe("Brotbackkurs am Deich")
    })

    test("logging out names what was not saved, of every Page, and drops it only when the person says so", async ({ page, site }) => {
      await logIn(page, site)
      for (const [id, title] of [
        [KONTAKT, "Kontakt"],
        [KURS, "Brotbackkurs"],
      ] as const) {
        await openPage(page, title)
        await expect(titel(page)).toHaveValue(title)
        // A required title can't be empty, so only the browser has this.
        await titel(page).fill("")
        await titel(page).blur()
        await expect.poll(() => kept(page)).toContainEqual(expect.stringContaining(id))
      }
      await page.getByRole("link", { name: "Leporello" }).click()
      await openPage(page, "Brotbackkurs")
      await expect(titel(page)).toHaveValue("")

      // On a phone the rail with "Abmelden" shows on the start screen.
      if (width < 900) await page.getByRole("link", { name: "Leporello" }).click()
      await page.getByRole("button", { name: "Abmelden" }).click()
      const asked = page.getByRole("dialog", { name: "Noch nicht alles gespeichert" })
      await expect(asked.getByRole("listitem")).toHaveCount(2)
      await expect(asked).toContainText("Änderungen an Brotbackkurs")
      await expect(asked).toContainText("Änderungen an Kontakt")
      await shot(page, "abmelden", width)
      await asked.getByRole("link", { name: "Kontakt" }).click()
      await expect(asked).toHaveCount(0)
      await expect(titel(page)).toHaveValue("")
      expect(await kept(page)).toHaveLength(2)

      if (width < 900) await page.getByRole("link", { name: "Leporello" }).click()
      await page.getByRole("button", { name: "Abmelden" }).click()
      await asked.getByRole("button", { name: "Trotzdem abmelden" }).click()
      await expect(page.getByRole("button", { name: "Anmelden", exact: true })).toBeVisible()
      expect(await kept(page)).toEqual([])

      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      await expect(titel(page)).toHaveValue("Brotbackkurs")
      await expect(back(page)).toHaveCount(0)
    })

    test("what was typed in a Field the website has no more is shown to copy, and the rest comes back", async ({ page, site, context }) => {
      await context.grantPermissions(["clipboard-read", "clipboard-write"])
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      const reconnect = await cutOff(page)
      await page.getByRole("textbox", { name: "Raum", exact: true }).fill("Hafenspeicher, zweiter Stock")
      await titel(page).fill("Brotbackkurs am Hafen")
      await expect(status(page)).toContainText("Nicht gespeichert")
      const schema = "releases/test/site/schema.php"
      await site.write(schema, (await site.read(schema)).replace("            Text::make('raum', 'Raum')->translatable(false),\n", ""))
      await expect.poll(async () => (await page.request.get(`${site.url}/panel/api/schema`)).text()).not.toContain('"raum"')
      await reconnect()

      await page.reload()

      const gone = page.getByRole("region", { name: "Das Feld „Raum“ gibt es so nicht mehr" })
      await expect(gone).toContainText("Hafenspeicher, zweiter Stock")
      await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")
      await expect.poll(() => draftTitle(page)).toBe("Brotbackkurs am Hafen")
      await shot(page, "feld-weg", width)
      await gone.getByRole("button", { name: "Text kopieren" }).click()
      await expect(gone.getByRole("button", { name: "Kopiert" })).toBeVisible()
      expect(await page.evaluate(() => navigator.clipboard.readText())).toBe("Hafenspeicher, zweiter Stock")

      // Undecided, it is still there the next time.
      await page.reload()
      await expect(gone).toContainText("Hafenspeicher, zweiter Stock")
      await gone.getByRole("button", { name: "Brauche ich nicht mehr" }).click()
      await expect(gone).toHaveCount(0)
      await expect(status(page)).toContainText("Gespeichert")
      await expect.poll(() => kept(page)).toEqual([])
    })

    test("what another tab saved over is offered, and goes back in only when the person says so", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      await expect(titel(page)).toHaveValue("Brotbackkurs")
      await saveElsewhere(page, "Brotbackkurs im Winter")
      await titel(page).fill("Brotbackkurs am Hafen")

      await expect(elsewhere(page)).toBeVisible()
      await expect(titel(page)).toHaveValue("Brotbackkurs im Winter")
      await expect(offer(page)).toContainText("Brotbackkurs am Hafen")
      await shot(page, "nicht-gespeichert-angeboten", width)

      // Undecided, it is still there the next time.
      await page.reload()
      await expect(offer(page)).toContainText("Brotbackkurs am Hafen")
      await expect(titel(page)).toHaveValue("Brotbackkurs im Winter")
      expect(await draftTitle(page)).toBe("Brotbackkurs im Winter")

      await offer(page).getByRole("button", { name: "Meine Fassung einsetzen" }).click()
      await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")
      await expect(offer(page)).toHaveCount(0)
      await expect.poll(() => draftTitle(page)).toBe("Brotbackkurs am Hafen")
      await expect(status(page)).toContainText("Gespeichert")
      await expect.poll(() => kept(page)).toEqual([])

      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(titel(page)).toHaveValue("Brotbackkurs im Winter")
    })

    test("what was offered stays an offer when the Page has no draft again, after a Publish or another tab's undo", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      await saveElsewhere(page, "Brotbackkurs im Winter")
      await titel(page).fill("Brotbackkurs am Hafen")
      await expect(offer(page)).toContainText("Brotbackkurs am Hafen")

      await page.getByRole("button", { name: "Veröffentlichen" }).click()
      await expect(status(page)).toContainText("Veröffentlicht")
      await page.reload()
      await expect(offer(page)).toContainText("Brotbackkurs am Hafen")
      await expect(titel(page)).toHaveValue("Brotbackkurs im Winter")
      // As long as an autosave takes to start.
      await page.waitForTimeout(1500)
      expect(await draftTitle(page)).toBeUndefined()

      await offer(page).getByRole("button", { name: "Meine Fassung verwerfen" }).click()
      await expect(offer(page)).toHaveCount(0)
      expect(await kept(page)).toEqual([])
    })
  })
}

test("what is typed while Publish checks the live Site goes online too", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  await titel(page).fill("Brotbackkurs am Hafen")
  await expect(status(page)).toContainText("Gespeichert")
  const [asked, held] = [Promise.withResolvers<void>(), Promise.withResolvers<void>()]
  await page.route(`**/panel/api/pages/${KURS}/change-set`, async (route) => {
    if (route.request().method() !== "GET") return route.fallback()
    asked.resolve()
    await held.promise
    await route.continue()
  })
  await page.getByRole("button", { name: "Veröffentlichen" }).click()
  await asked.promise
  await titel(page).fill("Brotbackkurs am Deich")
  held.resolve()

  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
  expect(await liveTitle(site)).toBe("Brotbackkurs am Deich")
})

test("what is typed while a Publish is on its way stays, as the next draft", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  await titel(page).fill("Brotbackkurs am Hafen")
  await expect(status(page)).toContainText("Gespeichert")
  const [asked, held] = [Promise.withResolvers<void>(), Promise.withResolvers<void>()]
  await page.route("**/change-set/publish", async (route) => {
    asked.resolve()
    await held.promise
    await route.continue()
  })
  await page.getByRole("button", { name: "Veröffentlichen" }).click()
  await asked.promise
  await titel(page).fill("Brotbackkurs am Deich")
  // Leaving the Field asks for an autosave at once.
  await titel(page).blur()
  held.resolve()

  await expect.poll(() => liveTitle(site)).toBe("Brotbackkurs am Hafen")
  await expect(back(page)).toBeVisible()
  await expect(titel(page)).toHaveValue("Brotbackkurs am Deich")
  await expect.poll(() => draftTitle(page)).toBe("Brotbackkurs am Deich")
})

test("a Publish that answers after the person went on leaves them on the Page they are on", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  await titel(page).fill("Brotbackkurs am Hafen")
  await expect(status(page)).toContainText("Gespeichert")
  const [asked, held] = [Promise.withResolvers<void>(), Promise.withResolvers<void>()]
  await page.route("**/change-set/publish", async (route) => {
    asked.resolve()
    await held.promise
    await route.continue()
  })
  await page.getByRole("button", { name: "Veröffentlichen" }).click()
  await asked.promise
  await openPage(page, "Kontakt")
  await expect(titel(page)).toHaveValue("Kontakt")
  // An edit made before the answer is saved once it is there, on the Page it was made on.
  await titel(page).fill("Schreib uns")
  await titel(page).blur()
  const saving = page.waitForRequest((request) => request.method() === "PUT")
  held.resolve()

  expect((await saving).url()).toContain(KONTAKT)
  await expect(status(page)).toContainText("Gespeichert")
  await expect(titel(page)).toHaveValue("Schreib uns")
  expect(await liveTitle(site)).toBe("Brotbackkurs am Hafen")
})

test("a save that arrives after the person left the Page leaves nothing behind to bring back", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  const held = Promise.withResolvers<void>()
  await page.route(`**/panel/api/pages/${KURS}/change-set`, async (route) => {
    if (route.request().method() === "PUT") await held.promise
    await route.continue()
  })
  await titel(page).fill("Brotbackkurs am Hafen")
  const answered = page.waitForResponse((response) => response.request().method() === "PUT" && response.url().endsWith("/change-set"))
  await openPage(page, "Kontakt")
  held.resolve()
  await answered
  await expect.poll(() => draftTitle(page)).toBe("Brotbackkurs am Hafen")
  await page.unrouteAll({ behavior: "wait" })

  await saveElsewhere(page, "Brotbackkurs im Winter")

  await openPage(page, "Brotbackkurs")
  await expect(titel(page)).toHaveValue("Brotbackkurs im Winter")
  await expect(back(page)).toHaveCount(0)
})

test("an edit goes to the server when the browser's back button leaves the Page", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Kontakt")
  await openPage(page, "Brotbackkurs")
  await titel(page).fill("Brotbackkurs am Hafen")
  await page.goBack()
  await expect.poll(() => draftTitle(page)).toBe("Brotbackkurs am Hafen")

  await openPage(page, "Brotbackkurs")
  await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")
  await expect(back(page)).toHaveCount(0)
})

test("a Translation the server holds does not come back as unsaved after a reload", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  await page.getByRole("group", { name: "Sprache der Seite" }).getByRole("button", { name: "Englisch" }).click()
  const title = page.getByRole("region", { name: "Formular" }).getByRole("textbox", { name: "Titel (Englisch)", exact: true })
  await title.fill("Bread class")
  await page.reload()

  await expect(status(page)).toContainText("Gespeichert")
  await expect(back(page)).toHaveCount(0)
})

test("a refusal that comes before the answer to the save that overtook it leaves what was typed since", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  const saves = await holdSaves(page)
  await titel(page).fill("Brotbackkurs am Hafen")
  const first = await saves.next()
  await titel(page).fill("Brotbackkurs am Deich")
  await setHidden(page, true)
  // The server takes the save sent as the tab hid first, and refuses the one sent before it.
  const second = await saves.next()
  const taken = await second.fetch()
  expect(taken.status()).toBe(200)
  const refused = await first.fetch()
  expect(refused.status()).toBe(409)
  await setHidden(page, false)
  await titel(page).fill("Brotbackkurs am Strand")

  const heard = page.waitForResponse((response) => response.status() === 409)
  await first.fulfill({ response: refused })
  await (await heard).finished()
  // Time for the panel to act on the refusal alone.
  await page.evaluate(() => new Promise((resolve) => setTimeout(resolve, 200)))
  await second.fulfill({ response: taken })
  await saves.letGo()

  await expect.poll(() => draftTitle(page)).toBe("Brotbackkurs am Strand")
  await expect(titel(page)).toHaveValue("Brotbackkurs am Strand")
  await expect(status(page)).toContainText("Gespeichert")
  await expect(elsewhere(page)).toHaveCount(0)
})

test("a save whose answer got lost does not pass for another tab's", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  const saves = await holdSaves(page)
  await titel(page).fill("Brotbackkurs am Hafen")
  const first = await saves.next()
  expect((await first.fetch()).status()).toBe(200)
  await titel(page).fill("Brotbackkurs am Deich")
  await first.abort("connectionreset")
  await saves.letGo()

  await expect(status(page)).toContainText("Gespeichert")
  await expect(titel(page)).toHaveValue("Brotbackkurs am Deich")
  expect(await draftTitle(page)).toBe("Brotbackkurs am Deich")
  await expect(elsewhere(page)).toHaveCount(0)
})

test("a save refused after the person left the Page does not come back over what another tab saved", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  const saves = await holdSaves(page)
  await titel(page).fill("Brotbackkurs am Hafen")
  await jumpTo(page, KONTAKT)
  await expect(titel(page)).toHaveValue("Kontakt")
  const leaving = await saves.next()
  await saves.letGo()
  await saveElsewhere(page, "Brotbackkurs im Winter")
  const refused = page.waitForResponse((response) => response.status() === 409)
  await leaving.continue()
  await (await refused).finished()

  await openPage(page, "Brotbackkurs")
  await expect(titel(page)).toHaveValue("Brotbackkurs im Winter")
  await expect(offer(page)).toContainText("Brotbackkurs am Hafen")
  expect(await draftTitle(page)).toBe("Brotbackkurs im Winter")

  await offer(page).getByRole("button", { name: "Meine Fassung verwerfen" }).click()
  await expect(offer(page)).toHaveCount(0)
  expect(await kept(page)).toEqual([])
  await page.reload()
  await expect(titel(page)).toHaveValue("Brotbackkurs im Winter")
  await expect(offer(page)).toHaveCount(0)
})

test("putting one's own version back in leaves alone what another tab saved in another Section", async ({ context, page, site }) => {
  await logIn(page, site)
  await openPage(page, "Über die Backstube")
  const heading = (on: Page) => on.getByRole("region", { name: "Formular" }).getByRole("textbox", { name: /^Überschrift/ })
  const openSection = (on: Page, position: number) => on.getByRole("button", { name: new RegExp(`^Abschnitt ${position}:`) }).first().click()
  await openSection(page, 1)
  await expect(heading(page)).toHaveValue("Brot vom Hafen")
  const second = await context.newPage()
  await second.goto(page.url())
  await openSection(second, 2)
  await heading(second).fill("Geöffnet")
  await expect(status(second)).toContainText("Gespeichert")

  await heading(page).fill("Brot vom Watt")
  await expect(offer(page)).toContainText("Brot vom Watt")
  await expect(offer(page)).not.toContainText("Geöffnet")
  await offer(page).getByRole("button", { name: "Meine Fassung einsetzen" }).click()
  await expect(status(page)).toContainText("2 Änderungen")
  await expect(status(page)).toContainText("Gespeichert")
  await page.reload()
  await openSection(page, 1)
  await expect(heading(page)).toHaveValue("Brot vom Watt")
  await openSection(page, 2)
  await expect(heading(page)).toHaveValue("Geöffnet")
})

test("the panel says so when the last edits on a Page the person left did not reach the server", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  await expect(titel(page)).toHaveValue("Brotbackkurs")
  const reconnect = await cutOff(page)
  await titel(page).fill("Brotbackkurs am Hafen")
  await openPage(page, "Kontakt")
  await expect(titel(page)).toHaveValue("Kontakt")
  const left = page.getByRole("status").filter({ hasText: "Deine letzten Änderungen an „Brotbackkurs am Hafen“ sind noch nicht gespeichert." })
  await expect(left).toBeVisible()

  await reconnect()
  await left.getByRole("link", { name: "Seite öffnen" }).click()
  await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")
  await expect.poll(() => draftTitle(page)).toBe("Brotbackkurs am Hafen")
  await expect(left).toHaveCount(0)
})

test("a save that hears after the person left the Page that the session ran out asks for the login and loses nothing", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  const saves = await holdSaves(page)
  await titel(page).fill("Brotbackkurs am Hafen")
  await jumpTo(page, KONTAKT)
  await expect(titel(page)).toHaveValue("Kontakt")
  const leaving = await saves.next()
  await saves.letGo()
  await runOut(site)
  await leaving.continue()
  await expect(ranOut(page)).toBeVisible()

  await logInAgain(page, site)
  await expect(titel(page)).toHaveValue("Kontakt")
  await openPage(page, "Brotbackkurs")
  await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")
  await expect(back(page)).toBeVisible()
  await expect.poll(() => draftTitle(page)).toBe("Brotbackkurs am Hafen")
})

test("a browser whose clock lags the server keeps the edits of a session that ran out, in each tab", async ({ context, page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  const second = await context.newPage()
  await second.goto(`${site.url}/panel/#/seiten/${KONTAKT}`)
  await expect(titel(second)).toHaveValue("Kontakt")
  // The session runs out on the server while the browser still counts two seconds.
  const { expiresAt } = await page.evaluate(async (): Promise<{ expiresAt: string }> => (await fetch("/panel/api/session")).json())
  for (const tab of [page, second]) await tab.clock.setFixedTime(Date.parse(expiresAt) - 2000)
  await runOut(site)
  await titel(page).fill("Brotbackkurs am Hafen")
  await expect(ranOut(page)).toBeVisible()
  await titel(second).fill("Schreib uns")
  await expect(ranOut(second)).toBeVisible()

  for (const tab of [page, second]) await tab.clock.setFixedTime(Date.now())
  await logInAgain(page, site)
  await expect(titel(page)).toHaveValue("Brotbackkurs am Hafen")
  await openPage(page, "Kontakt")
  await expect(titel(page)).toHaveValue("Schreib uns")
})

test("what was typed in a Section's Field the website has no more is shown to copy, and keeps nothing from being saved", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Über die Backstube")
  await page.getByRole("navigation", { name: "Abschnitte" }).getByRole("button", { name: /^Abschnitt 2:/ }).click()
  const reconnect = await cutOff(page)
  const heading = page.getByRole("region", { name: "Formular" }).getByRole("textbox", { name: "Überschrift" })
  await heading.fill("Offen ab sechs")
  await expect(status(page)).toContainText("Nicht gespeichert")
  const schema = "releases/test/site/schema.php"
  const php = await site.read(schema)
  const at = php.indexOf("SectionType::make('oeffnungszeiten'")
  await site.write(schema, php.slice(0, at) + php.slice(at).replace(/\n *Text::make\('titel'[^\n]*/, ""))
  await expect.poll(async () => JSON.parse(await (await page.request.get(`${site.url}/panel/api/schema`)).text()).sectionTypes.oeffnungszeiten.fields.map(({ name }: { name: string }) => name)).not.toContain("titel")
  await reconnect()

  await page.reload()

  const gone = page.getByRole("region", { name: "Das Feld „Überschrift“ gibt es so nicht mehr" })
  await expect(gone).toContainText("Offen ab sechs")
  await expect(status(page)).toContainText("Alles ist veröffentlicht")
  await titel(page).fill("Die Backstube")
  await expect(status(page)).toContainText("Gespeichert")
})

test("a session that was ended takes what a tab had not saved with it", async ({ context, page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  await expect(titel(page)).toHaveValue("Brotbackkurs")
  const second = await context.newPage()
  await second.goto(`${site.url}/panel/`)
  await second.getByRole("button", { name: "Abmelden" }).click()
  await expect(second.getByRole("button", { name: "Anmelden", exact: true })).toBeVisible()

  await titel(page).fill("Brotbackkurs am Hafen")
  await expect(ranOut(page)).toBeVisible()
  expect(await kept(page)).toEqual([])
})

test("what is typed while the draft is being scheduled is the next draft", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  await titel(page).fill("Brotbackkurs am Hafen")
  await expect(status(page)).toContainText("Gespeichert")
  const [asked, held] = [Promise.withResolvers<void>(), Promise.withResolvers<void>()]
  await page.route("**/change-set/schedule", async (route) => {
    asked.resolve()
    await held.promise
    await route.continue()
  })
  await page.getByRole("button", { name: "Einplanen" }).click()
  const planning = page.getByRole("region", { name: "Einplanen" })
  await planning.getByLabel("Online ab").fill(`${new Date().getFullYear() + 1}-12-24T00:00`)
  await planning.getByRole("button", { name: "Einplanen" }).click()
  await asked.promise
  await page.getByRole("textbox", { name: "Raum", exact: true }).fill("Hafenspeicher")
  await readLate(page)
  held.resolve()

  await expect(page.getByRole("region", { name: "Auf dieser Seite geplant" })).toBeVisible()
  await expect(back(page)).toBeVisible()
  await expect(page.getByRole("textbox", { name: "Raum", exact: true })).toHaveValue("Hafenspeicher")
  await expect(titel(page)).toHaveValue("Brotbackkurs")
  await expect(offer(page)).toHaveCount(0)
  await expect.poll(() => draftFields(page)).toEqual([["raum", "Hafenspeicher"]])
})

test("what is typed while a Publish is on its way still shows when the Page is slow to load again", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  await titel(page).fill("Brotbackkurs am Hafen")
  await expect(status(page)).toContainText("Gespeichert")
  const [asked, held] = [Promise.withResolvers<void>(), Promise.withResolvers<void>()]
  await page.route("**/change-set/publish", async (route) => {
    asked.resolve()
    await held.promise
    await route.continue()
  })
  await page.getByRole("button", { name: "Veröffentlichen" }).click()
  await asked.promise
  await page.getByRole("textbox", { name: "Raum", exact: true }).fill("Hafenspeicher")
  await readLate(page)
  held.resolve()

  await expect(back(page)).toBeVisible()
  await expect(page.getByRole("textbox", { name: "Raum", exact: true })).toHaveValue("Hafenspeicher")
  await expect.poll(() => draftFields(page)).toEqual([["raum", "Hafenspeicher"]])
  await expect(elsewhere(page)).toHaveCount(0)
})

test("a tab that has nothing unsaved leaves alone what another tab keeps in the browser", async ({ context, page, site }) => {
  await logIn(page, site)
  await openPage(page, "Brotbackkurs")
  await titel(page).fill("Brotbackkurs am Hafen")
  await expect(status(page)).toContainText("Gespeichert")
  const second = await context.newPage()
  await second.goto(page.url())
  await expect(titel(second)).toHaveValue("Brotbackkurs am Hafen")
  // A required title can't be empty, so only the browser has this.
  await titel(second).fill("")
  await expect.poll(() => kept(second)).toHaveLength(1)

  // The first tab's window comes back, and it asks the server how things stand.
  const asked = page.waitForResponse((response) => response.url().endsWith(`/pages/${KURS}/change-set`))
  await page.evaluate(() => window.dispatchEvent(new Event("focus")))
  await (await asked).finished()
  await page.evaluate(() => new Promise((resolve) => setTimeout(resolve, 200)))
  await second.reload()
  await expect(titel(second)).toHaveValue("")
  await expect(back(second)).toBeVisible()
})
