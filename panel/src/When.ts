// A moment as a person says it: "heute, 10:12", "gestern, 9:05", "3. Mai, 14:30", and with its year when that is another one.

const time = new Intl.DateTimeFormat("de-DE", { hour: "numeric", minute: "2-digit" })
const day = new Intl.DateTimeFormat("de-DE", { day: "numeric", month: "long" })
const dayAndYear = new Intl.DateTimeFormat("de-DE", { day: "numeric", month: "long", year: "numeric" })

const midnight = (date: Date) => new Date(date.getFullYear(), date.getMonth(), date.getDate()).getTime()

/** @param iso a time in UTC, as the server gives it */
export const said = (iso: string, now: Date = new Date()): string => {
  const at = new Date(iso)
  // Rounded, since a day on which the clocks change is an hour longer or shorter.
  const days = Math.round((midnight(now) - midnight(at)) / 86_400_000)
  const on = days === 0 ? "heute" : days === 1 ? "gestern" : at.getFullYear() === now.getFullYear() ? day.format(at) : dayAndYear.format(at)
  return `${on}, ${time.format(at)}`
}

export * as When from "./When.ts"
