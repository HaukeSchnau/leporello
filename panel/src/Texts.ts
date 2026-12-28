import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import * as Schema from "effect/Schema"
import { useEffect, useState } from "react"
import { Api } from "./Api.ts"

// What the one search finds in the text of Pages (src/Search/TeamSearch.php). The server reads them, so this comes a
// moment after the hits by name, which the panel has loaded.

export const TextHit = Schema.Struct({
  page: Schema.String,
  /** The Field the text is edited in. */
  field: Schema.String,
  /** The language the text is in, unless it is German. */
  lang: Schema.optionalKey(Schema.String),
  /** The words around the match. Every second part is one. */
  text: Schema.Array(Schema.String),
})
export interface TextHit extends Schema.Schema.Type<typeof TextHit> {}

const Answer = Schema.Struct({ total: Schema.Number, hits: Schema.Array(TextHit) })

/** The cursor's place in a Field at the first match: the words around it, and how far into them it is. */
export const aim = ([before = "", ...rest]: ReadonlyArray<string>) => ({ shown: [before, ...rest].join("").replaceAll("…", ""), offset: before.replace("…", "").length })

/** The answer to one query. */
export interface Found extends Schema.Schema.Type<typeof Answer> {
  readonly query: string
}

/** While the person goes on typing, nothing is asked. */
const PAUSE = 120
/** One letter is in every text. */
const SHORTEST = 2

/** What the texts hold of `query`: null while the answer is on its way, and `failed` when none came. */
export const useTexts = (query: string): Found | "failed" | null => {
  const [found, setFound] = useState<{ readonly query: string; readonly answer: Found | "failed" }>()
  const words = query.trim()
  const isShort = words.length < SHORTEST
  useEffect(() => {
    if (isShort) return
    const asking = new AbortController()
    const timer = setTimeout(async () => {
      const result = await Effect.runPromise(Effect.result(Api.send("GET", `search?q=${encodeURIComponent(words)}`).pipe(Effect.flatMap(Api.decode(Answer)))), { signal: asking.signal }).catch(() => undefined)
      if (result === undefined || asking.signal.aborted) return
      setFound({ query: words, answer: Result.isSuccess(result) ? { ...result.success, query: words } : "failed" })
    }, PAUSE)
    return () => {
      clearTimeout(timer)
      asking.abort()
    }
  }, [words, isShort])
  if (isShort) return { query: words, total: 0, hits: [] }
  return found?.query === words ? found.answer : null
}

export * as Texts from "./Texts.ts"
