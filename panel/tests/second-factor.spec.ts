import type { Browser, Page } from "@playwright/test"
import { EMAIL, expect, logOut, openOwn, openSetting, PASSWORD, places, type Site, test, totp } from "./site.ts"

// The second factor in the panel: an admin sets one up before anything else, their device's own or an app,
// an editor may log in with their device alone, and whoever lost their phone is let back in by a colleague.

const BEN = "ben@backstube-moewe.test"
const BENS_PASSWORD = "Roggen und Dinkel 42"
const NEW_PASSWORD = "Dinkelbrot am Morgen"

const logIn = async (page: Page, site: Site, email: string, password: string) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(email)
  await page.getByLabel("Passwort").fill(password)
  await page.getByRole("button", { name: "Anmelden", exact: true }).click()
}

/** Chromium's virtual authenticator stands in for a phone or a laptop's fingerprint reader. */
const withFingerprint = async (page: Page) => {
  const cdp = await page.context().newCDPSession(page)
  await cdp.send("WebAuthn.enable")
  const { authenticatorId } = await cdp.send("WebAuthn.addVirtualAuthenticator", {
    options: { protocol: "ctap2", transport: "internal", hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true },
  })
  return { cdp, authenticatorId }
}

const shot = async (page: Page, name: string) => {
  const folder = process.env.LEPORELLO_SHOTS
  if (folder === undefined) return
  const width = page.viewportSize()?.width
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme })
    await page.screenshot({ path: `${folder}/${name}-${width}-${colorScheme}.png`, animations: "disabled" })
  }
  await page.emulateMedia({ colorScheme: "light" })
}

const phoneOf = async (browser: Browser) => (await browser.newContext({ viewport: { width: 390, height: 844 }, locale: "de-DE" })).newPage()
const dialog = (page: Page) => page.getByRole("dialog")

/** Prints the sheet and closes it: one that was neither printed nor copied asks first. */
const closeSheet = async (page: Page) => {
  await page.evaluate(() => void (window.print = () => {}))
  await dialog(page).getByRole("button", { name: "Drucken" }).click()
  await dialog(page).getByRole("button", { name: "Fertig" }).click()
}

/** Copies the link of the open sheet. */
const linkOnSheet = async (page: Page) => {
  await page.context().grantPermissions(["clipboard-read", "clipboard-write"])
  await dialog(page).getByRole("button", { name: "Link kopieren" }).click()
  await expect(dialog(page).getByRole("button", { name: "Link kopiert" })).toBeVisible()
  return page.evaluate(() => navigator.clipboard.readText())
}

/** Sets up an authenticator app where the screen offers it, and gives its secret. */
const setUpApp = async (page: Page, site: Site) => {
  await page.getByRole("button", { name: "Code vom Handy einrichten" }).click()
  await expect(page.getByRole("img", { name: "QR-Code für dein Handy" })).toBeVisible()
  const secret = (await page.getByLabel("Schlüssel").textContent())?.replaceAll(" ", "") ?? ""
  expect(secret).toMatch(/^[A-Z2-7]{32}$/)
  await page.getByLabel("Sechs Ziffern vom Handy").fill(await site.code(secret))
  await page.getByRole("button", { name: "Bestätigen" }).click()
  return secret
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test.describe("an admin without a second factor", () => {
      test.use({ enrolled: false })

      test("on a computer without a fingerprint reader hears why it takes one and sets up their phone; a wrong code gets the uniform failure", async ({ page, site }) => {
        await logIn(page, site, EMAIL, PASSWORD)
        await expect(page.getByRole("heading", { name: "Noch ein Schritt, dann bist du drin" })).toBeVisible()
        await expect(page.getByText("bestätigst du jede Anmeldung mit etwas, das nur du hast: deinem Handy.")).toBeVisible()
        await expect(page.getByRole("button", { name: "Dieses Gerät verwenden" })).toHaveCount(0)
        await page.getByText("Was, wenn ich mein Handy verliere?").click()
        await expect(page.getByText("Dann druckt dir jemand anderes, der Zugänge verwaltet, einen QR-Code aus.")).toBeVisible()
        await shot(page, "nachweis-nur-app")
        await expect(places(page)).toHaveCount(0)
        expect((await page.request.get(`${site.url}/panel/api/pages`)).status(), "No privilege before the second factor.").toBe(403)

        await page.getByRole("button", { name: "Code vom Handy einrichten" }).click()
        await expect(page.getByRole("listitem").filter({ hasText: "iPhone" })).toContainText("„Passwörter“")
        await expect(page.getByRole("listitem").filter({ hasText: "Android" })).toContainText("„Google Authenticator“")
        await shot(page, "nachweis-code")
        await page.reload()
        const secret = await setUpApp(page, site)
        await expect(places(page)).toBeVisible()

        await logOut(page)
        await logIn(page, site, EMAIL, PASSWORD)
        await expect(page.getByRole("heading", { name: "Anmeldung bestätigen" })).toBeVisible()
        await shot(page, "anmeldung-bestaetigen")
        const wrong = page.waitForResponse((response) => response.url().endsWith("/panel/api/login/totp"))
        await page.getByLabel("Code aus der App auf deinem Handy").fill(totp(secret, Math.floor(Date.now() / 30_000) + 5))
        await page.getByRole("button", { name: "Bestätigen" }).click()
        const answer = await wrong
        expect([answer.status(), await answer.text()]).toEqual([401, '{"error":"Der Code stimmt nicht."}'])
        await expect(page.getByRole("alert")).toContainText("Der Code stimmt nicht.")
        await expect(places(page)).toHaveCount(0)

        await page.getByLabel("Code aus der App auf deinem Handy").fill(await site.code(secret))
        await page.getByRole("button", { name: "Bestätigen" }).click()
        await expect(places(page)).toBeVisible()
      })

      test("takes the device's own way in one press, and hears that a second one is worth it", async ({ page, site }) => {
        const { cdp, authenticatorId } = await withFingerprint(page)
        await logIn(page, site, EMAIL, PASSWORD)
        const own = page.getByRole("button", { name: "Dieses Gerät verwenden" })
        await expect(own).toBeVisible()
        await shot(page, "nachweis")
        await own.click()
        await expect(places(page)).toBeVisible()

        await openOwn(page, "Gesicht, Fingerabdruck und Handy")
        await expect(page.getByText("Du hast erst einen Weg eingerichtet.")).toBeVisible()
        await shot(page, "eigener-nachweis")
        await page.getByRole("button", { name: "Entfernen", exact: true }).click()
        await expect(page.getByRole("alert")).toContainText("Du verwaltest Zugänge, deshalb bleibt mindestens ein zweiter Nachweis.")

        // A computer that can't reach the phone: asking again would never help, so the screen says what does.
        await logOut(page)
        await logIn(page, site, EMAIL, PASSWORD)
        await cdp.send("WebAuthn.setUserVerified", { authenticatorId, isUserVerified: false })
        await page.getByRole("button", { name: "Mit Gesicht, Fingerabdruck oder PIN" }).click()
        await expect(page.getByText("Klappt es an diesem Computer nicht, melde dich am Handy an")).toBeVisible()
        await shot(page, "nachweis-geht-hier-nicht")
        await cdp.send("WebAuthn.setUserVerified", { authenticatorId, isUserVerified: true })
        await page.getByRole("button", { name: "Mit Gesicht, Fingerabdruck oder PIN" }).click()
        await expect(places(page)).toBeVisible()
      })
    })

    test("an editor sets up their device and logs in with it, no password typed", async ({ page, site }) => {
      const { cdp, authenticatorId } = await withFingerprint(page)
      await site.createEditor(BEN, BENS_PASSWORD)
      await logIn(page, site, BEN, BENS_PASSWORD)
      await openOwn(page, "Gesicht, Fingerabdruck und Handy")

      await page.getByRole("button", { name: "Dieses Gerät einrichten" }).click()
      await expect(page.getByRole("list", { name: "Deine Geräte" }).getByRole("listitem")).toHaveText([/^Eingerichtet am /])
      const { credentials } = await cdp.send("WebAuthn.getCredentials", { authenticatorId })
      expect(credentials.map((credential) => [credential.isResidentCredential, credential.rpId])).toEqual([[true, "localhost"]])

      await logOut(page)
      await expect(page.getByLabel("Passwort")).toHaveValue("")
      const login = page.waitForRequest((request) => request.url().endsWith("/panel/api/login/passkey"))
      await page.getByRole("button", { name: "Mit Gesicht, Fingerabdruck oder PIN" }).click()
      const signed = (await login).postData() ?? ""
      expect(signed).not.toContain(BENS_PASSWORD)
      await expect(places(page)).toBeVisible()
      const session = await (await page.request.get(`${site.url}/panel/api/session`)).json()
      expect([session.account.email, session.stage]).toEqual([BEN, "full"])
      await expect(page.getByLabel("Passwort")).toHaveCount(0)

      const replayed = await page.request.post(`${site.url}/panel/api/login/passkey`, { data: signed, headers: { "Content-Type": "application/json", Origin: site.url } })
      expect(replayed.status(), "A signed challenge logs in once.").toBe(401)
    })

    test("an admin who lost their phone is let back in by another, and sets up a new second factor first", async ({ browser, page, site }) => {
      await logIn(page, site, EMAIL, PASSWORD)
      await site.secondFactor(page)
      await openSetting(page, "Team")
      await page.getByRole("button", { name: "Jemanden einladen" }).click()
      await dialog(page).getByLabel("Name", { exact: true }).fill("Ben Otto")
      await dialog(page).getByLabel(/^E-Mail-Adresse/).fill(BEN)
      await dialog(page).getByLabel("auch Zugänge verwalten").check()
      await dialog(page).getByRole("button", { name: "Einladung erstellen" }).click()
      const lost = await phoneOf(browser)
      await lost.goto(await linkOnSheet(page))
      await lost.getByLabel(/^Neues Passwort/).fill(BENS_PASSWORD)
      await lost.getByRole("button", { name: "Passwort speichern" }).click()
      await setUpApp(lost, site)
      await expect(places(lost)).toBeVisible()
      await page.reload()

      // Ben, at a computer without the phone, reads what to do.
      const computer = await (await browser.newContext({ viewport: { width, height: 900 }, locale: "de-DE" })).newPage()
      await logIn(computer, site, BEN, BENS_PASSWORD)
      await computer.getByText("Handy verloren oder App gelöscht?").click()
      await expect(computer.getByText("Im Team neben deinem Namen auf „Handy verloren“ drücken.")).toBeVisible()

      const ben = page.getByRole("listitem").filter({ hasText: BEN })
      await ben.getByRole("button", { name: "Handy verloren" }).click()
      await expect(dialog(page)).toContainText("Ben wird sofort überall abgemeldet.")
      await dialog(page).getByLabel("Dein Passwort").fill("Falsches Passwort 1")
      await dialog(page).getByLabel("Code aus der App auf deinem Handy").fill("000000")
      await dialog(page).getByRole("button", { name: "Sofort zurücksetzen" }).click()
      await expect(dialog(page).getByRole("alert")).toContainText("Dein Passwort stimmt nicht.")
      await shot(page, "handy-verloren")
      expect((await lost.request.get(`${site.url}/panel/api/session`)).status(), "Without proof nothing happens.").toBe(200)

      await dialog(page).getByLabel("Dein Passwort").fill(PASSWORD)
      await dialog(page).getByLabel("Code aus der App auf deinem Handy").fill(await site.code())
      await dialog(page).getByRole("button", { name: "Sofort zurücksetzen" }).click()
      const link = await linkOnSheet(page)
      expect((await lost.request.get(`${site.url}/panel/api/session`)).status()).toBe(401)
      await closeSheet(page)
      await expect(ben).toContainText("Nach verlorenem Handy zurückgesetzt von anna@backstube-moewe.test am")

      const phone = await phoneOf(browser)
      await withFingerprint(phone)
      await phone.goto(link)
      await expect(phone.getByRole("heading", { name: "Neues Passwort für Ben Otto" })).toBeVisible()
      await phone.getByLabel(/^Neues Passwort/).fill(NEW_PASSWORD)
      await phone.getByRole("button", { name: "Passwort speichern" }).click()
      await expect(phone.getByRole("heading", { name: "Noch ein Schritt, dann bist du drin" })).toBeVisible()
      expect((await phone.request.get(`${site.url}/panel/api/accounts`)).status(), "No privilege before the second factor.").toBe(403)
      await phone.getByRole("button", { name: "Dieses Gerät verwenden" }).click()
      await expect(places(phone)).toBeVisible()
      for (const one of [lost, computer, phone]) await one.context().close()
    })
  })
}

test.describe("an admin whose only device is the phone", () => {
  test.use({ enrolled: false, viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true })

  test("opens the app from the screen, since nobody can scan the phone they hold", async ({ page, site }) => {
    await logIn(page, site, EMAIL, PASSWORD)
    await page.getByRole("button", { name: "Code vom Handy einrichten" }).click()
    const app = page.getByRole("link", { name: "In der App öffnen" })
    await expect(app).toHaveAttribute("href", /^otpauth:\/\/totp\//)
    const code = page.getByRole("img", { name: "QR-Code für dein Handy" })
    await expect(code).toBeHidden()
    await shot(page, "nachweis-am-handy")
    await page.getByText("Mit einem anderen Gerät scannen").click()
    await expect(code, "A large touch screen is no phone, and its person scans it.").toBeVisible()
    const secret = (await page.getByLabel("Schlüssel").textContent())?.replaceAll(" ", "") ?? ""
    await page.getByLabel("Sechs Ziffern vom Handy").fill(await site.code(secret))
    await page.getByRole("button", { name: "Bestätigen" }).click()
    await expect(places(page)).toBeVisible()
  })
})
