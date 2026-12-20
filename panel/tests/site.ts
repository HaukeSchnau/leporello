import { execFile, spawn, type ChildProcess } from "node:child_process"
import { cp, mkdir, mkdtemp, readFile, rename, rm, writeFile } from "node:fs/promises"
import { createServer } from "node:net"
import { tmpdir } from "node:os"
import { join, resolve } from "node:path"
import { promisify } from "node:util"
import { test as base } from "@playwright/test"
import * as Schema from "effect/Schema"

// Seam 3: the fixture Site laid out as a webspace, as tests/Webspace.php does for seam 2, and served
// by PHP's built-in server. The release's panel bundle is the one `vite build` wrote to panel/dist.

const repo = resolve(import.meta.dirname, "../..")
const php = process.env.PHP ?? "php"
const run = promisify(execFile)

export const EMAIL = "anna@backstube-moewe.test"
export const PASSWORD = "Sauerteig seit 1987"
export const KURS = "pg_01JFQ9BR0T0000000000000000"

export interface Site {
  /** The Site's origin. Chromium treats localhost as secure, so it keeps the Secure session cookie over plain HTTP. */
  readonly url: string
  readonly root: string
  readonly read: (path: string) => Promise<string>
}

const freePort = () =>
  new Promise<number>((done, fail) => {
    const probe = createServer()
    probe.once("error", fail)
    probe.listen(0, "127.0.0.1", () => {
      const address = probe.address()
      probe.close(() => (typeof address === "object" && address !== null ? done(address.port) : fail(new Error("no port"))))
    })
  })

const leporello = async (root: string, args: ReadonlyArray<string>, env: Record<string, string> = {}) =>
  (await run(php, [join(repo, "bin/leporello"), ...args], { cwd: root, env: { ...process.env, ...env } })).stdout

const SetupSecret = Schema.fromJsonString(Schema.Struct({ setupSecret: Schema.String }))

const layOut = async () => {
  const root = await mkdtemp(join(tmpdir(), "leporello-panel-"))
  await cp(join(repo, "tests/fixtures/site"), root, { recursive: true })
  const schema = join(root, "site/schema.php")
  await writeFile(schema, (await readFile(schema, "utf8")).replace("->hosts('backstube-moewe.test')", "->hosts('backstube-moewe.test', 'localhost')"))
  // A Deploy uploads the release with what `leporello build` wrote.
  await leporello(root, ["build"])
  const release = join(root, "releases/test")
  await mkdir(join(release, "vendor"), { recursive: true })
  await rename(join(root, "site"), join(release, "site"))
  await rename(join(root, "build"), join(release, "build"))
  await cp(join(repo, "webspace/bootstrap.php"), join(release, "bootstrap.php"))
  await writeFile(join(release, "vendor/autoload.php"), `<?php\n\nreturn require ${JSON.stringify(join(repo, "vendor/autoload.php"))};\n`)
  await cp(join(repo, "webspace/index.php"), join(root, "index.php"))
  for (const folder of ["pointers", "cache", "media"]) await mkdir(join(root, folder), { recursive: true })
  await writeFile(join(root, "pointers/00000001-test"), "")

  const { setupSecret } = Schema.decodeUnknownSync(SetupSecret)(await leporello(root, ["setup:secret"]))
  await leporello(root, ["user:create", "--admin", EMAIL], { LEPORELLO_SETUP_SECRET: setupSecret, LEPORELLO_PASSWORD: PASSWORD })
  return root
}

const serve = async (root: string): Promise<{ server: ChildProcess; port: number }> => {
  const port = await freePort()
  const server = spawn(php, ["-S", `127.0.0.1:${port}`, "-t", root, join(root, "index.php")], { stdio: ["ignore", "ignore", "pipe"] })
  const deadline = Date.now() + 10_000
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

export const test = base.extend<{ site: Site }>({
  site: async ({}, use) => {
    const root = await layOut()
    const { server, port } = await serve(root)
    try {
      await use({ url: `http://localhost:${port}`, root, read: (path) => readFile(join(root, path), "utf8") })
    } finally {
      server.kill()
      await rm(root, { recursive: true, force: true })
    }
  },
})

export { expect } from "@playwright/test"
