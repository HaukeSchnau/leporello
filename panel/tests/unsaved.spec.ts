import type { Page } from "@playwright/test"
import { EMAIL, expect, KONTAKT, KURS, PASSWORD, type Site, test, unfold } from "./site.ts"

// "Gespeichert" is true, and the notice that something unsaved is back shows only when something was
// unsaved. What the server does not hold yet stays in the browser; what it took is dropped there, and
// so is everything at logout. Nothing goes online while the server lacks part of the draft.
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

    test("logging out drops what was not saved, of every Page", async ({ page, site }) => {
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
      await expect(page.getByRole("button", { name: "Anmelden", exact: true })).toBeVisible()
      expect(await kept(page)).toEqual([])

      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      await expect(titel(page)).toHaveValue("Brotbackkurs")
      await expect(back(page)).toHaveCount(0)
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

  // The person goes on in another browser.
  const csrf = await page.evaluate(async () => {
    const body: { csrf: string } = await (await fetch("/panel/api/session")).json()
    return body.csrf
  })
  await page.evaluate(
    async ([id, token]) => {
      const { changeSet }: { changeSet: { id: string; rev: number } } = await (await fetch(`/panel/api/pages/${id}/change-set`)).json()
      await fetch(`/panel/api/pages/${id}/change-set`, {
        method: "PUT",
        headers: { "Content-Type": "application/json", "X-Leporello-Csrf": token ?? "" },
        body: JSON.stringify({ changeSet: changeSet.id, rev: changeSet.rev, changes: [{ field: "title", before: "Brotbackkurs", after: "Brotbackkurs im Winter" }] }),
      })
    },
    [KURS, csrf],
  )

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
