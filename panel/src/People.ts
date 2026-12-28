import type { Api } from "./Api.ts"

// How the panel speaks of the people who edit the Site.

/** What someone is called in a greeting: the first name, or all of it when it starts with a form of address or an initial. */
export const called = (name: string): string => {
  const [first = name] = name.trim().split(/\s+/)
  return /^(?:Frau|Herr)$|\.$/.test(first) ? name.trim() : first
}

export const initials = (name: string): string =>
  name
    .split(/\s+/)
    .map((part) => part.slice(0, 1))
    .slice(0, 2)
    .join("")
    .toUpperCase()

/** Whose work an entry of the history was, and who put it online when that was somebody else. `me` reads "du". */
export const whose = (entry: Pick<Api.HistoryEntry, "who" | "wrote" | "helped">, me?: string): string => {
  const who = entry.who.id !== null && entry.who.id === me
  if (entry.wrote === undefined) return `${who ? "Du" : entry.who.name}${entry.helped === true ? " mit Assistent" : ""}`
  return `Geschrieben von ${entry.wrote.id !== null && entry.wrote.id === me ? "dir" : entry.wrote.name}, veröffentlicht von ${who ? "dir" : entry.who.name}`
}

/** What each role may do, as an invitation offers it. */
export const may = { editor: "Inhalte bearbeiten", admin: "Inhalte bearbeiten und auch Zugänge verwalten" } as const satisfies Record<Api.AccountEntry["role"], string>

/** What that means, for whoever invites someone and has to answer for it. */
export const means = {
  editor: "Alles auf der Website ändern und veröffentlichen, auch die Einstellungen einer Seite. An Zugänge kommt die Person nicht.",
  admin: "Dazu Leute einladen und Zugänge beenden. Zum Passwort braucht die Person bei jeder Anmeldung ihr Handy oder ihr Gerät.",
} as const satisfies Record<Api.AccountEntry["role"], string>

export * as People from "./People.ts"
