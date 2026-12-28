import { readdir } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test } from "./site.ts"

// What a visitor sees first of a Site's own design: a script that sets a start state before anything shows,
// and the box of a picture, which the Site's stylesheet may give it.

const BACKSTUBE = "pg_01JFQ9ABSCHN1TTE0000000000"
const SCRIPT = "/assets/start.0123456789abcdef.js"

/** Puts a script into the layout that takes 700 ms to come, and hides the hero's heading once it is there. */
const addScript = async (page: Page, site: Site, attributes: string) => {
  const layout = "releases/test/site/layout.php"
  await site.write(layout, (await site.read(layout)).replace("<?= $stylesheet ?>", `<?= $stylesheet ?>\n<script type="module"${attributes} src="${SCRIPT}"></script>`))
  await page.route(`**${SCRIPT}`, async (route) => {
    await new Promise((done) => setTimeout(done, 700))
    await route.fulfill({ contentType: "text/javascript", body: `performance.mark("start"); document.querySelector("h2").style.opacity = "0"` })
  })
}

/** When the page first showed something, and when its script ran, in ms. */
const times = (page: Page) =>
  page.evaluate(async () => {
    const painted = await new Promise<number>((done) => new PerformanceObserver((list) => done(list.getEntries()[0]?.startTime ?? 0)).observe({ type: "paint", buffered: true }))
    while (performance.getEntriesByName("start").length === 0) await new Promise((done) => setTimeout(done, 20))
    return { painted, ran: performance.getEntriesByName("start")[0]?.startTime ?? 0 }
  })

const addCss = async (site: Site, css: string) => {
  const folder = "releases/test/build/assets"
  const bundle = (await readdir(join(site.root, folder))).find((name) => name.startsWith("site.") && name.endsWith(".css"))
  await site.write(`${folder}/${bundle}`, `${await site.read(`${folder}/${bundle}`)}\n${css}\n`)
}

test("a plain script runs after the first paint, and a blocking one before it", async ({ page, site }) => {
  await addScript(page, site, "")
  await page.goto(`${site.url}/backstube/`)
  const plain = await times(page)
  expect(plain.painted).toBeLessThan(plain.ran)

  await addScript(page, site, ' blocking="render"')
  // Another query, so the HTML cache and the browser's own don't answer.
  await page.goto(`${site.url}/backstube/?neu`)
  const blocking = await times(page)
  expect(blocking.painted).toBeGreaterThanOrEqual(blocking.ran)
})

test("the panel's preview shows the page though it never runs its blocking script", async ({ page, site }) => {
  await addScript(page, site, ' blocking="render"')
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(page.getByRole("navigation", { name: "Bereiche" })).toBeVisible()
  await page.goto(`${site.url}/panel/#/seiten/${BACKSTUBE}`)

  const canvas = page.frameLocator('iframe[title="Vorschau der Seite"]')
  await expect(canvas.locator("h2").first()).toBeVisible()
  await expect(canvas.locator("h2").first()).toHaveCSS("opacity", "1")
  // Laid out is not painted, so ask what the browser put on the screen.
  await expect.poll(() => canvas.locator("body").evaluate(() => performance.getEntriesByName("first-contentful-paint").length)).toBe(1)
})

test("a picture makes no box", async ({ page, site }) => {
  await page.goto(`${site.url}/backstube/`)
  await expect(page.locator(".hero picture")).toHaveCSS("display", "contents")
})

test("a picture has the box the Site's own CSS gives it", async ({ page, site }) => {
  await addCss(site, "picture { display: block; width: 50px }")
  await page.goto(`${site.url}/backstube/`)
  const picture = page.locator(".hero picture")
  await expect(picture).toHaveCSS("display", "block")
  expect(await picture.evaluate((element) => element.getBoundingClientRect().width)).toBe(50)
})
