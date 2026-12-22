// Runs queries through the browser's search client, the bundle a Site serves, against one language's
// index on disk, and prints what `leporello search` prints for each. Test harness for SearchClientTest.
// Usage: node searchclient.mjs <search/<lang> folder> <lang> < queries.json, a list of {query, typing}
import { readFile } from "node:fs/promises"
import { text } from "node:stream/consumers"
import { searchIndex } from "../js/search.min.js"

const [folder, lang] = process.argv.slice(2)
const index = searchIndex({ base: folder, lang, fetch: async (path) => new Response(await readFile(path)) })
const answers = []
for (const { query, typing } of JSON.parse(await text(process.stdin))) {
  const { total, hits, terms } = await index.search(query, { typing })
  const pages = await Promise.all(hits.map(async ({ doc, score }) => ({ ...(await index.page(doc)), score })))
  answers.push({ query, total, hits: pages, terms })
}
process.stdout.write(JSON.stringify(answers))
