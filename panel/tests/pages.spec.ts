import { readdir, readFile } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test, unfold } from "./site.ts"

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(page.getByRole("navigation", { name: "Seiten" })).toBeVisible()
}

/** Opens a Page from the rail, which a narrow screen shows only while no Page is open. */
const open = async (page: Page, title: string) => {
  await page.getByRole("link", { name: "Leporello" }).click()
  if (title === "Brotbackkurs") await unfold(page)
  await page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: title, exact: true }).click()
  await expect(page.getByRole("region", { name: "Formular" })).toBeVisible()
}

const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const publish = async (page: Page) => {
  await page.getByRole("button", { name: "Veröffentlichen" }).click()
  await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
}
const address = (page: Page) => page.getByRole("textbox", { name: "Adresse", exact: true })
const under = (page: Page) => page.getByRole("combobox", { name: "Liegt unter" })
/** Puts the Page under another, found by a part of its name. */
const moveUnder = async (page: Page, title: string) => {
  await under(page).fill(title)
  await page.getByRole("option", { name: new RegExp(`^${title}`) }).click()
}
const english = (page: Page) => page.getByRole("textbox", { name: "Adresse auf Englisch" })
const problem = (page: Page, text: string) => page.getByRole("alert").filter({ hasText: text })

/** What a visitor gets at a URL, without following a redirect. */
const visit = async (page: Page, site: Site, path: string) => {
  const response = await page.request.get(`${site.url}${path}`, { maxRedirects: 0 })
  return { status: response.status(), location: response.headers().location ?? null, body: await response.text() }
}

/** The pending Change sets on disk, as Publish reads them. */
const pending = async (site: Site): Promise<ReadonlyArray<{ readonly changes: ReadonlyArray<{ readonly field: string; readonly before: unknown }> }>> => {
  const folder = join(site.root, "content/.changes/pending")
  const files = (await readdir(folder)).filter((file) => file.startsWith("cs_"))
  return Promise.all(files.map(async (file) => JSON.parse(await readFile(join(folder, file), "utf8"))))
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("a client creates a Termin from its Template, and its $page Change set goes live on Publish", async ({ page, site }) => {
      await logIn(page, site)
      await page.getByRole("link", { name: "+ Neue Seite" }).click()
      await page.getByRole("combobox", { name: "Vorlage" }).selectOption({ label: "Termin" })
      await page.getByRole("textbox", { name: "Titel" }).fill("Osterbacken für Kinder")
      await moveUnder(page, "Termine")
      await expect(address(page)).toHaveValue("osterbacken-fuer-kinder")
      await page.getByRole("button", { name: "Anlegen" }).click()

      await expect(status(page)).toContainText("Neue Seite, nicht veröffentlicht")
      const [created] = await pending(site)
      expect(created?.changes.map((change) => [change.field, change.before])).toEqual([
        ["$page", null],
        ["$path", null],
      ])
      await expect(page.getByRole("button", { name: "Veröffentlichen" })).toBeDisabled()
      await page.getByLabel("Beginn (Pflichtfeld)").fill("2027-03-27T10:00")
      const bild = page.getByRole("group", { name: "Bild (Pflichtfeld)" })
      await bild.getByRole("button", { name: "Aus der Mediathek" }).click()
      await bild.getByRole("radio", { name: "Ein Laib Brot" }).click()
      await expect(page.getByText("Gespeichert")).toBeVisible()
      await publish(page)

      const live = await visit(page, site, "/termine/osterbacken-fuer-kinder/")
      expect(live.status).toBe(200)
      expect(live.body).toContain(">Osterbacken für Kinder</h1>")
      await page.getByRole("link", { name: "Leporello" }).click()
      await unfold(page)
      await expect(page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: "Osterbacken für Kinder" })).toBeVisible()
    })

    test("a new Page has its place in its own preview, and promises no redirect from an address it never had", async ({ page, site }) => {
      await site.write("releases/test/site/templates/seite.php", `<nav><?php foreach ($page->ancestors() as $above): ?><?= $above->title() ?> › <?php endforeach ?><?= $page->title ?></nav>`)
      const hint = page.getByText("Die alte Adresse leitet nach dem Veröffentlichen auf die neue weiter.")
      await logIn(page, site)
      await page.getByRole("link", { name: "+ Neue Seite" }).click()
      await page.getByRole("combobox", { name: "Vorlage" }).selectOption({ label: "Seite" })
      await page.getByRole("textbox", { name: "Titel" }).fill("Anfahrt")
      await moveUnder(page, "Kontakt")
      await page.getByRole("button", { name: "Anlegen" }).click()

      await expect(page.frameLocator("iframe").getByText("Kontakt › Anfahrt")).toBeVisible()
      await expect(address(page)).toHaveValue("anfahrt")
      await expect(hint).toHaveCount(0)
      if (process.env.LEPORELLO_SHOTS !== undefined) await page.screenshot({ path: `${process.env.LEPORELLO_SHOTS}/neue-seite-${width}.png`, fullPage: true })
      await publish(page)
      await expect(hint).toBeVisible()
    })

    test("after a slug change is published, the old URL answers 301", async ({ page, site }) => {
      await logIn(page, site)
      await open(page, "Brotbackkurs")
      await address(page).fill("brotkurs")
      await expect(status(page)).toContainText("1 Änderung, nicht veröffentlicht")
      await publish(page)

      expect(await visit(page, site, "/termine/brotbackkurs/")).toMatchObject({ status: 301, location: "/termine/brotkurs/" })
      expect((await visit(page, site, "/termine/brotkurs/")).status).toBe(200)
    })

    test("moving a Page under another parent and deleting a Page both publish", async ({ page, site }) => {
      await logIn(page, site)
      await open(page, "Brotbackkurs")
      await moveUnder(page, "Kontakt")
      await expect(page.locator(".addr-pre").first()).toHaveText("/kontakt/")
      await publish(page)
      expect((await visit(page, site, "/kontakt/brotbackkurs/")).status).toBe(200)
      expect(await visit(page, site, "/termine/brotbackkurs/")).toMatchObject({ status: 301, location: "/kontakt/brotbackkurs/" })

      await open(page, "Über die Backstube")
      await page.getByRole("button", { name: "Seite löschen" }).click()
      await expect(status(page)).toContainText("Wird beim Veröffentlichen gelöscht")
      await expect(page.getByRole("textbox", { name: "Titel (Pflichtfeld)" })).toHaveCount(0)
      await page.getByRole("button", { name: "Veröffentlichen" }).click()

      await expect(page.getByText("Die Seite ist gelöscht.")).toBeVisible()
      await expect(page.getByRole("navigation", { name: "Seiten" })).toBeVisible()
      expect((await visit(page, site, "/backstube/")).status).toBe(410)
      await expect(page.getByRole("navigation", { name: "Seiten" }).getByRole("link", { name: "Über die Backstube" })).toHaveCount(0)
    })

    test("a move under its own child Page, a reserved address and a URL clash are refused in German at their place", async ({ page, site }) => {
      await logIn(page, site)
      await open(page, "Termine")
      await expect(page.getByRole("button", { name: "Seite löschen" })).toBeDisabled()
      await moveUnder(page, "Brotbackkurs")
      await expect(problem(page, "Eine Seite kann nicht unter eine ihrer eigenen Unterseiten wandern.")).toBeVisible()
      await expect(page.getByRole("button", { name: "Veröffentlichen" })).toBeDisabled()
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(problem(page, "Eine Seite kann nicht")).toHaveCount(0)

      await open(page, "Kontakt")
      await address(page).fill("panel")
      await expect(problem(page, "Diese Adresse braucht Leporello selbst. Wähl bitte eine andere.")).toBeVisible()
      await address(page).fill("termine")
      await expect(problem(page, "Unter dieser Adresse liegt schon eine Seite.")).toBeVisible()
      await address(page).fill("kontakt")
      await english(page).fill("contact")
      await expect(status(page)).toContainText("1 Änderung, nicht veröffentlicht")
      await publish(page)
      expect((await visit(page, site, "/en/contact/")).status).toBe(200)

      await open(page, "Termine")
      await english(page).fill("contact")
      await expect(problem(page, "Diese Adresse hat schon eine andere Seite.")).toBeVisible()
      expect(await pending(site)).toEqual([])
    })
  })
}

test("a new Page that is made slowly takes nobody away from the Page they opened since", async ({ page, site }) => {
  await logIn(page, site)
  const [asked, held] = [Promise.withResolvers<void>(), Promise.withResolvers<void>()]
  await page.route("**/panel/api/pages", async (route) => {
    if (route.request().method() !== "POST") return route.fallback()
    asked.resolve()
    await held.promise
    await route.continue()
  })
  await page.getByRole("link", { name: "+ Neue Seite" }).click()
  await page.getByRole("textbox", { name: "Titel" }).fill("Osterbacken")
  await page.getByRole("button", { name: "Anlegen" }).click()
  await asked.promise
  const rail = page.getByRole("navigation", { name: "Seiten" })
  await rail.getByRole("link", { name: "Kontakt" }).click()
  const titel = page.getByRole("textbox", { name: "Titel (Pflichtfeld)", exact: true })
  await expect(titel).toHaveValue("Kontakt")
  await titel.fill("Schreib uns")
  held.resolve()

  // The rail has the new Page as soon as the panel would have opened it.
  await expect(rail.getByRole("link", { name: "Osterbacken" })).toBeVisible()
  await expect(titel).toHaveValue("Schreib uns")
  await expect(rail.getByRole("link", { name: "Kontakt" })).toHaveAttribute("aria-current", "page")
  await expect(page).toHaveURL(/#\/seiten\/pg_01JFQ9K0NTAKT0000000000000$/)
})
