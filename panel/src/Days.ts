// Days as people say them. A stored date is a local time without a zone, so it is read as UTC and never
// converted; a moment in the history has a zone and shows on the clock of the person who reads it.

const utc = (style: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat("de-DE", { ...style, timeZone: "UTC" })
const long = utc({ weekday: "short", day: "numeric", month: "long", year: "numeric" })
const short = utc({ day: "2-digit", month: "2-digit", year: "numeric" })
const month = utc({ month: "short" })
const weekday = new Intl.DateTimeFormat("de-DE", { weekday: "long" })
const local = new Intl.DateTimeFormat("de-DE", { day: "2-digit", month: "2-digit", year: "numeric" })
const clock = new Intl.DateTimeFormat("de-DE", { hour: "2-digit", minute: "2-digit" })

/** The day of a stored date at midnight UTC, or NaN for anything that is none. */
const read = (date: string): number => Date.parse(`${date.slice(0, 10)}T00:00:00Z`)

/** "11.12.2026", or "heute", "gestern" and "morgen" as `today` has it. Empty for what is no date. */
export const day = (date: string, today: string): string => {
  const at = read(date)
  if (Number.isNaN(at)) return ""
  const away = Math.round((at - read(today)) / 86_400_000)
  return away === 0 ? "heute" : away === -1 ? "gestern" : away === 1 ? "morgen" : short.format(at)
}

/** "Do., 11. Februar 2027, 14:00 bis 18:00 Uhr", or until which other day. */
export const appointment = (date: string, until: string | undefined): string => {
  const at = read(date)
  if (Number.isNaN(at)) return ""
  const [time, end] = [date.slice(11, 16), until?.slice(11, 16) ?? ""]
  const clock = (text: string) => (text === "" ? "" : `, ${text} Uhr`)
  if (until !== undefined && until.slice(0, 10) > date.slice(0, 10)) return `${long.format(at)}${clock(time)}, bis ${short.format(read(until))}${clock(end)}`
  return `${long.format(at)}${clock(end <= time ? time : time === "" ? `bis ${end}` : `${time} bis ${end}`)}`
}

/** The day and the short month of a date, as a leaf of a calendar shows them. */
export const leaf = (date: string): { readonly day: string; readonly month: string } | null => {
  const at = read(date)
  return Number.isNaN(at) ? null : { day: String(new Date(at).getUTCDate()), month: month.format(at).replace(".", "") }
}

/** How long ago something happened: "heute, 10:12", "gestern, 16:02", "Freitag, 9:40", then the date. */
export const ago = (moment: string, now: Date = new Date()): string => {
  const at = new Date(moment)
  if (Number.isNaN(at.getTime())) return ""
  const midnight = (date: Date) => new Date(date.getFullYear(), date.getMonth(), date.getDate()).getTime()
  const days = Math.round((midnight(now) - midnight(at)) / 86_400_000)
  if (days > 6) return local.format(at)
  return `${days <= 0 ? "heute" : days === 1 ? "gestern" : weekday.format(at)}, ${clock.format(at)}`
}

const MONTHS = Array.from({ length: 12 }, (_, at) => new Intl.DateTimeFormat("de-DE", { month: "long", timeZone: "UTC" }).format(Date.UTC(2026, at, 1)))

/** The month of a stored date by its name, or "" for what is no date. */
export const monthName = (date: string): string => MONTHS[Number(date.slice(5, 7)) - 1] ?? ""

export * as Days from "./Days.ts"
