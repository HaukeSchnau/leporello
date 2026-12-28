import type { Page } from "@playwright/test"
import { EMAIL, expect, KONTAKT, KURS, PASSWORD, type Site, test } from "./site.ts"

// Whatever a person sees on the page, one click leads to where it is kept: to its Field, also when the template
// takes the text apart or puts words around it, or to the Page it belongs to. The page follows the form the same way.

const BACKSTUBE = "pg_01JFQ9ABSCHN1TTE0000000000"
const HERO = "inhalt/se_01JFQA0HER0000000000000000"

const TERMIN = `<?php /** @var \\Site\\TerminPage $page */ /** @var \\Leporello\\Render\\Listing $pages */ ?>
<h1><?= $page->title ?></h1>
<p><a class="sprung" href="#unten">Nach unten</a></p>
<ul class="zeilen"><?php foreach (explode("\\n", $page->untertitel->raw()) as $zeile): ?><li>… <?= htmlspecialchars(trim($zeile)) ?></li><?php endforeach ?></ul>
<p class="gruss">Herzlich willkommen</p>
<ul class="andere"><?php foreach ($pages->of(\\Site\\SeitePage::class) as $seite): ?><li><span class="name"><?= mb_strtoupper($seite->title->raw()) ?></span> <a class="mehr" href="<?= $seite->url() ?>">Mehr erfahren</a></li><?php endforeach ?></ul>
<div style="height: 1800px"></div>
<h2 id="unten">Ganz unten</h2>
<p class="tel">Ruf an: <?= htmlspecialchars($page->telefon->raw()) ?></p>
<div style="height: 900px"></div>
`

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(page.getByRole("navigation", { name: "Bereiche" })).toBeVisible()
}
const openKurs = async (page: Page, site: Site) => {
  await site.write("releases/test/site/templates/termin.php", TERMIN)
  await logIn(page, site)
  await page.goto(`${site.url}/panel/#/seiten/${KURS}`)
  await expect(canvas(page).getByRole("heading", { level: 1 })).toHaveText("Brotbackkurs")
  await expect(input(page, "Untertitel")).toBeVisible()
}

const canvas = (page: Page) => page.frameLocator('iframe[title="Vorschau der Seite"]')
const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const input = (page: Page, name: string) => card(page).getByRole("textbox", { name, exact: true })
const note = (page: Page) => page.getByRole("group", { name: "Woher dieser Text kommt" })
/** What stands behind the cursor in a box of the form. */
const behindCursor = (box: ReturnType<typeof input>) => box.evaluate((element: HTMLTextAreaElement) => element.value.slice(element.selectionStart ?? 0))

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 844 } })

    test("a click on a line the template altered puts the cursor at the same words in the form", async ({ page, site }) => {
      await openKurs(page, site)
      const line = canvas(page).locator(".zeilen li").nth(1)
      await expect(line).toHaveText("… mit Anna aus der Backstube")

      await line.click({ position: { x: 26, y: 8 } })

      const field = input(page, "Untertitel")
      await expect(field).toBeFocused()
      await expect(field).toBeInViewport()
      expect(await behindCursor(field), "The second line, not the start of the text.").toMatch(/^[mit ]*Anna aus der Backstube$/)
      await page.keyboard.type("X")
      await expect(line).toContainText("X")
    })

    test("a text of another Page says whose it is and leads to its Field there", async ({ page, site }) => {
      await openKurs(page, site)

      await canvas(page).locator(".andere .name", { hasText: "KONTAKT" }).click()
      await expect(note(page)).toContainText("Steht auf der Seite Kontakt")
      await expect(note(page)).toBeInViewport({ ratio: 1 })
      await page.keyboard.press("Escape")
      await expect(note(page)).toHaveCount(0)

      await canvas(page).locator(".andere .name", { hasText: "KONTAKT" }).click()
      await note(page).getByRole("button", { name: "Dort ändern" }).click()
      await expect(page).toHaveURL(`${site.url}/panel/#/seiten/${KONTAKT}`)
      await expect(input(page, "Titel (Pflichtfeld)")).toBeFocused()
    })

    test("a link to a place on the page goes there, and one to another Page says which", async ({ page, site }) => {
      await openKurs(page, site)

      await canvas(page).locator(".andere li", { hasText: "KONTAKT" }).locator(".mehr").click()
      await expect(note(page)).toContainText("Führt zur Seite Kontakt")
      await expect(note(page).getByRole("button", { name: "Seite öffnen" })).toBeVisible()

      await canvas(page).locator(".sprung").click()
      await expect(canvas(page).locator("#unten")).toBeInViewport()
      await expect(note(page)).toHaveCount(0)
    })

    test("a word of the template leads nowhere and does not look as if it did", async ({ page, site }) => {
      await openKurs(page, site)
      const word = canvas(page).locator(".gruss")
      await word.click()

      await expect(note(page)).toHaveCount(0)
      await expect(card(page).locator(".fe[data-selected]")).toHaveCount(0)
      await expect(word).toHaveCSS("cursor", "default")
      await expect(word).not.toHaveAttribute("data-leporello-hit")
    })
  })
}

test.describe("beside the form", () => {
  test.use({ viewport: { width: 1440, height: 844 } })

  test("what a click leads from shows it under the pointer", async ({ page, site }) => {
    await openKurs(page, site)
    const line = canvas(page).locator(".zeilen li").first()
    await line.hover()
    await expect(line).toHaveCSS("cursor", "pointer")
    await canvas(page).locator(".gruss").hover()
    await expect(line).not.toHaveAttribute("data-leporello-hit")
  })

  test("the page comes along to what someone works on in the form, and stays while they type", async ({ page, site }) => {
    await openKurs(page, site)
    const tel = canvas(page).locator(".tel")
    await expect(tel).not.toBeInViewport()

    await input(page, "Telefon").click()
    await expect(tel).toBeInViewport({ ratio: 1 })

    const at = await page.evaluate(() => window.scrollY)
    await page.keyboard.press("End")
    await page.keyboard.type("12345", { delay: 60 })
    await expect(tel).toContainText("12345")
    expect(await page.evaluate(() => window.scrollY)).toBe(at)
  })

  test("an entry just added comes into sight once the page has it", async ({ page, site }) => {
    const file = "releases/test/site/templates/abschnitte.php"
    await site.write(file, (await site.read(file)).replace("<?php foreach", '<div style="height: 2400px"></div><?php foreach'))
    await logIn(page, site)
    await page.goto(`${site.url}/panel/#/seiten/${BACKSTUBE}`)
    await page.getByRole("navigation", { name: "Abschnitte" }).getByRole("button", { name: /^Abschnitt 2:/ }).click()
    await page.evaluate(() => window.scrollTo(0, 0))

    await card(page).getByRole("button", { name: "Eintrag hinzufügen", exact: true }).click()
    await expect(canvas(page).getByText("Mo–Fr"), "Where the new one will stand.").toBeInViewport()
    await page.evaluate(() => window.scrollTo(0, 0))
    await page.keyboard.type("Feiertags")
    await expect(canvas(page).getByText("Feiertags")).toBeInViewport()
  })

  test("a click into a long text moves nothing, so a second one hits the same word", async ({ page, site }) => {
    const file = "releases/test/site/sections/hero.php"
    await site.write(file, (await site.read(file)).replace(/<h2/, '<h2 style="font-size: 200px; line-height: 1.2; padding-bottom: 900px"'))
    await logIn(page, site)
    await page.goto(`${site.url}/panel/#/seiten/${BACKSTUBE}`)
    const text = canvas(page).locator(`[data-leporello-field="${HERO}/titel"]`)
    await expect(text).toBeVisible()
    await expect(card(page).locator(".fe").first()).toBeVisible()
    // Its first line is just above the bar's lower edge.
    await page.evaluate(() => {
      const frame = document.querySelector("iframe")
      const top = frame?.contentDocument?.querySelector("[data-leporello-field$='/titel']")?.getBoundingClientRect().top ?? 0
      window.scrollBy({ top: (frame?.getBoundingClientRect().top ?? 0) + top - 20, behavior: "instant" })
    })
    const [at, box] = [await page.evaluate(() => window.scrollY), await text.boundingBox()]

    // Its second line, which is in plain sight.
    await page.mouse.click((box?.x ?? 0) + 250, 380)
    await expect(canvas(page).locator("[data-leporello-editing]")).toHaveCount(1)
    await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))))
    expect(await page.evaluate(() => window.scrollY)).toBe(at)
  })

  test("what someone types shows at once, before it is saved, and is saved though they never pause", async ({ page, site }) => {
    await logIn(page, site)
    await page.goto(`${site.url}/panel/#/seiten/${BACKSTUBE}`)
    await page.getByRole("navigation", { name: "Abschnitte" }).getByRole("button", { name: /^Abschnitt 1:/ }).click()
    const saves: Array<string> = []
    // No save is answered, so nothing on the page can come from the server.
    await page.route("**/change-set", (route) => void saves.push(route.request().method()))
    const field = input(page, "Überschrift (Pflichtfeld)")
    await field.press("End")
    await page.keyboard.type(" und noch viel mehr davon", { delay: 80 })

    expect(saves, "Two seconds without a pause of 600 ms.").toContain("PUT")
    await expect(canvas(page).locator(`[data-leporello-field="${HERO}/titel"]`)).toHaveText("Brot vom Hafen und noch viel mehr davon")
  })

  test("the page is asked for beside its record, and a sheet stands in its place until it comes", async ({ page, site }) => {
    await logIn(page, site)
    let answer = () => {}
    const held = new Promise<void>((resolve) => (answer = resolve))
    await page.route(`**/panel/api/pages/${KURS}`, async (route) => {
      await held
      await route.continue()
    })
    const asked = page.waitForRequest(`**/panel/api/pages/${KURS}/preview`)
    await page.goto(`${site.url}/panel/#/seiten/${KURS}`)

    await asked
    await expect(canvas(page).getByRole("heading", { level: 1 })).toHaveText("Brotbackkurs")
    await expect(input(page, "Untertitel")).toHaveCount(0)
    const frame = await page.locator("iframe").elementHandle()
    answer()
    await expect(input(page, "Untertitel")).toBeVisible()
    expect(await frame?.evaluate((element) => element.isConnected), "The form comes beside the same page.").toBe(true)
  })
})
