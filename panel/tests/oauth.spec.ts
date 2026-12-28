import { join, resolve } from "node:path"
import { CLAUDE, CLAUDE_CALLBACK, EMAIL, expect, PASSWORD, test } from "./site.ts"

// The official MCP TypeScript client connects as Claude would: it finds the login through the 401,
// the person logs in on the consent screen in the browser and allows, and the client calls get_site
// with the tokens it got. The client is the one pinned in tests/mcp-clients.

interface Run {
  readonly authorizationUrl: string
  readonly tokens: { readonly scope: string; readonly hasRefreshToken: boolean }
  readonly tools: ReadonlyArray<string>
  readonly getSite: { readonly isError: boolean; readonly pages: number | null }
}

interface OAuthClient {
  readonly connectWithOAuth: (options: {
    readonly url: string
    readonly clientId: string
    readonly redirectUrl: string
    readonly authorize: (authorizationUrl: URL) => Promise<URL>
  }) => Promise<Run>
}

const oauthClient = (): Promise<OAuthClient> => import(join(resolve(import.meta.dirname, "../.."), "tests/mcp-clients/oauth.mjs"))

// Claude's host resolves to nothing, so the redirect back with the code never leaves this machine.
test.use({ outbound: true, launchOptions: { args: ["--host-resolver-rules=MAP claude.ai ~NOTFOUND"] } })

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("Claude connects through the consent screen and reads the Site", async ({ page, site }) => {
      const { connectWithOAuth } = await oauthClient()

      const run = await connectWithOAuth({
        url: `${site.url}/mcp`,
        clientId: CLAUDE,
        redirectUrl: CLAUDE_CALLBACK,
        authorize: async (authorizationUrl) => {
          await page.goto(authorizationUrl.href)
          await expect(page.getByRole("heading", { name: "Zugriff erlauben" })).toBeVisible()
          await expect(page.getByText("claude.ai möchte auf backstube-moewe.test zugreifen.")).toBeVisible()
          await expect(page.getByText("Es darf Seiten lesen und Änderungen vorschlagen.")).toBeVisible()
          await expect(page.getByText("Veröffentlichen darf es nicht.")).toBeVisible()
          await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
          await page.getByLabel("Passwort").fill(PASSWORD)
          await page.getByRole("button", { name: "Erlauben" }).click()
          // Anna is an admin: the password alone allows nothing, her code comes after it.
          await expect(page.getByRole("heading", { name: "Anmeldung bestätigen" })).toBeVisible()
          await page.getByLabel("Code aus der App auf deinem Handy").fill(await site.code())
          const callback = page.waitForRequest((request) => request.url().startsWith(`${CLAUDE_CALLBACK}?`))
          await page.getByRole("button", { name: "Erlauben" }).click()
          return new URL((await callback).url())
        },
      })

      expect(new URL(run.authorizationUrl).pathname).toBe("/panel/oauth/authorize")
      expect(run.tokens).toEqual({ scope: "propose", hasRefreshToken: true })
      expect(run.tools).toContain("get_site")
      expect(run.getSite.isError).toBe(false)
      expect(run.getSite.pages).toBeGreaterThan(0)
    })
  })
}

test("a wrong password keeps the person on the consent screen", async ({ page, site }) => {
  const query = new URLSearchParams({
    response_type: "code",
    client_id: CLAUDE,
    redirect_uri: CLAUDE_CALLBACK,
    code_challenge: "E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM",
    code_challenge_method: "S256",
  })
  await page.goto(`${site.url}/panel/oauth/authorize?${query}`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill("nicht das Passwort")
  await page.getByRole("button", { name: "Erlauben" }).click()

  await expect(page.getByRole("alert")).toHaveText("E-Mail-Adresse oder Passwort stimmt nicht.")
  await expect(page.getByLabel("E-Mail-Adresse")).toHaveValue(EMAIL)
  await expect(page.getByLabel("Passwort")).toHaveValue("")
})
