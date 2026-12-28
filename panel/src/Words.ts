// Which of the texts a page was made from holds the words a person clicked. A template may take a text
// apart, cut it short or put words around it, so the words on the page need not be the whole text.

/** A text a template read, and where it is stored. */
export interface Origin {
  /** A Field path: the open record's own as it is, a Site Field's behind `$site/`, and another record's behind its ID. */
  readonly path: string
  readonly text: string
}

interface Folded {
  /** Lower case, each run of white space one space, without what only breaks lines. */
  readonly text: string
  /** Where each of its characters stands in the text itself. */
  readonly at: ReadonlyArray<number>
}

const fold = (text: string): Folded => {
  let folded = ""
  const at: Array<number> = []
  for (let i = 0; i < text.length; i++) {
    const sign = text[i] ?? ""
    if (/[\u00ad\u200b\u2060\ufeff]/.test(sign)) continue
    const space = /\s/.test(sign)
    if (space && (folded === "" || folded.endsWith(" "))) continue
    const lower = sign.toLowerCase()
    folded += space ? " " : lower.length === 1 ? lower : sign
    at.push(i)
  }
  return { text: folded, at }
}

const WORD = /[\p{L}\p{N}]/u
const WORDS = /[\p{L}\p{N}]+/gu
const isWord = (sign: string | undefined) => sign !== undefined && WORD.test(sign)

/** The part from the first letter or digit to the last: a template adds "…", an arrow or a dash. */
const core = (text: string) => text.replace(/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/gu, "")

/** Where `part` starts in `text` as whole words, from `from` on, or -1. */
const wordsAt = (text: string, part: string, from = 0): number => {
  for (let at = text.indexOf(part, from); at !== -1; at = text.indexOf(part, at + 1)) if (!isWord(text[at - 1]) && !isWord(text[at + part.length])) return at
  return -1
}

/** So many words in a row are no coincidence. */
const MANY = 5

/** Whether a text among other words stands out from them: it is long, has a number, or a comma, a colon or an end on both sides. */
const standsOut = (text: string, start: number, words: string) =>
  words.split(" ").length >= 3 || (/\p{N}/u.test(words) && words.length >= 4) || (/(?:^|[,;:·|/()…–—])\s*$/.test(text.slice(0, start)) && /^\s*(?:$|[,;:·|/()…–—])/.test(text.slice(start + words.length)))

/**
 * How well words fit a text: `whole` for all of it or a line of it, `among` for a text among other words, and
 * `maybe` for one word out of an enumeration, which the template may have said by itself.
 */
export type Fit = "whole" | "among" | "maybe"

export interface Texts {
  /** The origins of the words around `offset` in `shown`: all that fit as well as the best. */
  readonly of: (shown: string, offset: number) => { readonly fit: Fit; readonly origins: ReadonlyArray<Origin> } | null
  /** Every path a text was read from. */
  readonly all: ReadonlyArray<Origin>
}

export const make = (origins: ReadonlyArray<Origin>): Texts => {
  const texts = origins.map((origin) => {
    const text = fold(origin.text).text
    return { origin, text, core: core(text), lines: new Set(origin.text.split("\n").map((line) => core(fold(line).text))), pieces: new Set(origin.text.split(/[\n,;|·]/).map((piece) => core(fold(piece).text))) }
  })
  type One = (typeof texts)[number]
  const whole = new Map<string, Array<Origin>>()
  // A long page has hundreds of texts, each looked for among a thousand, so a word says which can hold it at all.
  const holding = new Map<string, Array<One>>()
  const starting = new Map<string, Array<One>>()
  const add = <T>(map: Map<string, Array<T>>, key: string, one: T) => {
    const all = map.get(key)
    if (all === undefined) map.set(key, [one])
    else all.push(one)
  }
  for (const one of texts) {
    if (one.core === "") continue
    add(whole, one.core, one.origin)
    const words = one.text.match(WORDS) ?? []
    if (words[0] !== undefined) add(starting, words[0], one)
    for (const word of new Set(words)) add(holding, word, one)
  }
  /** The texts that may hold all of `words`: those with the rarest of them. */
  const mayHold = (words: string): ReadonlyArray<One> => {
    let fewest: ReadonlyArray<One> | undefined
    for (const word of words.match(WORDS) ?? []) {
      const those = holding.get(word) ?? []
      if (fewest === undefined || those.length < fewest.length) fewest = those
    }
    return fewest ?? []
  }

  const of: Texts["of"] = (shown, offset) => {
    const { text, at } = fold(shown)
    const words = core(text)
    const fits = (fit: Fit, found: ReadonlyArray<{ readonly origin: Origin }>) => (found.length === 0 ? null : { fit, origins: found.map(({ origin }) => origin) })
    if (words === "") return null
    const same = whole.get(words)
    if (same !== undefined) return { fit: "whole", origins: same }

    // A line, or a piece of one that is long enough.
    const cut = fits("whole", mayHold(words).filter((one) => one.lines.has(words) || (words.split(" ").length >= 3 && wordsAt(one.text, words) !== -1)))
    if (cut !== null) return cut

    // The whole text among words of the template or beside other texts: the one that was hit, or else the longest.
    const here = at.findIndex((position) => position >= offset)
    const caret = here === -1 ? text.length : here
    const held = [...new Set(text.match(WORDS) ?? [])].flatMap((word) => starting.get(word) ?? []).flatMap((one) => {
      if (one.core.length < 2) return []
      const start = wordsAt(text, one.core)
      if (start === -1 || !standsOut(text, start, one.core)) return []
      let hit = false
      for (let next = start; next !== -1 && !hit; next = wordsAt(text, one.core, next + 1)) hit = next <= caret && caret <= next + one.core.length
      return [{ origin: one.origin, hit, length: one.core.length }]
    })
    const near = held.some(({ hit }) => hit) ? held.filter(({ hit }) => hit) : held
    const longest = Math.max(...near.map(({ length }) => length))
    const among = fits("among", near.filter(({ length }) => length === longest))
    if (among !== null) return among

    // Part of the text among other words, such as its start before "weiterlesen".
    const parts = [...text.matchAll(/[\p{L}\p{N}]+/gu)]
    const clicked = Math.max(0, parts.findLastIndex((part) => part.index <= caret))
    for (let from = Math.max(0, clicked - MANY + 1); from <= clicked && from + MANY <= parts.length; from++) {
      const end = parts[from + MANY - 1]
      const row = text.slice(parts[from]?.index, end === undefined ? undefined : end.index + end[0].length)
      const found = fits("among", mayHold(row).filter((one) => wordsAt(one.text, row) !== -1))
      if (found !== null) return found
    }
    return fits("maybe", mayHold(words).filter((one) => one.pieces.has(words)))
  }

  return { of, all: origins }
}

/** The place in `value` that `offset` in `shown` shows: in the longest row of the same words around it. The end when they share none. */
export const placeIn = (value: string, shown: string, offset: number): number => {
  const [there, here] = [fold(value), fold(shown)]
  const found = here.at.findIndex((position) => position >= offset)
  const caret = found === -1 ? here.text.length : found
  const parts = [...here.text.matchAll(/[\p{L}\p{N}]+/gu)].map((part) => ({ from: part.index, to: part.index + part[0].length }))
  const clicked = parts.findLastIndex(({ from }) => from <= caret)
  let [first, last] = [Math.max(0, clicked), Math.max(0, clicked)]
  const at = () => wordsAt(there.text, here.text.slice(parts[first]?.from, parts[last]?.to))
  if (parts.length === 0 || at() === -1) return value.length
  for (let grown = true; grown; ) {
    grown = false
    for (const [left, right] of [[0, 1], [-1, 0]] as const) {
      if (first + left < 0 || last + right >= parts.length) continue
      ;[first, last] = [first + left, last + right]
      if (at() === -1) [first, last] = [first - left, last - right]
      else grown = true
    }
  }
  const place = at() + Math.min(caret, parts[last]?.to ?? 0) - (parts[first]?.from ?? 0)
  return there.at[Math.max(0, place)] ?? value.length
}

export * as Words from "./Words.ts"
