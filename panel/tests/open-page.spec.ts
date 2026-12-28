import type { Page } from "@playwright/test"
import { EMAIL, expect, KURS, openPage, PASSWORD, places, type Site, test } from "./site.ts"

// The open Page never makes a person search: its settings stay in sight, and a click on
// a value leads into its input.

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}
const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const canvas = (page: Page) => page.frameLocator('iframe[title="Vorschau der Seite"]')
const outline = (page: Page) => page.getByRole("navigation", { name: "Abschnitte" })
const tab = (page: Page, name: string) => card(page).getByRole("tab", { name, exact: true })
const input = (page: Page, name: string) => card(page).getByRole("textbox", { name, exact: true })

// Values as a template prints them, far enough down for the page to scroll.
const TERMIN = `<?php /** @var \\Site\\TerminPage $page */ ?>
<h1><?= $page->title ?></h1>
<p class="wann"><?= $page->start?->format('d.m.Y') ?></p>
<p class="einlass">Einlass: <?= $page->einlass ?></p>
<p class="plaetze"><?= $page->plaetze ?></p>
<p class="kategorie"><?= $page->kategorie?->label() ?></p>
<ul class="ablauf" style="display: flex; gap: 40px"><?php foreach ($page->ablauf as $punkt): ?><li style="padding: 30px"><?= $punkt->schritt ?></li><?php endforeach ?></ul>
<div style="height: 2400px"></div>
<p class="raum"><?= $page->raum ?></p>
`
const openKurs = async (page: Page, site: Site) => {
  await site.write("releases/test/site/templates/termin.php", TERMIN)
  await logIn(page, site)
  await page.goto(`${site.url}/panel/#/seiten/${KURS}`)
  await expect(canvas(page).getByRole("heading", { level: 1 })).toHaveText("Brotbackkurs")
  await expect(input(page, "Titel (Pflichtfeld)")).toBeVisible()
}

test("both tabs stay when a Section is chosen, and every Page opens at what it is about", async ({ page, site }) => {
  await logIn(page, site)
  await openPage(page, "Über die Backstube")
  await outline(page).getByRole("button", { name: /^Abschnitt 2:/ }).click()
  await expect(card(page).getByRole("heading", { name: "Öffnungszeiten" })).toBeVisible()
  await expect(tab(page, "Seite mit Abschnitten")).toHaveAttribute("aria-selected", "true")

  await tab(page, "Einstellungen").click()
  await expect(card(page).getByLabel("Adresse", { exact: true })).toBeVisible()
  await outline(page).getByRole("button", { name: /^Abschnitt 1:/ }).click()
  await expect(card(page).getByRole("heading", { name: "Titelbild" })).toBeVisible()
  await tab(page, "Seite mit Abschnitten").click()
  await expect(input(page, "Titel (Pflichtfeld)")).toBeVisible()

  await tab(page, "Einstellungen").click()
  await page.goto(`${site.url}/panel/#/seiten/${KURS}`)
  await expect(tab(page, "Termin")).toHaveAttribute("aria-selected", "true")
  await expect(input(page, "Titel (Pflichtfeld)")).toBeVisible()
})

test("a click on a date, a time, a number or a choice puts the cursor into its input, and the page stays where it is", async ({ page, site }) => {
  await openKurs(page, site)
  for (const [place, name] of [["wann", "Beginn (Pflichtfeld)"], ["einlass", "Einlass"], ["kategorie", "Kategorie"], ["plaetze", "Plätze"]] as const) {
    const before = await page.evaluate(() => window.scrollY)
    await canvas(page).locator(`.${place}`).click({ position: { x: 4, y: 8 } })
    await expect(card(page).getByLabel(name, { exact: true })).toBeFocused()
    await expect(card(page).getByLabel(name, { exact: true })).toBeInViewport()
    expect(await page.evaluate(() => window.scrollY)).toBe(before)
  }
  // A number is there to be written over.
  await page.keyboard.type("25")
  await expect(card(page).getByLabel("Plätze", { exact: true })).toHaveValue("25")
  await expect(canvas(page).locator(".plaetze")).toHaveText("25")
})

