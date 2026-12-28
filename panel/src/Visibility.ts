import type { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"

// Who sees a Page: its `$status`, in the words of the panel. Whether it is online is Online.ts.

interface Choice {
  readonly name: string
  readonly label: string
}

/** What a comparison, a list and a Proposal call each Status. */
const NAMES: ReadonlyArray<Choice> = [
  { name: "listed", label: "Alle" },
  { name: "unlisted", label: "Nur mit Link" },
  { name: "draft", label: "Nur das Team" },
]

export const QUESTION = "Wer sieht die Seite?"

/** What a person chooses from while the Page is online or on its way there. */
export const CHOICES: ReadonlyArray<Choice> = NAMES.filter((choice) => choice.name !== "draft")

/** What "Nur mit Link" means on a Page of `template`; "Alle" says itself. */
export const says = (status: unknown, template: Dump.Template | undefined): string | undefined =>
  status !== "unlisted" ? undefined : template?.search === "unlisted" ? "Sie fehlt im Menü und in Listen. Die Suche findet sie." : "Sie fehlt im Menü, in Listen und in der Suche."

export const label = (status: unknown): string => NAMES.find((choice) => choice.name === status)?.label ?? String(status)

/** What the list of Pages says beside one that not everybody finds. */
export const mark = (page: Api.PageSummary): string | undefined => (page.status === "unlisted" ? "Nur mit Link" : page.status === "draft" ? "Nicht online" : undefined)

export * as Visibility from "./Visibility.ts"
