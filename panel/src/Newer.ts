import type { Api } from "./Api.ts"
import { Kind } from "./Kind.ts"

// Whether a document someone is about to add is the new version of one the website has. Only its name tells before it
// is sent, and that is what people keep from one year to the next: "Anmeldung_Verein_2027.pdf" is "Anmeldung Verein".

/** Words that name a version or join others, and say nothing about which document it is. */
const NOISE = new Set(
  "neu neue neuer neues alt alte final fassung version kopie copy stand aktuell aktuelle entwurf korrigiert scan jahrgang jahrgange jg klasse klassen schuljahr sj der die das den dem des ein eine und oder fur zu zur zum von vom im in an am auf aus mit bei the of for and".split(" "),
)

/** The same letters for "Bücher", "Buecher" and "Bucher", which is what devices and people make of it. */
const folded = (text: string) => text.normalize("NFD").replace(/\p{M}/gu, "").toLowerCase().replaceAll("ß", "ss").replace(/([aou])e/g, "$1")

interface Named {
  readonly words: ReadonlyArray<string>
  /** Numbers that are no year, date or version: a form for year 5 is not the one for year 6. */
  readonly numbers: string
}

const named = (name: string): Named => {
  const text = name
    .normalize("NFC")
    .replace(/(\p{Ll})(\p{Lu})/gu, "$1 $2")
    // A date, a year alone or with the next one, and a version.
    .replace(/(?<!\d)(?:\d{1,2}\.\d{1,2}\.(?:\d{4}|\d{2})?|\d{6,8}|(?:19|20)\d\d(?:\s*[-–/_.]\s*(?:(?:19|20)\d\d|\d\d(?!\d)))*)(?!\d)/g, " ")
    .replace(/(?<!\d)(\d\d)\s*[-–/]\s*(\d\d)(?!\d)/g, (both, one: string, next: string) => (Number(one) >= 20 && Number(next) === Number(one) + 1 ? " " : both))
    .replace(/(?<![\p{L}\d])v\.?\s?\d+(?:\.\d+)*|\(\d+\)/giu, " ")
  const words = (text.match(/\p{L}[\p{L}\p{M}]+/gu) ?? []).map(folded).filter((word) => !NOISE.has(word))
  const numbers = (text.match(/\d+/g) ?? []).map(Number)
  return { words: [...new Set(words)], numbers: [...new Set(numbers)].toSorted((a, b) => a - b).join(" ") }
}

/** How much two words are the same: "anmeldung" and "anmeldeformular" begin alike, "verein" is part of "sportverein". */
const alike = (a: string, b: string): number => {
  if (a === b) return 1
  const [short, long] = a.length < b.length ? [a, b] : [b, a]
  if (short.length < 5) return 0
  if (long.includes(short)) return 0.6
  let same = 0
  while (same < short.length && short[same] === long[same]) same++
  return same >= 5 && same >= short.length * 0.6 ? 0.6 : 0
}

const best = (word: string, among: ReadonlyArray<string>) => Math.max(0, ...among.map((other) => alike(word, other)))

/** From here on two names are alike, and one more like it than the next by this much is the one. */
const ALIKE = 0.66
const AHEAD = 0.05

/** The one document on the website that a file of this name is most likely the new version of, or null when none or several may be. */
export const olderOf = (upload: { readonly name: string; readonly type: string }, files: ReadonlyArray<Api.MediaFile>): Api.MediaFile | null => {
  const kind = Kind.of(upload.type)
  if (kind === "image") return null
  const it = named(upload.name.replace(/\.\w{2,4}$/, ""))
  const all = files.filter((file) => Kind.of(file.type) !== "image").map((file) => ({ file, ...named(file.title ?? "") }))
  // A word that few documents have says more than one that is in every other title.
  const weights = new Map<string, number>()
  const weight = (word: string) => {
    const known = weights.get(word) ?? 1 + Math.log(all.length / Math.max(1, all.filter(({ words }) => best(word, words) > 0).length))
    weights.set(word, known)
    return known
  }
  const covered = (words: ReadonlyArray<string>, by: ReadonlyArray<string>) => {
    const whole = words.reduce((sum, word) => sum + weight(word), 0)
    return whole === 0 ? 0 : words.reduce((sum, word) => sum + weight(word) * best(word, by), 0) / whole
  }
  const [first, second] = all
    .filter(({ file, numbers }) => file.readOnly !== true && (file.uses ?? []).length > 0 && Kind.of(file.type) === kind && (numbers === it.numbers || numbers === "" || it.numbers === ""))
    .map(({ file, words, numbers }) => {
      const [here, there] = [covered(it.words, words), covered(words, it.words)]
      // People leave words and numbers out of a file's name sooner than they add any.
      return { file, score: (0.7 * here + 0.3 * there) * (numbers === it.numbers ? 1 : it.numbers === "" ? 0.85 : 0.7) }
    })
    .toSorted((a, b) => b.score - a.score)
  return first !== undefined && first.score >= ALIKE && first.score - (second?.score ?? 0) >= AHEAD ? first.file : null
}

export * as Newer from "./Newer.ts"
