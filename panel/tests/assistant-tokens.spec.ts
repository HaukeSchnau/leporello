import { createHash } from "node:crypto"
import { mkdir } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, openOwn, openSetting, PASSWORD, type Site, test } from "./site.ts"

// The screen KI-Assistenten: a person makes an Assistant token, sees it once, lets it publish after
// confirming who they are, sees its last use and revokes it. An admin also sees everyone else's.

const BEN = "ben@backstube-moewe.test"
const BENS_PASSWORD = "Roggen und Dinkel 42"

const logIn = async (page: Page, site: Site, email: string, password: string) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(email)
  await page.getByLabel("Passwort").fill(password)
  await page.getByRole("button", { name: "Anmelden" }).click()
  if (email === EMAIL) await site.secondFactor(page)
  await expect(page.getByRole("navigation", { name: "Bereiche" })).toBeVisible()
}

const openAssistants = async (page: Page) => {
  await openSetting(page, "KI-Assistenten")
  await expect(page.getByRole("heading", { name: "KI-Assistenten" })).toBeVisible()
}

/** Makes a token by hand and returns the secret the screen shows for it. */
const create = async (page: Page, name: string) => {
  await page.getByLabel("Name, zum Beispiel").fill(name)
  await page.getByRole("button", { name: "Zugang anlegen" }).click()
  const secret = page.getByRole("textbox", { name: `Schlüssel für „${name}“` })
  await expect(secret).toHaveValue(/^lep_[A-Za-z0-9_-]{43}$/)
  return secret.inputValue()
}

const own = (page: Page) => page.getByRole("list", { name: "Deine Zugänge" })
const entry = (page: Page, name: string) => page.getByRole("listitem").filter({ hasText: name })

/** What an Assistant gets for listing its tools. */
const listTools = async (site: Site, secret: string) => {
  const response = await fetch(`${site.url}/mcp`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Authorization: `Bearer ${secret}` },
    body: JSON.stringify({ jsonrpc: "2.0", id: 1, method: "tools/list" }),
  })
  return { status: response.status, body: await response.text() }
}

const iso = (time: number) => new Date(time).toISOString().replace(/\.\d+Z$/, "Z")
const DAY = 86_400_000

/** A connection as OAuth stores it: an Assistant token whose access ran out, and the refresh token that renews it until `renewableUntil`. */
const plantConnection = async (site: Site, account: string, id: string, name: string, renewableUntil: number) => {
  for (const folder of ["tokens", "oauth-refresh"]) await mkdir(join(site.root, "storage", folder), { recursive: true })
  const file = createHash("sha256").update(id).digest("hex")
  const token = { id, account, name, publish: false, createdAt: "2026-11-02T09:00:00Z", revokedAt: null, expiresAt: iso(Date.now() - DAY) }
  await site.write(`storage/tokens/${file}.json`, JSON.stringify(token))
  const refresh = { account, token: id, client: "https://claude.ai/oauth/mcp-oauth-client-metadata", expiresAt: Math.floor(renewableUntil / 1000), usedAt: null }
  await site.write(`storage/oauth-refresh/${file}.json`, JSON.stringify(refresh))
}

const accountId = async (page: Page, site: Site): Promise<string> => (await (await page.request.get(`${site.url}/panel/api/session`)).json()).account.id

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("a new token is shown once, may publish once its person confirms, shows its last use, and a revoked one gets 401", async ({ page, site }) => {
      await logIn(page, site, EMAIL, PASSWORD)
      await openAssistants(page)
      const secret = await create(page, "Claude auf dem Laptop")
      const row = own(page).getByRole("listitem")
      await expect(row).toContainText("Eigener Zugang")
      await expect(row).toContainText("Noch nie benutzt")
      const may = row.getByRole("switch", { name: "Claude auf dem Laptop darf veröffentlichen" })
      await expect(may).not.toBeChecked()
      expect((await listTools(site, secret)).body).not.toContain("publish_proposal")

      await may.click()
      const confirm = page.getByRole("form", { name: "Veröffentlichen erlauben" })
      await confirm.getByLabel("Dein Passwort").fill("nicht das Passwort")
      await confirm.getByLabel("Code aus der App auf deinem Handy").fill("000000")
      await confirm.getByRole("button", { name: "Veröffentlichen erlauben" }).click()
      await expect(confirm.getByRole("alert")).toContainText("Dein Passwort stimmt nicht.")
      await expect(may).not.toBeChecked()
      await confirm.getByLabel("Dein Passwort").fill(PASSWORD)
      await confirm.getByLabel("Code aus der App auf deinem Handy").fill(await site.code())
      await confirm.getByRole("button", { name: "Veröffentlichen erlauben" }).click()
      await expect(may).toBeChecked()
      await expect(page.getByRole("alert")).toHaveCount(0)
      expect((await listTools(site, secret)).body).toContain("publish_proposal")

      await page.reload()
      await expect(row).toContainText("Zuletzt benutzt am")
      await expect(may).toBeChecked()
      await expect(page.getByRole("textbox", { name: "Schlüssel für" })).toHaveCount(0)
      expect(await page.content()).not.toContain(secret)

      await may.click()
      await expect(may).not.toBeChecked()
      expect((await listTools(site, secret)).body).not.toContain("publish_proposal")

      await row.getByRole("button", { name: "Claude auf dem Laptop widerrufen" }).click()
      await expect(page.getByRole("status").filter({ hasText: "„Claude auf dem Laptop“ ist widerrufen" })).toBeVisible()
      expect((await listTools(site, secret)).status).toBe(401)
      await page.getByText("Widerrufene Zugänge (1)").click()
      await expect(page.getByRole("list", { name: "Widerrufene Zugänge" }).getByRole("listitem")).toContainText("Widerrufen")
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), "Nothing scrolls sideways.").toBe(true)
    })

    test("connections from Claude and ChatGPT stand beside a token made by hand, and one no one used runs out", async ({ page, site }) => {
      await logIn(page, site, EMAIL, PASSWORD)
      const anna = await accountId(page, site)
      await plantConnection(site, anna, "tk_01JFQC0CLAVDE0000000000000", "claude.ai (Claude)", Date.now() + 20 * DAY)
      await plantConnection(site, anna, "tk_01JFQC0CHATGPT000000000000", "chatgpt.com (ChatGPT)", Date.now() - DAY)
      await openAssistants(page)
      await create(page, "claude.ai (Skript)")

      const claude = entry(page, "claude.ai (Claude)")
      await expect(claude).toContainText("Verbindung")
      await expect(claude).toContainText("Aktiv")
      await expect(claude).toContainText("Läuft ohne Nutzung am")
      const chatgpt = entry(page, "chatgpt.com (ChatGPT)")
      await expect(chatgpt).toContainText("Abgelaufen")
      await expect(chatgpt).toContainText("Verbinde ihn neu.")
      await expect(chatgpt.getByRole("switch")).toHaveCount(0)
      await expect(entry(page, "claude.ai (Skript)")).toContainText("Eigener Zugang")
    })

    test("an admin sees a disabled account's token as blocked and revokes it; an editor sees only their own", async ({ browser, page, site }) => {
      await site.createEditor(BEN, BENS_PASSWORD)
      const ben = await (await browser.newContext({ viewport: { width, height: 900 }, locale: "de-DE" })).newPage()
      await logIn(ben, site, BEN, BENS_PASSWORD)
      await openAssistants(ben)
      const secret = await create(ben, "Bens Claude")
      const bensSwitch = ben.getByRole("switch", { name: "Bens Claude darf veröffentlichen" })
      await bensSwitch.click()
      await expect(ben.getByLabel("Code aus der App auf deinem Handy")).toHaveCount(0)
      await ben.getByLabel("Dein Passwort").fill(BENS_PASSWORD)
      await ben.getByRole("button", { name: "Veröffentlichen erlauben" }).click()
      await expect(bensSwitch).toBeChecked()

      await logIn(page, site, EMAIL, PASSWORD)
      const anna = await accountId(page, site)
      expect((await ben.request.get(`${site.url}/panel/api/accounts/${anna}/tokens`)).status()).toBe(403)
      await expect(ben.getByRole("heading", { name: "Zugänge der anderen" })).toHaveCount(0)

      await openAssistants(page)
      const row = page.getByRole("list", { name: `Zugänge von ${BEN}` }).getByRole("listitem")
      await expect(row).toContainText("Aktiv")
      const annasSwitch = row.getByRole("switch")
      await annasSwitch.click()
      await expect(annasSwitch).not.toBeChecked()
      await expect(annasSwitch, "Only Ben lets it publish again.").toBeDisabled()

      await page.request.post(`${site.url}/panel/api/accounts/${await accountId(ben, site)}/disable`, {
        headers: { "X-Leporello-Csrf": (await (await page.request.get(`${site.url}/panel/api/session`)).json()).csrf },
      })
      expect((await listTools(site, secret)).status).toBe(401)
      await page.reload()
      await expect(row).toContainText("Gesperrt")
      await expect(row).not.toContainText("Widerrufen am")
      await row.getByRole("button", { name: "Bens Claude widerrufen" }).click()
      await expect(page.getByRole("heading", { name: "Zugänge der anderen" })).toHaveCount(0)
      await expect(page.getByText("Widerrufene Zugänge (1)")).toBeVisible()
      await ben.context().close()
    })
  })
}

test("a passkey lets a token publish, no password typed", async ({ page, site }) => {
  const cdp = await page.context().newCDPSession(page)
  await cdp.send("WebAuthn.enable")
  await cdp.send("WebAuthn.addVirtualAuthenticator", {
    options: { protocol: "ctap2", transport: "internal", hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true },
  })
  await site.createEditor(BEN, BENS_PASSWORD)
  await logIn(page, site, BEN, BENS_PASSWORD)
  await openOwn(page, "Gesicht, Fingerabdruck und Handy")
  await page.getByRole("button", { name: "Dieses Gerät einrichten" }).click()
  await expect(page.getByRole("list", { name: "Deine Geräte" })).toBeVisible()
  await openAssistants(page)
  await create(page, "Bens Claude")

  const may = page.getByRole("switch", { name: "Bens Claude darf veröffentlichen" })
  await may.click()
  await expect(page.getByRole("button", { name: "Mit Gesicht, Fingerabdruck oder PIN" })).toBeVisible()
  await expect(page.getByLabel("Dein Passwort"), "With a passkey as the second factor, the password alone is not enough.").toHaveCount(0)
  await page.getByRole("button", { name: "Mit Gesicht, Fingerabdruck oder PIN" }).click()
  await expect(may).toBeChecked()
})
