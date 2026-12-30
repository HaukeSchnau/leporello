import { execFile, spawn, type ChildProcess } from "node:child_process"
import { createHmac } from "node:crypto"
import { access, cp, mkdir, mkdtemp, readdir, readFile, rename, rm, writeFile } from "node:fs/promises"
import { createServer } from "node:net"
import { tmpdir } from "node:os"
import { join, resolve } from "node:path"
import { promisify } from "node:util"
import { expect, type Locator, type Page, test as base } from "@playwright/test"
import * as Schema from "effect/Schema"

// Seam 3: the fixture Site laid out as a webspace, as tests/Webspace.php does for seam 2, and served
// by PHP's built-in server. The release's panel bundle is the one `vite build` wrote to panel/dist.
// Its mailbox is tests/fixtures/hosts/smtp-server.php on a loopback port, as tests/SmtpSink.php sets it up.

const repo = resolve(import.meta.dirname, "../..")
const php = process.env.PHP ?? "php"
const run = promisify(execFile)

export const EMAIL = "anna@backstube-moewe.test"
export const PASSWORD = "Sauerteig seit 1987"
export const KURS = "pg_01JFQ9BR0T0000000000000000"
export const KONTAKT = "pg_01JFQ9K0NTAKT0000000000000"
export const ABLAUF = ["it_01JFQ9AB1A0000000000000001", "it_01JFQ9AB1A0000000000000002"] as const
export const ARTIKEL = "pg_01JFQ9NEWS0000000000000000"
export const STOLLEN = "pg_01JFQ9STE11EN0000000000000"

const MAILBOX_USER = "website@backstube-moewe.test"
const MAILBOX_PASSWORD = "Postfach-Passwort 1"

/** Claude's Client ID Metadata Document, as the #68 spike measured it. */
export const CLAUDE = "https://claude.ai/oauth/mcp-oauth-client-metadata"
export const CLAUDE_CALLBACK = "https://claude.ai/api/mcp/auth_callback"

export interface Mail {
  readonly to: ReadonlyArray<string>
  /** The text, decoded from quoted-printable. */
  readonly text: string
}

export interface Site {
  /** The Site's origin. Chromium treats localhost as secure, so it keeps the Secure session cookie over plain HTTP. */
  readonly url: string
  readonly root: string
  readonly read: (path: string) => Promise<string>
  /** What `leporello check` reports about the Content, as the CLI prints it. */
  readonly check: () => Promise<unknown>
  /** The mailbox's mails, oldest first, once there are `count` of them. */
  readonly mails: (count: number) => Promise<ReadonlyArray<Mail>>
  readonly write: (path: string, content: string) => Promise<void>
  /** A colleague's Change set on a Page, published from the CLI: each Field with its value before and after. */
  readonly publishAsColleague: (page: string, changes: Readonly<Record<string, readonly [unknown, unknown]>>) => Promise<void>
  /** Erases a Field's old values, as `leporello redact` does. */
  readonly redact: (page: string, field: string) => Promise<void>
  /** The rich text document `leporello richtext:from-markdown` makes from `markdown`, as the CLI prints it. */
  readonly fromMarkdown: (markdown: string) => Promise<string>
  /** Runs `leporello due` as the wake-up at the instant `now` would, while the served Site stays on the real clock. */
  readonly wakeUpAt: (now: string) => Promise<void>
  /** The next TOTP code the Site takes from Anna's authenticator app, or from the app that holds `secret`. */
  readonly code: (secret?: string) => Promise<string>
  /** Types Anna's code where the login asks for it after her password. */
  readonly secondFactor: (page: Page) => Promise<void>
  /** Calls a tool over `/mcp` as an Assistant of Anna's that may propose and not publish, and gives its structured result. */
  readonly assistant: (tool: string, args: unknown) => Promise<unknown>
  /** An editor's account, created by Anna and with its password set, as the Konten screen and the link do it. */
  readonly createEditor: (email: string, password: string) => Promise<void>
  /**
   * A phone's JPEG named `name`, as tests/fixtures/hosts/photo.php makes it: four coloured quadrants
   * that look upright at `width` × `height` once a viewer applies the EXIF `orientation`, with the
   * camera's Make and a GPS latitude beside it. The answer is the file's path.
   */
  readonly photo: (name: string, width: number, height: number, orientation?: number) => Promise<string>
}

const BASE32 = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567"

/** RFC 6238 with SHA-1, 30-second steps and six digits, as authenticator apps compute it. */
export const totp = (secret: string, step: number) => {
  const bits = [...secret].map((char) => BASE32.indexOf(char).toString(2).padStart(5, "0")).join("")
  const key = Buffer.from((bits.match(/.{8}/g) ?? []).map((byte) => Number.parseInt(byte, 2)))
  const counter = Buffer.alloc(8)
  counter.writeBigUInt64BE(BigInt(step))
  const hmac = createHmac("sha1", key).update(counter).digest()
  const offset = (hmac.at(-1) ?? 0) & 0xf
  return String((hmac.readUInt32BE(offset) & 0x7fffffff) % 1_000_000).padStart(6, "0")
}

/**
 * Hands out codes the Site takes: each of a step after the one used last, since a code works once,
 * and within a step of now. The step before counts only with 10 s of the current step left, since
 * the Site stops taking its code when the current step ends. A login past those waits for the next.
 */
const codes = () => {
  const used = new Map<string, number>()
  return async (secret: string) => {
    const at = Date.now() / 30_000
    const now = Math.floor(at)
    const oldest = (now + 1 - at) * 30 > 10 ? now - 1 : now
    const step = Math.max(oldest, (used.get(secret) ?? -Infinity) + 1)
    if (step > now + 1) await new Promise((done) => setTimeout(done, (step - 1) * 30_000 - Date.now() + 200))
    used.set(secret, step)
    return totp(secret, step)
  }
}

const SessionAnswer = Schema.fromJsonString(Schema.Struct({ csrf: Schema.String, stage: Schema.String }))
const TotpAnswer = Schema.fromJsonString(Schema.Struct({ secret: Schema.String }))
const LinkAnswer = Schema.fromJsonString(Schema.Struct({ link: Schema.Struct({ token: Schema.String }) }))

const TokenAnswer = Schema.fromJsonString(Schema.Struct({ secret: Schema.String }))
const SessionAccount = Schema.fromJsonString(Schema.Struct({ account: Schema.Struct({ id: Schema.String }) }))
const ToolAnswer = Schema.fromJsonString(Schema.Struct({ result: Schema.Struct({ isError: Schema.optionalKey(Schema.Boolean), structuredContent: Schema.optionalKey(Schema.Unknown) }) }))

/** One modern `tools/call`, as tests/McpCalls.php sends it. */
const callTool = async (url: string, token: string, name: string, args: unknown) => {
  const response = await fetch(`${url}/mcp`, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      Accept: "application/json, text/event-stream",
      Authorization: `Bearer ${token}`,
      "MCP-Protocol-Version": "2026-07-28",
      "Mcp-Method": "tools/call",
      "Mcp-Name": name,
    },
    body: JSON.stringify({
      jsonrpc: "2.0",
      id: 1,
      method: "tools/call",
      params: { name, arguments: args, _meta: { "io.modelcontextprotocol/protocolVersion": "2026-07-28", "io.modelcontextprotocol/clientCapabilities": {} } },
    }),
  })
  const text = await response.text()
  const { result } = Schema.decodeUnknownSync(ToolAnswer)(text)
  if (result.isError === true) throw new Error(`${name} failed: ${text}`)
  return result.structuredContent
}

const Proposing = Schema.Struct({ changes: Schema.Array(Schema.Record(Schema.String, Schema.Unknown)) })
const Versioned = Schema.Struct({ version: Schema.String })

/** A `propose_change` that names each page's version, as an Assistant that just read it does. */
const asRead = async (args: unknown, read: (page: string) => Promise<unknown>) => {
  const changes = await Promise.all(
    Schema.decodeUnknownSync(Proposing)(args).changes.map(async (change) => (typeof change.page === "string" ? { ...change, version: Schema.decodeUnknownSync(Versioned)(await read(change.page)).version } : change)),
  )
  return Object.assign({}, args, { changes })
}

/** A panel API client with one session, as the panel's own fetches carry it. */
const apiClient = (url: string) => {
  let session = { cookie: "", csrf: "" }
  const call = async (method: string, route: string, body?: unknown) => {
    const response = await fetch(`${url}/panel/api/${route}`, {
      method,
      headers: { "Content-Type": "application/json", Cookie: session.cookie, "X-Leporello-Csrf": session.csrf },
      ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    })
    const text = await response.text()
    if (!response.ok) throw new Error(`${method} ${route} answered ${response.status}: ${text}`)
    const cookie = response.headers.getSetCookie().find((line) => line.startsWith("leporello_session="))?.split(";")[0]
    if (cookie !== undefined) session = { cookie, csrf: Schema.decodeUnknownSync(SessionAnswer)(text).csrf }
    return text
  }
  return call
}

/** Anna logs in once through the API and sets up her authenticator app, as she would on her first login. */
const enrolAnna = async (url: string) => {
  const api = apiClient(url)
  await api("POST", "login", { email: EMAIL, password: PASSWORD })
  const { secret } = Schema.decodeUnknownSync(TotpAnswer)(await api("POST", "totp"))
  return { api, secret }
}

/** A port below those the system gives to outgoing connections, of which a test run has thousands: one of them could take it before the server does. */
const freePort = (): Promise<number> =>
  new Promise((done) => {
    const port = 10_000 + Math.floor(Math.random() * 20_000)
    const probe = createServer()
    probe.once("error", () => done(freePort()))
    probe.listen(port, "127.0.0.1", () => probe.close(() => done(port)))
  })

const leporello = async (root: string, args: ReadonlyArray<string>, env: Record<string, string> = {}) =>
  (await run(php, [join(repo, "bin/leporello"), ...args], { cwd: root, env: { ...process.env, ...env } })).stdout

const SetupSecret = Schema.fromJsonString(Schema.Struct({ setupSecret: Schema.String }))
const CheckOutput = Schema.fromJsonString(Schema.Struct({ content: Schema.Unknown }))
const Envelope = Schema.fromJsonString(Schema.Struct({ to: Schema.Array(Schema.String), data: Schema.String }))

const quotedPrintable = (text: string) =>
  Buffer.from(
    text.replace(/=\r\n/g, "").replace(/=([0-9A-F]{2})/g, (_, hex: string) => String.fromCharCode(Number.parseInt(hex, 16))),
    "latin1",
  ).toString("utf8")

const exists = (path: string) =>
  access(path).then(
    () => true,
    () => false,
  )

const until = async (done: () => Promise<boolean>, what: string) => {
  const deadline = Date.now() + 30_000
  while (!(await done())) {
    if (Date.now() > deadline) throw new Error(`Gave up waiting for ${what}`)
    await new Promise((resolve) => setTimeout(resolve, 50))
  }
}

const startMailbox = async (folder: string) => {
  await mkdir(folder)
  const server = spawn(php, [join(repo, "tests/fixtures/hosts/smtp-server.php"), "starttls", folder, MAILBOX_USER, MAILBOX_PASSWORD], {
    stdio: ["ignore", "ignore", "inherit"],
  })
  await until(() => exists(join(folder, "ca.pem")), "the mailbox")
  return { server, port: Number((await readFile(join(folder, "address"), "utf8")).split(":")[1]) }
}

const readMails = async (folder: string, count: number): Promise<ReadonlyArray<Mail>> => {
  const sent = async () => (await readdir(folder)).filter((name) => /^\d+\.json$/.test(name))
  await until(async () => (await sent()).length >= count, `${count} mails`)
  const names = (await sent()).toSorted((a, b) => Number.parseInt(a, 10) - Number.parseInt(b, 10))
  return Promise.all(
    names.map(async (name) => {
      const { to, data } = Schema.decodeUnknownSync(Envelope)(await readFile(join(folder, name), "utf8"))
      return { to, text: quotedPrintable(data.slice(data.indexOf("\r\n\r\n") + 4)) }
    }),
  )
}

// The browser calls the Site on localhost, and the Site sends mail to the mailbox on `smtpPort`.
const configure = async (root: string, smtpPort: number) => {
  const config = join(root, "site/config.php")
  await writeFile(
    config,
    (await readFile(config, "utf8"))
      .replace("'hosts' => ['backstube-moewe.test'],", "'hosts' => ['backstube-moewe.test', 'localhost'],")
      .replace("'host' => 'smtp.backstube-moewe.test',\n        'port' => 587,", `'host' => '127.0.0.1',\n        'port' => ${smtpPort},`),
  )
}
const FromMarkdown = Schema.fromJsonString(Schema.Struct({ doc: Schema.Unknown }))

// The fixture's Termin Template holds no list, so the panel's Site gives it one, and the Kurs Page two items.
const withList = async (root: string) => {
  const schema = join(root, "site/schema.php")
  await writeFile(
    schema,
    (await readFile(schema, "utf8"))
      .replace(
        "Email::make('email', 'E-Mail'),",
        "Email::make('email', 'E-Mail'),\n            Items::make('ablauf', 'Ablauf')->fields(Time::make('zeit', 'Uhrzeit')->required(), Text::make('schritt', 'Schritt')->required()),",
      ),
  )
  const kurs = join(root, "content/termine/brotbackkurs/page.json")
  const page = JSON.parse(await readFile(kurs, "utf8"))
  page.fields.ablauf = [
    { id: ABLAUF[0], fields: { zeit: "10:00", schritt: "Sauerteig ansetzen" } },
    { id: ABLAUF[1], fields: { zeit: "12:00", schritt: "Brote formen" } },
  ]
  await writeFile(kurs, `${JSON.stringify(page, null, 4)}\n`)
}

// An article whose rich text allows every node, mark and Embed of the fixture Schema.
const withArticle = async (root: string) => {
  await mkdir(join(root, "content/aktuelles"))
  const page = {
    format: 2,
    id: ARTIKEL,
    template: "artikel",
    status: "listed",
    fields: { title: "Neu in der Backstube", text: { type: "doc", content: [{ type: "paragraph", content: [{ type: "text", text: "Ab Montag frisch." }] }] } },
  }
  await writeFile(join(root, "content/aktuelles/page.json"), `${JSON.stringify(page, null, 4)}\n`)
}

// Two more custom Field types for the Angebot Template: a delivery, whose shape uses every kind of part
// the generated form edits, and free extras, an object without properties, which it cannot edit.
// The Stollen Page uses the Template.
const withCustomTypes = async (root: string) => {
  const schema = join(root, "site/schema.php")
  await writeFile(
    schema,
    (await readFile(schema, "utf8"))
      .replace(
        "    ->fieldTypes(\n",
        // A function, so the pattern's "$'" stays as written.
        () => `    ->fieldTypes(
        FieldType::make('lieferung', 'Lieferung')
            ->shape([
                'type' => 'object',
                'properties' => [
                    'art' => ['type' => 'string', 'title' => 'Art', 'enum' => ['abholen', 'bringen']],
                    'tage' => ['type' => 'array', 'title' => 'Tage', 'minItems' => 1, 'maxItems' => 3, 'items' => [
                        'type' => 'object',
                        'properties' => [
                            'tag' => ['type' => 'string', 'title' => 'Tag', 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'],
                            'stueck' => ['type' => 'integer', 'title' => 'Stück', 'minimum' => 1, 'maximum' => 50],
                        ],
                        'required' => ['tag', 'stueck'],
                        'additionalProperties' => false,
                    ]],
                    'gekuehlt' => ['type' => 'boolean', 'title' => 'Gekühlt'],
                    'notiz' => ['type' => 'string', 'title' => 'Notiz', 'maxLength' => 20, 'description' => 'Kurz, für den Fahrer.'],
                ],
                'required' => ['art', 'tage'],
                'additionalProperties' => false,
            ])
            ->validate(static fn (\\stdClass $lieferung): array => $lieferung->art === 'bringen' && !isset($lieferung->notiz) ? ['notiz: is needed for a delivery'] : []),
        FieldType::make('frei', 'Frei')->shape(['type' => 'object']),
`,
      )
      .replace(
        "Custom::make('gilt', 'Gilt')->of('zeitraum')->required(),",
        "Custom::make('gilt', 'Gilt')->of('zeitraum')->required(),\n            Custom::make('lieferung', 'Lieferung')->of('lieferung'),\n            Custom::make('extras', 'Extras')->of('frei'),",
      ),
  )
  await mkdir(join(root, "content/stollen"))
  const page = { format: 2, id: STOLLEN, template: "angebot", status: "listed", fields: { title: "Stollen", gilt: { von: "2027-12-01", bis: "2027-12-24" }, lieferung: null, extras: null } }
  await writeFile(join(root, "content/stollen/page.json"), `${JSON.stringify(page, null, 4)}\n`)
}

/** The Site a test runs against: the test fixture, or the starter Site every client Site begins from. */
export type Fixture = "site" | "starter"

const layOut = async (root: string, smtpPort: number, fixture: Fixture) => {
  await cp(join(repo, fixture === "starter" ? "starter" : "tests/fixtures/site"), root, { recursive: true })
  await configure(root, smtpPort)
  if (fixture === "site") {
    await withList(root)
    await withArticle(root)
    await withCustomTypes(root)
  }
  // A Deploy uploads the release with what `leporello build` wrote.
  await leporello(root, ["build"])
  const release = join(root, "releases/test")
  await mkdir(join(release, "vendor"), { recursive: true })
  await rename(join(root, "site"), join(release, "site"))
  await rename(join(root, "build"), join(release, "build"))
  if (await exists(join(root, "assets"))) await rename(join(root, "assets"), join(release, "assets"))
  await cp(join(repo, "webspace/bootstrap.php"), join(release, "bootstrap.php"))
  await writeFile(join(release, "vendor/autoload.php"), `<?php\n\nreturn require ${JSON.stringify(join(repo, "vendor/autoload.php"))};\n`)
  await cp(join(repo, "webspace/index.php"), join(root, "index.php"))
  for (const folder of ["pointers", "cache", "media"]) await mkdir(join(root, folder), { recursive: true })
  await writeFile(join(root, "pointers/00000001-test"), "")

  // The starter's search index, which a Publish writes, for the search box on its Pages.
  if (fixture === "starter") await leporello(root, ["due"])
  const { setupSecret } = Schema.decodeUnknownSync(SetupSecret)(await leporello(root, ["setup:secret"]))
  await leporello(root, ["user:create", "--admin", EMAIL], { LEPORELLO_SETUP_SECRET: setupSecret, LEPORELLO_PASSWORD: PASSWORD })
  await leporello(root, ["smtp:password"], { LEPORELLO_SMTP_PASSWORD: MAILBOX_PASSWORD })
}

// Whether PHP's server took its port. When another test took it first, PHP ends, and that test's Site would answer in its place.
const started = (server: ChildProcess) =>
  new Promise<boolean>((done) => {
    let said = ""
    server.stderr?.on("data", (chunk: Buffer) => {
      said = (said + chunk.toString()).slice(-2000)
      if (said.includes("Development Server")) done(true)
    })
    server.once("exit", () => done(false))
  })

// A Site shows photos, which Apache serves from media/ on a webspace; the router does that for PHP's server.
const serve = async (root: string, env: Record<string, string>, ini: Readonly<Record<string, string>>): Promise<{ server: ChildProcess; port: number }> => {
  const port = await freePort()
  // A test changes the Schema where a Deploy brings a new folder, and PHP looks at a changed file again only every 2 seconds.
  const settings = Object.entries({ "opcache.revalidate_freq": "0", ...ini }).flatMap(([name, value]) => ["-d", `${name}=${value}`])
  const router = join(repo, "tests/fixtures/hosts/webspace-router.php")
  const server = spawn(php, [...settings, "-S", `127.0.0.1:${port}`, "-t", root, router], { stdio: ["ignore", "ignore", "pipe"], env: { ...process.env, ...env } })
  if (!(await started(server))) return serve(root, env, ini)
  const deadline = Date.now() + 30_000
  while (Date.now() < deadline) {
    const answered = await fetch(`http://127.0.0.1:${port}/`).then(
      () => true,
      () => false,
    )
    if (answered) return { server, port }
    await new Promise((done) => setTimeout(done, 50))
  }
  server.kill()
  throw new Error("The PHP server did not start")
}

let colleagueSets = 0

/**
 * A stand-in for the hosts of OAuth client documents, since tests have no network, as seam 2's
 * ClientMetadataHosts starts it. It serves Claude's document, and the Site sends every outbound
 * connection to it and trusts its certificate.
 */
const metadataHosts = async (root: string): Promise<{ hosts: ChildProcess; env: Record<string, string> }> => {
  const folder = `${root}.metadata-hosts`
  await mkdir(folder)
  await writeFile(
    join(folder, "documents.json"),
    JSON.stringify({
      [CLAUDE]: {
        client_id: CLAUDE,
        client_name: "Claude",
        client_uri: "https://claude.ai",
        redirect_uris: [CLAUDE_CALLBACK],
        grant_types: ["authorization_code", "refresh_token", "urn:ietf:params:oauth:grant-type:jwt-bearer"],
        response_types: ["code"],
        token_endpoint_auth_method: "none",
      },
    }),
  )
  const hosts = spawn(php, [join(repo, "tests/fixtures/hosts/client-metadata-server.php"), folder], { stdio: "ignore" })
  const deadline = Date.now() + 30_000
  while (await access(join(folder, "cert.pem")).then(() => false, () => true)) {
    if (Date.now() > deadline) throw new Error("The metadata hosts did not start")
    await new Promise((done) => setTimeout(done, 50))
  }
  return { hosts, env: { LEPORELLO_TEST_OUTBOUND_ADDRESS: await readFile(join(folder, "address"), "utf8"), LEPORELLO_TEST_OUTBOUND_CA: join(folder, "cert.pem") } }
}

export const test = base.extend<{ fixture: Fixture; outbound: boolean; enrolled: boolean; ini: Readonly<Record<string, string>>; pauseAt: string; site: Site; tells: void }>({
  fixture: ["site", { option: true }],
  /** Whether the Site may fetch OAuth client documents, from the stand-in. */
  outbound: [false, { option: true }],
  /** Whether Anna, the admin, set up her authenticator app before the test. */
  enrolled: [true, { option: true }],
  /** PHP settings of the host, such as `memory_limit`. */
  ini: [{}, { option: true }],
  /** Where the server is slow in each request, as `<crash point>:<seconds>` (src/TestHooks.php). */
  pauseAt: ["", { option: true }],
  /** What the log of a failing test lacks: requests that broke, errors of the page's scripts, and the words on the screen. */
  tells: [
    async ({ page }, use, info) => {
      const told: Array<string> = []
      page.on("requestfailed", (request) => void told.push(`${request.method()} ${request.url()}: ${request.failure()?.errorText}`))
      page.on("response", (response) => void (response.status() >= 500 && told.push(`${response.status()} ${response.url()}`)))
      page.on("pageerror", (error) => void told.push(`${error.name}: ${error.message}`))
      await use()
      if (info.status === info.expectedStatus) return
      const words = await page.locator("body").innerText({ timeout: 2000 }).catch(() => "(no page)")
      console.log(["What the page went through:", ...told.slice(-20), `On the screen at ${page.url()}:`, words.slice(0, 800)].join("\n"))
    },
    { auto: true },
  ],
  site: async ({ fixture, outbound, enrolled, ini, pauseAt }, use, info) => {
    const scratch = await mkdtemp(join(tmpdir(), "leporello-panel-"))
    const root = join(scratch, "site")
    const mailbox = join(scratch, "mailbox")
    const smtp = await startMailbox(mailbox)
    await layOut(root, smtp.port, fixture)
    const metadata = outbound ? await metadataHosts(root) : null
    const { server, port } = await serve(root, { LEPORELLO_TEST_SMTP_CA: join(mailbox, "ca.pem"), LEPORELLO_TEST_PAUSE_AT: pauseAt, ...metadata?.env }, ini)
    // What PHP wrote to its log, for a test that fails.
    let log: ReadonlyArray<string> = []
    server.stderr?.on("data", (chunk: Buffer) => {
      log = [...log, ...chunk.toString().split("\n").filter((line) => !/^$| (Accepted|Closing|Closed without)/.test(line))].slice(-20)
    })
    const url = `http://localhost:${port}`
    const next = codes()
    const anna = enrolled ? await enrolAnna(url) : null
    if (anna !== null) await anna.api("POST", "totp/confirm", { code: await next(anna.secret) })
    let assistantToken: string | null = null
    const code = (secret?: string) => {
      const from = secret ?? anna?.secret
      if (from === undefined) throw new Error("Anna has no authenticator app in this test.")
      return next(from)
    }
    try {
      await use({
        url,
        code,
        secondFactor: async (page) => {
          await page.getByLabel("Code aus der App auf deinem Handy").fill(await code())
          await page.getByRole("button", { name: "Bestätigen" }).click()
          // A test that reloads at once would break the login off, whose answer brings the session.
          await expect(page.getByLabel("Code aus der App auf deinem Handy")).toHaveCount(0)
        },
        assistant: async (tool, args) => {
          if (anna === null) throw new Error("Only an enrolled admin has an Assistant.")
          if (assistantToken === null) {
            const { account } = Schema.decodeUnknownSync(SessionAccount)(await anna.api("GET", "session"))
            assistantToken = Schema.decodeUnknownSync(TokenAnswer)(await anna.api("POST", `accounts/${account.id}/tokens`, { name: "claude.ai (Claude)" })).secret
          }
          return callTool(url, assistantToken, tool, tool === "propose_change" ? await asRead(args, async (page) => callTool(url, assistantToken ?? "", "get_page", { page })) : args)
        },
        createEditor: async (email, password) => {
          if (anna === null) throw new Error("Only an enrolled admin creates accounts.")
          const { link } = Schema.decodeUnknownSync(LinkAnswer)(await anna.api("POST", "accounts", { email }))
          await apiClient(url)("POST", "password", { token: link.token, password })
        },
        photo: async (name, width, height, orientation = 1) => {
          const file = join(scratch, name)
          await run(php, ["-d", "memory_limit=-1", join(repo, "tests/fixtures/hosts/photo.php"), file, String(width), String(height), String(orientation)])
          return file
        },
        root,
        read: (path) => readFile(join(root, path), "utf8"),
        check: async () => Schema.decodeUnknownSync(CheckOutput)(await leporello(root, ["check"])).content,
        mails: (count) => readMails(mailbox, count),
        // In one step, as Leporello writes: a request may be reading the file.
        write: async (path, content) => {
          await writeFile(join(root, `${path}.part`), content)
          await rename(join(root, `${path}.part`), join(root, path))
        },
        publishAsColleague: async (page, changes) => {
          const id = `cs_01JFQC011EGE${String(++colleagueSets).padStart(14, "0")}`
          const set = {
            id,
            status: "approved",
            format: 2,
            author: "user:ben",
            changes: Object.entries(changes).map(([field, [before, after]]) => ({ page, field, before, after })),
          }
          await writeFile(join(root, `content/.changes/pending/${id}.json`), JSON.stringify(set))
          await leporello(root, ["publish", id])
        },
        redact: async (page, field) => {
          await leporello(root, ["redact", page, field, "Löschanfrage"])
        },
        wakeUpAt: async (now) => {
          // `due` exits with 1 when a set conflicts.
          await leporello(root, ["due"], { LEPORELLO_TEST_NOW: now, LEPORELLO_TEST_SMTP_CA: join(mailbox, "ca.pem") }).catch((error: { readonly code?: unknown }) => {
            if (error.code !== 1) throw error
          })
        },
        fromMarkdown: async (markdown) => {
          const file = join(root, "richtext.md")
          await writeFile(file, markdown)
          return JSON.stringify(Schema.decodeUnknownSync(FromMarkdown)(await leporello(root, ["richtext:from-markdown", file])).doc)
        },
      })
    } finally {
      if (info.status !== info.expectedStatus && log.length > 0) console.log(["What the server said:", ...log].join("\n").slice(0, 4000))
      server.kill()
      smtp.server.kill()
      metadata?.hosts.kill()
      await rm(scratch, { recursive: true, force: true })
    }
  },
})

/** The way to every place in the panel: the rail, or on a phone the tabs, which go while a record is open. */
export const places = (page: Page) => page.getByRole("navigation", { name: "Bereiche" })

/** The list of Pages on the screen "Seiten". */
export const tree = (page: Page) => page.getByRole("navigation", { name: "Seiten" })

/** Goes to a place by its name: by the rail or a tab, or on a phone by the start page, which has those the tabs lack. */
export const go = async (page: Page, name: string) => {
  const back = page.locator(".bar-back")
  await expect(places(page).or(back).first()).toBeVisible()
  if (!(await places(page).isVisible())) await back.click()
  const link = places(page).getByRole("link", { name })
  await expect(places(page)).toBeVisible()
  if ((await link.count()) > 0) return link.click()
  await places(page).getByRole("link", { name: "Start" }).click()
  await page.getByRole("list", { name: "Alles andere" }).getByRole("link", { name }).click()
}

/** Goes to the media library with every file in it. */
export const toLibrary = async (page: Page, name: "Fotos" | "Dokumente" = "Fotos") => {
  await go(page, name)
  await expect(page.getByRole("region", { name, exact: true })).toBeVisible()
}

/** Opens one of the screens about people and settings. */
export const openSetting = async (page: Page, name: string) => {
  await go(page, "Zugang")
  await page.getByRole("main").getByRole("link", { name }).click()
}

/**
 * Leaves a report of just now, as a run on a host with these checks does. Technik runs the check itself without
 * one, which keeps PHP's built-in server busy until every probe gave up.
 */
export const reportOf = async (site: Site, checks: Readonly<Record<string, unknown>>) => {
  await mkdir(join(site.root, "storage/doctor"), { recursive: true })
  await site.write("storage/doctor/report.json", JSON.stringify({ checkedAt: new Date().toISOString(), lock: "flock", checks: { php: { ok: true, version: "8.3.1" }, ...checks } }))
}

/** Opens one of the person's own things on the page about people and settings. */
export const openOwn = async (page: Page, name: string) => {
  await go(page, "Zugang")
  await page.getByRole("main").locator("summary").filter({ hasText: name }).click()
}

export const logOut = async (page: Page) => {
  if (!(await page.getByRole("button", { name: "Abmelden" }).isVisible())) await go(page, "Start")
  await page.getByRole("button", { name: "Abmelden" }).click()
}

/** Takes an entry out of a list, which has to be open for that. */
export const removeEntry = async (list: Locator, label: string) => {
  const entry = list.getByRole("group", { name: label, exact: true })
  const button = entry.getByRole("button", { name: `${label} entfernen` })
  const line = entry.locator(".li-t").first()
  await expect(button.or(line).first()).toBeVisible()
  if (!(await button.isVisible())) await line.click()
  await button.click()
}

/** Leaves the open record for the list it is in. */
export const leave = (page: Page) => page.locator(".bar-back").click()

/** Starts a new Page from the list of Pages. */
export const newPage = async (page: Page) => {
  await toPages(page)
  await page.getByRole("main").getByRole("link", { name: "Neue Seite", exact: true }).click()
}

const toPages = async (page: Page) => {
  if (!(await tree(page).isVisible())) await go(page, "Seiten")
  await expect(tree(page)).toBeVisible()
}

/** Opens a folder in the list of Pages, where its Pages lie folded away. The browser keeps it open. */
export const unfold = async (page: Page, folder = "Termine") => {
  await toPages(page)
  const toggle = tree(page).getByRole("button", { name: `in „${folder}“` })
  if ((await toggle.getAttribute("aria-expanded")) === "false") await toggle.click()
}

/** Opens a Page from the list of Pages, or from the list of its Area. */
export const openPage = async (page: Page, title: string, exact = false) => {
  await toPages(page)
  const link = tree(page).getByRole("link", { name: title, exact })
  for (let closed = tree(page).getByRole("button", { expanded: false, name: / in „/ }); (await link.count()) === 0 && (await closed.count()) > 0; ) await closed.first().click()
  if ((await link.count()) > 0) return link.first().click()
  const row = page.getByRole("main").getByRole("link", { name: title, exact })
  for (const area of ["Termine", "Aktuelles"]) {
    await go(page, area)
    await expect(page.getByRole("main").getByRole("heading", { level: 1, name: area })).toBeVisible()
    if ((await row.count()) > 0) return row.first().click()
  }
  throw new Error(`No list has the Page ${title}`)
}


/** Searches a link's target in `field` and takes the one named `name`. `tab` is what is looked through, the Pages without it. */
export const chooseTarget = async (field: Locator, query: string, name: string | RegExp, tab?: string) => {
  const search = field.getByRole("combobox", { name: "Wohin soll der Link führen?" })
  if (!(await search.isVisible())) await field.getByRole("button", { name: /Ziel wählen$/ }).click()
  if (tab !== undefined) await field.getByRole("group", { name: "Zeigen" }).getByRole("button", { name: tab }).click()
  await search.fill(query)
  await field.getByRole("option", { name }).first().click()
}

/** Where a link leads, in the words the person reads. */
export const targetOf = (field: Locator) => field.getByRole("group", { name: "Führt zu" })

export { expect } from "@playwright/test"

/** Picks what a new Page becomes, where the Site has more than one kind. */
export const chooseKind = (page: Page, label: string) => page.getByRole("radiogroup", { name: "Was wird es?" }).getByRole("radio", { name: label, exact: true }).check()

/** Opens what is about the open Page rather than on it: its address, where it lies and who sees it. */
export const openSettings = (page: Page) => page.getByRole("tab", { name: "Einstellungen" }).click()
