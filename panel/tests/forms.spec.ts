import { expect, test } from "./site.ts"

// A visitor of the starter Site sends the kontakt form on the home Page, at a phone's and a
// desktop's width, and the bakery's mailbox gets the message. With LEPORELLO_SHOTS set to a folder,
// each run also saves the form before and after sending there.

test.use({ fixture: "starter" })

for (const width of [390, 1440] as const) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("a visitor sends the kontakt form", async ({ page, site }) => {
      await page.goto(`${site.url}/`)
      const form = page.locator('form[data-form="kontakt"]')
      await form.getByLabel("Name").fill("Ben Krause")
      await form.getByLabel("E-Mail").fill("ben@example.org")
      await form.getByLabel("Nachricht").fill("Habt ihr am Samstag Dinkelbrot? Ich würde zwei abholen.")
      const shots = process.env.LEPORELLO_SHOTS
      if (shots !== undefined) await form.screenshot({ path: `${shots}/kontakt-form-${width}.png` })
      // A person takes longer than the Site's minimum fill time of 3 s.
      await page.waitForTimeout(3_000)

      await form.getByRole("button", { name: "Senden" }).click()

      const thanks = page.getByRole("status").filter({ hasText: "Vielen Dank! Die Nachricht ist angekommen." })
      await expect(thanks).toBeVisible()
      await expect(thanks).toBeInViewport()
      if (shots !== undefined) await page.locator(".kontakt").screenshot({ path: `${shots}/kontakt-sent-${width}.png` })
      const [mail] = await site.mails(1)
      expect(mail?.to).toEqual(["hallo@backstube-moewe.test"])
      expect(mail?.text).toContain("Name:\r\nBen Krause")
      expect(mail?.text).toContain("Habt ihr am Samstag Dinkelbrot? Ich würde zwei abholen.")
    })
  })
}
