import type { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"

// Who sees a Page: its `$status`, in the words of the panel.

interface Choice {
  readonly name: string
  readonly label: string
  /** What visitors see. */
  readonly says: string
}

export const CHOICES: ReadonlyArray<Choice> = [
  { name: "listed", label: "Öffentlich", says: "Die Website kann die Seite im Menü, in Listen und in der Suche zeigen." },
  { name: "unlisted", label: "Nur über Links", says: "Die Seite ist online, fehlt aber im Menü, in Listen und in der Suche: Besucher brauchen einen Link oder die Adresse." },
  { name: "draft", label: "Nicht öffentlich", says: "Besucher sehen die Seite nicht, und ihre Adresse antwortet mit „Seite nicht gefunden“." },
]

/** What visitors see of a Page of `template` with this `$status`. */
export const says = (status: unknown, template: Dump.Template | undefined): string | undefined =>
  status === "unlisted" && template?.search === "unlisted"
    ? "Die Seite ist online und die Suche findet sie, sie fehlt aber im Menü und in Listen."
    : CHOICES.find((choice) => choice.name === status)?.says

export const label = (status: unknown): string => CHOICES.find((choice) => choice.name === status)?.label ?? String(status)

/** What becomes of the Pages below one that goes offline: nothing, since each has a visibility of its own. */
export const ofChildren = (children: ReadonlyArray<Api.PageSummary>): string | undefined => {
  const online = children.filter((page) => page.created !== true && page.status !== "draft").length
  if (online === 0) return undefined
  return online === 1 ? "Die Seite darunter bleibt online. Soll sie auch weg, stell es dort ein." : `Die ${online} Seiten darunter bleiben online. Sollen sie auch weg, stell es bei jeder einzeln ein.`
}

export * as Visibility from "./Visibility.ts"
