// The browser's side of the search index that src/Search/LanguageIndex.php writes. It turns a query into
// terms as src/Search/Tokens.php does and scores Pages as src/Search/Query.php does, so a visitor gets the
// hits `leporello search` prints, in the same order. Change one side and the other in the same commit.
import GermanStemmer from "./snowball/german-stemmer.js"
import EnglishStemmer from "./snowball/english-stemmer.js"

// Query.php's constants.
const K1 = 1.2
const B = 0.75
const TITLE_BONUS = 2
const PREFIX_WEIGHT = 0.5
const MAX_EXPANSIONS = 50
const MIN_PREFIX = 3

// The excerpt: SearchContent.php's snippet length, and how much text it shows before the match.
const EXCERPT = 160
const BEFORE = 60

const WORD = /[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*/gu
const STEMMERS = { de: GermanStemmer, en: EnglishStemmer }

const withoutAccents = (word) => word.normalize("NFD").replace(/\p{Mn}+/gu, "")

/** Tokens::fold: a half-typed German word as its stem would spell it. */
const fold = (word) =>
  withoutAccents(word.replace(/ß/gu, "ss").replace(/(?<!q)ae/gu, "a").replace(/(?<!q)oe/gu, "o").replace(/(?<!q)ue/gu, "u"))

const length = (text) => [...text].length

/** PHP's byte order of UTF-8 strings, which is the order of code points. */
const byCodePoint = (a, b) => {
  const x = [...a]
  const y = [...b]
  for (let i = 0; i < Math.min(x.length, y.length); i++) {
    const d = x[i].codePointAt(0) - y[i].codePointAt(0)
    if (d !== 0) return d
  }
  return x.length - y.length
}

const hex = (text) => [...new TextEncoder().encode(text)].map((byte) => byte.toString(16).padStart(2, "0")).join("")

const inflate = async (response) =>
  new Response(response.body.pipeThrough(new DecompressionStream("gzip"))).text()

/**
 * Runs `work`, and once more when the index version it read is gone: a redaction deletes the one before
 * at once, and a page left open still holds the old manifest. The second run loads the new one.
 */
const onceMoreWhenGone = async (work) => {
  try {
    return await work()
  } catch (error) {
    if (error.versionGone !== true) throw error
    return work()
  }
}

/**
 * One language's index under `base`, such as `/search/de`. It loads the manifest once, then only
 * the files a query needs: the shards of its words, and for each hit a visitor sees, the bucket
 * with its URL and title and the fragment with its text. A hit belongs to the version that was
 * searched, since another one numbers its Pages differently.
 */
export function searchIndex({ base, lang, fetch: get = globalThis.fetch }) {
  const stemmer = STEMMERS[lang] === undefined ? null : new STEMMERS[lang]()
  const stems = new Map()
  const files = new Map()

  const stem = (word) => {
    let found = stems.get(word)
    if (found === undefined) {
      found = stemmer === null ? word : stemmer.stemWord(word)
      if (!/^[A-Za-z0-9]+$/.test(found)) found = withoutAccents(found)
      stems.set(word, found)
    }
    return found
  }

  const words = (text) => text.toLowerCase().match(WORD) ?? []

  /** Tokens::of: a hyphenated word counts as its parts and as the parts joined. */
  const terms = (text) =>
    words(text).flatMap((word) => (word.includes("-") ? [...word.split("-"), word.replaceAll("-", "")] : [word]).map(stem))

  const load = (path, read) => {
    if (!files.has(path)) {
      const loading = get(`${base}/${path}`).then((response) => {
        if (!response.ok) throw Object.assign(new Error(`${base}/${path} answered ${response.status}`), { status: response.status })
        return read(response)
      })
      // A failed fetch is tried again by the next query.
      loading.catch(() => files.delete(path))
      files.set(path, loading)
    }
    return files.get(path)
  }
  const manifest = () => load("manifest.json", (response) => response.json())
  const inVersion = (index, path, read) =>
    load(`${index.version}/${path}`, read).catch((error) => {
      if (error.status !== 404 && error.status !== 410) throw error
      files.delete("manifest.json")
      throw Object.assign(error, { versionGone: true })
    })
  const json = async (response) => JSON.parse(await inflate(response))
  // Sorted as PHP lists the terms, which decides which longer terms make the cut on a tie.
  const shard = (index, key) =>
    inVersion(index, `t/${hex(key)}.gz`, async (response) => {
      const parsed = await json(response)
      return new Map(Object.keys(parsed).sort(byCodePoint).map((term) => [term, parsed[term]]))
    })

  /** The best score of each Page among one word's matching terms, with one IDF for the word. */
  const scores = (matches, shardTerms, { n, avgdl, dl }) => {
    const postings = []
    const pages = new Set()
    for (const [term, weight] of matches) {
      const list = shardTerms.get(term) ?? []
      for (let j = 0, doc = 0; j + 1 < list.length; j += 2) {
        doc += list[j]
        postings.push([doc, list[j + 1], weight])
        pages.add(doc)
      }
    }
    const idf = Math.log(1 + (n - pages.size + 0.5) / (pages.size + 0.5))
    const byDoc = new Map()
    for (const [doc, packed, weight] of postings) {
      const tf = packed >> 1
      const relative = avgdl > 0 ? (dl[doc] ?? 0) / avgdl : 0
      const score = weight * idf * ((tf * (K1 + 1)) / (tf + K1 * (1 - B + B * relative)) + (packed & 1) * TITLE_BONUS)
      byDoc.set(doc, Math.max(byDoc.get(doc) ?? 0, score))
    }
    return byDoc
  }

  const searchOnce = async (query, typing) => {
    const index = await manifest()
    const shards = new Set(index.shards)
    const queryWords = words(query).map((word) => {
      const typed = word.replaceAll("-", "")
      return [typed, stem(typed)]
    })
    let found = null
    const matched = []
    for (const [i, [typed, wordStem]] of queryWords.entries()) {
      const key = [...wordStem].slice(0, 2).join("")
      const shardTerms = shards.has(key) ? await shard(index, key) : new Map()
      const prefixes = [wordStem]
      if (typing && i === queryWords.length - 1) prefixes.push(lang === "de" ? fold(typed) : typed)
      const longer = [...shardTerms.keys()].filter(
        (term) => term !== wordStem && prefixes.some((prefix) => length(prefix) >= MIN_PREFIX && term.startsWith(prefix)),
      )
      longer.sort((a, b) => shardTerms.get(b).length - shardTerms.get(a).length)
      const matches = [
        ...(shardTerms.has(wordStem) ? [[wordStem, 1]] : []),
        ...longer.slice(0, MAX_EXPANSIONS).map((term) => [term, PREFIX_WEIGHT]),
      ]
      matched.push(...matches.map(([term]) => term))
      const wordScores = scores(matches, shardTerms, index)
      if (found === null) {
        found = wordScores
      } else {
        for (const [doc, score] of found) {
          if (wordScores.has(doc)) found.set(doc, score + wordScores.get(doc))
          else found.delete(doc)
        }
      }
    }
    const hits = [...(found ?? [])].map(([doc, score]) => ({ index, doc, score }))
    hits.sort((a, b) => b.score - a.score || a.doc - b.doc)
    return { total: hits.length, hits, terms: [...new Set(matched)] }
  }

  return {
    /**
     * Every Page that holds every word of `query`, the best first, and the indexed terms the words
     * matched. With `typing`, the last word as typed is a prefix too.
     *
     * @returns {Promise<{total: number, hits: Array<{index: object, doc: number, score: number}>, terms: string[]}>}
     */
    search: (query, { typing = false } = {}) => onceMoreWhenGone(() => searchOnce(query, typing)),

    /** The URL and title of a hit's Page or PDF. */
    async page({ index, doc }) {
      const size = Math.max(1, index.bucket)
      const rows = await inVersion(index, `m/${Math.floor(doc / size)}.gz`, json)
      const [url, title] = rows[doc % size]
      return { url, title }
    },

    /** The text of a hit's Page or PDF, as its fragment holds it. */
    text: ({ index, doc }) => inVersion(index, `f/${doc}.gz`, inflate),

    /**
     * At most 160 characters around the words with one of `matchedTerms`, cut at spaces, as parts that
     * say whether to mark them: every word with one of the terms.
     *
     * @returns {Array<[string, boolean]>}
     */
    excerpt(text, matchedTerms) {
      const wanted = new Set(matchedTerms)
      const termsOf = (word) => terms(word).filter((term) => wanted.has(term))
      const isMatch = (word) => termsOf(word).length > 0
      // The passage that holds the most different terms, the earliest on a tie, so a query of several
      // words shows them together where the text has them together.
      const matches = [...text.matchAll(WORD)].filter(([word]) => isMatch(word))
      let [start, end, most] = [0, 0, 0]
      for (const [i, match] of matches.entries()) {
        const near = matches.slice(i).filter((other) => other.index + other[0].length <= match.index + EXCERPT)
        const found = new Set(near.flatMap(([word]) => termsOf(word))).size
        if (found > most) {
          const last = near.at(-1)
          ;[start, end, most] = [match.index, last.index + last[0].length, found]
        }
      }
      let from = 0
      let to = text.length
      if (text.length > EXCERPT) {
        from = Math.max(0, start - Math.min(BEFORE, EXCERPT - (end - start)))
        const space = from === 0 ? -1 : text.slice(from).search(/\s/)
        if (space !== -1 && from + space < start) from += space + 1
        to = Math.min(text.length, from + EXCERPT)
        const back = to === text.length ? -1 : Math.max(text.lastIndexOf(" ", to), text.lastIndexOf("\n", to))
        if (back !== -1 && back >= end) to = back
      }
      const cut = text.slice(from, to).trim()
      const parts = from > 0 ? [["…", false]] : []
      let at = 0
      for (const match of cut.matchAll(WORD)) {
        if (!isMatch(match[0])) continue
        if (match.index > at) parts.push([cut.slice(at, match.index), false])
        parts.push([match[0], true])
        at = match.index + match[0].length
      }
      if (at < cut.length) parts.push([cut.slice(at), false])
      if (to < text.length) parts.push(["…", false])
      return parts
    },
  }
}
