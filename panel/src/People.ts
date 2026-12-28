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

/** What each role may do, as an invitation offers it. */
export const may = { editor: "Inhalte bearbeiten", admin: "Inhalte bearbeiten und auch Zugänge verwalten" } as const satisfies Record<Api.AccountEntry["role"], string>

export * as People from "./People.ts"
