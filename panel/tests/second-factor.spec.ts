import type { Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test, totp } from "./site.ts"

// The second factor in the panel: an admin sets up an authenticator app before anything else and
// then logs in with password and code; an editor adds a passkey and logs in with it alone.

const BEN = "ben@backstube-moewe.test"
const BENS_PASSWORD = "Roggen und Dinkel 42"

const rail = (page: Page) => page.getByRole("navigation", { name: "Seiten" })

const logIn = async (page: Page, site: Site, email: string, password: string) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(email)
  await page.getByLabel("Passwort").fill(password)
  await page.getByRole("button", { name: "Anmelden" }).click()
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test.describe("an admin without an authenticator app", () => {
      test.use({ enrolled: false })

      test("sets one up first, then logs in with password and code, and a wrong code gets the uniform failure", async ({ page, site }) => {
        await logIn(page, site, EMAIL, PASSWORD)
        await expect(page.getByRole("heading", { name: "Zweiten Faktor einrichten" })).toBeVisible()
        await expect(rail(page)).toHaveCount(0)
        expect((await page.request.get(`${site.url}/panel/api/pages`)).status(), "No privilege before the second factor.").toBe(403)

        await page.getByRole("button", { name: "Authenticator-App einrichten" }).click()
        await expect(page.getByRole("img", { name: "QR-Code für die Authenticator-App" })).toBeVisible()
        const secret = (await page.getByLabel("Schlüssel").textContent())?.replaceAll(" ", "") ?? ""
        expect(secret).toMatch(/^[A-Z2-7]{32}$/)
        await page.getByLabel("Code aus der App").fill(await site.code(secret))
        await page.getByRole("button", { name: "Bestätigen" }).click()
        await expect(rail(page).getByRole("link", { name: "Brotbackkurs" })).toBeVisible()

        await rail(page).getByRole("button", { name: "Abmelden" }).click()
        await logIn(page, site, EMAIL, PASSWORD)
        await expect(page.getByRole("heading", { name: "Anmeldung bestätigen" })).toBeVisible()
        const wrong = page.waitForResponse((response) => response.url().endsWith("/panel/api/login/totp"))
        await page.getByLabel("Code aus der Authenticator-App").fill(totp(secret, Math.floor(Date.now() / 30_000) + 5))
        await page.getByRole("button", { name: "Bestätigen" }).click()
        const answer = await wrong
        expect([answer.status(), await answer.text()]).toEqual([401, '{"error":"Der Code stimmt nicht."}'])
        await expect(page.getByRole("alert")).toContainText("Der Code stimmt nicht.")
        await expect(rail(page)).toHaveCount(0)

        await page.getByLabel("Code aus der Authenticator-App").fill(await site.code(secret))
        await page.getByRole("button", { name: "Bestätigen" }).click()
        await expect(rail(page).getByRole("link", { name: "Brotbackkurs" })).toBeVisible()
      })
    })

    test("an editor adds a passkey and logs in with it, no password typed", async ({ page, site }) => {
      // Chromium's virtual authenticator stands in for a phone or a laptop's fingerprint reader.
      const cdp = await page.context().newCDPSession(page)
      await cdp.send("WebAuthn.enable")
      const { authenticatorId } = await cdp.send("WebAuthn.addVirtualAuthenticator", {
        options: { protocol: "ctap2", transport: "internal", hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true },
      })
      await site.createEditor(BEN, BENS_PASSWORD)
      await logIn(page, site, BEN, BENS_PASSWORD)
      await rail(page).getByRole("link", { name: "Anmeldung" }).click()
      await expect(page.getByRole("heading", { name: "Anmeldung" })).toBeVisible()

      await page.getByRole("button", { name: "Passkey hinzufügen" }).click()
      await expect(page.getByRole("list", { name: "Passkeys" }).getByRole("listitem")).toHaveText([/Passkey für localhost/])
      const { credentials } = await cdp.send("WebAuthn.getCredentials", { authenticatorId })
      expect(credentials.map((credential) => [credential.isResidentCredential, credential.rpId])).toEqual([[true, "localhost"]])

      // A phone shows no rail beside a screen, so back goes through the bar.
      await page.getByRole("banner").getByRole("link", { name: "Leporello" }).click()
      await rail(page).getByRole("button", { name: "Abmelden" }).click()
      await expect(page.getByLabel("Passwort")).toHaveValue("")
      const login = page.waitForRequest((request) => request.url().endsWith("/panel/api/login/passkey"))
      await page.getByRole("button", { name: "Passkey statt Passwort" }).click()
      const signed = (await login).postData() ?? ""
      expect(signed).not.toContain(BENS_PASSWORD)
      await expect(rail(page).getByRole("link", { name: "Brotbackkurs" })).toBeVisible()
      const session = await (await page.request.get(`${site.url}/panel/api/session`)).json()
      expect([session.account.email, session.stage]).toEqual([BEN, "full"])
      await expect(page.getByLabel("Passwort")).toHaveCount(0)

      const replayed = await page.request.post(`${site.url}/panel/api/login/passkey`, { data: signed, headers: { "Content-Type": "application/json", Origin: site.url } })
      expect(replayed.status(), "A signed challenge logs in once.").toBe(401)
    })
  })
}
