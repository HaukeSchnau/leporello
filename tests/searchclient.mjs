// Runs queries through the browser's search client, the bundle a Site serves, against one language's
// index on disk, and prints what `leporello search` prints for each. Test harness for SearchClientTest.
// Usage: node searchclient.mjs <search/<lang> folder> <lang> [<older manifest>] < queries.json, a list of {query, typing}
import { readFile } from "node:fs/promises"
import { text } from "node:stream/consumers"
import { searchIndex } from "../js/search.min.js"

const [folder, lang] = process.argv.slice(2)
const manifest = `${folder}/manifest.json`
const old = process.argv[4] === undefined ? null : await readFile(process.argv[4])
let manifests = 0
const index = searchIndex({
  base: folder,
  lang,
  fetch: async (path) => {
    // The page loaded the manifest given as the third argument before the index moved on.
    if (path === manifest && old !== null && manifests++ === 0) return new Response(old)
    return readFile(path).then((bytes) => new Response(bytes), () => new Response(null, { status: 404 }))
  },
})
const answers = []
for (const { query, typing } of JSON.parse(await text(process.stdin))) {
  const { total, hits, terms } = await index.search(query, { typing })
  const pages = await Promise.all(hits.map(async (hit) => ({ ...(await index.page(hit)), score: hit.score })))
  answers.push({ query, total, hits: pages, terms })
}
process.stdout.write(JSON.stringify(answers))
