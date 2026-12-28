import type { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"
import { PageTree } from "./PageTree.ts"

// Where visitors find a Page: its `$status`, and the Site's own switch for its menu, in the words of the panel.
// Whether it is online is Online.ts.

const NAMES: Readonly<Record<string, string>> = { listed: "Auf der Website", unlisted: "Nur mit Link", draft: "Nirgends" }

export const QUESTION = "Wo finden Besucher die Seite?"

/** What a comparison, a list and a Proposal call a Status. */
export const label = (status: unknown): string => NAMES[String(status)] ?? String(status)

export interface Choice {
  readonly status: "listed" | "unlisted"
  /** Whether the menu has it, where the Site has a switch for that. */
  readonly inMenu?: boolean
  readonly label: string
  /** What a visitor meets then. */
  readonly says: string
}

const NOT_IN_MENU = "Nicht im Menü"

/**
 * What a person chooses from while the Page is online or on its way there. Each says what is true on this Site. Without a
 * switch for the menu it promises nothing about that, since a layout may leave a Page out for reasons of its own.
 */
export const choices = (template: Dump.Template | undefined): ReadonlyArray<Choice> => {
  const isSearched = template?.search !== false
  // The switch is no Field of the form, so its help is where the Site says what else becomes of the Page there.
  const own = template?.fields.find(({ name }) => name === template.menuField?.field)?.help ?? ""
  const all = (first: ReadonlyArray<string>) => {
    const places = [...first, "Übersichten", ...(isSearched ? ["die Suche"] : [])]
    return places.length === 1 ? places.join("") : `${places.slice(0, -1).join(", ")} und ${places.at(-1)}`
  }
  const shown: ReadonlyArray<Choice> =
    template?.menuField === undefined
      ? [{ status: "listed", label: label("listed"), says: `${all([])} zeigen sie.` }]
      : [
          { status: "listed", inMenu: true, label: "Im Menü", says: `${all([])} zeigen sie auch.` },
          { status: "listed", inMenu: false, label: NOT_IN_MENU, says: [`${all([])} zeigen sie weiter.`, own].join(" ").trim() },
        ]
  return [...shown, { status: "unlisted", label: label("unlisted"), says: "Steht nirgends, auch nicht in der Suche. Wer den Link hat, kann sie öffnen und weitergeben." }]
}

/** What the list of Pages says beside one that not everybody finds. */
export const mark = (page: Api.PageSummary): string | undefined =>
  page.path === PageTree.MISSING ? undefined : page.status === "unlisted" ? label("unlisted") : page.status === "draft" ? "Nicht online" : page.inMenu === false ? `${NOT_IN_MENU}${cardOf(page)}` : undefined

/** What an overview shows of a Page that the menu lacks, where the Site has a switch for that. A Page at the top has no overview above it. */
const cardOf = (page: Api.PageSummary): string => (page.hasCard === undefined || PageTree.parent(page.path) === null ? "" : page.hasCard ? ", nur als Karte" : ", keine Karte")

export * as Visibility from "./Visibility.ts"
