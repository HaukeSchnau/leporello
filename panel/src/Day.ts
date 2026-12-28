// A day as people write it. A browser's own box makes 12 February of "1.2.2027", drops "11.2." without a word and takes
// no paste.

export interface Read {
  /** As it is stored: 2027-02-11. */
  readonly day: string
  /** A time that stood behind it, as in "11.2.2027, 14 Uhr". */
  readonly time?: string
  /** Whether its year has all four digits. With two of them it may still be on the way to more. */
  readonly isWhole: boolean
}

const MONTHS = ["jan", "feb", "mär", "apr", "mai", "jun", "jul", "aug", "sep", "okt", "nov", "dez"]
const monthOf = (name: string): number => MONTHS.indexOf(name.replace(/^(?:mae|mrz)/, "mär").slice(0, 3)) + 1

const WEEKDAY = /^(?:mo|di|mi|do|fr|sa|so)[a-z]*\.?,?\s+/
const WAYS: ReadonlyArray<{ readonly form: RegExp; readonly parts: (match: ReadonlyArray<string | undefined>) => readonly [day: string | undefined, month: string | number | undefined, year: string | undefined] }> = [
  { form: /^(\d{4})-(\d\d)-(\d\d)(?:t|(?!\d))(.*)$/, parts: ([, year, month, day]) => [day, month, year] },
  // A phone's keypad for numbers has a comma and no point.
  { form: /^(\d{1,2})[.,/\s-]+(\d{1,2})[.,/\s-]+(\d{4}|\d\d)(?!\d)(.*)$/, parts: ([, day, month, year]) => [day, month, year] },
  { form: /^(\d{1,2})[.\s]*([a-zä]{3,})[.\s]*(\d{4}|\d\d)(?!\d)(.*)$/, parts: ([, day, month, year]) => [day, monthOf(month ?? ""), year] },
  { form: /^(\d\d)(\d\d)(\d{4}|\d\d)(?!\d)(.*)$/, parts: ([, day, month, year]) => [day, month, year] },
]

/** The time someone wrote as "14", "14:30", "14.30", "1430" or "14 Uhr", or undefined for what is none. */
export const readTime = (text: string): string | undefined => {
  const match = /^(\d{1,2})(?:\s*(?:[:.,h]|uhr)?\s*(\d{2}))?\s*(?:uhr|h)?$/i.exec(text.trim())
  return match === null || Number(match[1]) > 23 || Number(match[2] ?? 0) > 59 ? undefined : `${match[1]?.padStart(2, "0")}:${match[2] ?? "00"}`
}

/** The day someone wrote as "11.2.2027", "11.02.27", "110227", "Do, 11. Februar 2027" or 2027-02-11, or undefined for what is none. */
export const read = (text: string): Read | undefined => {
  const said = text.trim().toLowerCase().replace(WEEKDAY, "")
  for (const { form, parts } of WAYS) {
    const match = form.exec(said)
    if (match === null) continue
    const [day, month, year] = parts(match)
    const after = (match.at(-1) ?? "").replace(/^[\s,]*(?:um\s)?/, "")
    const time = after === "" ? undefined : readTime(after)
    if (after !== "" && time === undefined) return undefined
    const [d, m, y] = [Number(day), Number(month), Number(year) + (year?.length === 2 ? 2000 : 0)]
    const date = new Date(Date.UTC(y, m - 1, d))
    if (y < 1000 || date.getUTCMonth() !== m - 1 || date.getUTCDate() !== d) return undefined
    return { day: date.toISOString().slice(0, 10), isWhole: year?.length === 4, ...(time === undefined ? {} : { time }) }
  }
  return undefined
}

/** A stored day as people read it, 11.02.2027, and anything else as it is. */
export const shown = (day: string): string => day.replace(/^(\d{4})-(\d\d)-(\d\d)$/, "$3.$2.$1")

/** The day `by` days after a stored one. */
export const after = (day: string, by: number): string => new Date(Date.parse(`${day}T00:00:00Z`) + by * 86_400_000).toISOString().slice(0, 10)

export * as Day from "./Day.ts"
