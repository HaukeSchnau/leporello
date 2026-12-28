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

/** Several names or places as a person lists them: "Nachrichten, Termine und Fotos". */
export const listed = (names: ReadonlyArray<string>, last: "und" | "oder"): string => (names.length < 2 ? (names[0] ?? "") : `${names.slice(0, -1).join(", ")} ${last} ${names.at(-1)}`)

/** Whom to ask for a change one may not make. */
export const whom = (ask: ReadonlyArray<string>): string => listed(ask.slice(0, 3), "oder")

/** What each role may do, as an invitation offers it. `areas` are the Site's, by name. */
export const may = (role: Api.Role, areas: ReadonlyArray<string>): string =>
  ({ areas: `Nur ${areas.length === 0 ? "einzelne Bereiche" : listed(areas, "und")} bearbeiten`, editor: "Die ganze Website bearbeiten", admin: "Die ganze Website bearbeiten und auch Zugänge verwalten" })[role]

/** What that means, for whoever invites someone and has to answer for it. */
export const means = {
  areas: "Schreiben, veröffentlichen und löschen, mit Fotos und Dokumenten. Startseite, andere Seiten und Zugänge kann die Person nicht ändern.",
  editor: "Alle Seiten ändern und veröffentlichen, auch Startseite, Menü und Kontakt. An Zugänge kommt die Person nicht.",
  admin: "Dazu Leute einladen und Zugänge beenden. Zum Passwort braucht die Person bei jeder Anmeldung ihr Handy oder ihr Gerät.",
} as const satisfies Record<Api.Role, string>

export * as People from "./People.ts"
