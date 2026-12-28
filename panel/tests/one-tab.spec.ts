import { EMAIL, expect, KONTAKT, KURS, PASSWORD, places, test } from "./site.ts"

// Going back and forth between the panel and the website leaves one tab of each.

test("panel and website keep one tab each", async ({ page, site, context }) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
  await page.goto(`${site.url}/panel/#/seiten/${KURS}`)
  const link = page.getByRole("link", { name: "Seite auf der Website ansehen" })
  const [website] = await Promise.all([context.waitForEvent("page"), link.click()])
  await expect(website).toHaveURL(`${site.url}/termine/brotbackkurs/`)
  await website.waitForLoadState()
  // The same tab loads the Page again.
  await Promise.all([website.waitForEvent("load"), link.click()])
  await website.goto(`${site.url}/kontakt/`)
  await website.getByRole("link", { name: "Seite bearbeiten" }).click()

  await expect(page).toHaveURL(`${site.url}/panel/#/seiten/${KONTAKT}`)
  await link.click()
  await expect(website).toHaveURL(`${site.url}/kontakt/`)
  expect(context.pages()).toHaveLength(2)
})
