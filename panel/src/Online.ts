import type { Api } from "./Api.ts"

// Whether visitors see the open record now, and what the one button does to that: the states of docs/spec.md,
// "What is online". Nothing else in the panel puts them in words.

export interface Facts {
  /** The live Status, or null for a Page that is not live yet. A media file and the Site Fields are always `listed`. */
  readonly live: string | null
  /** The Status the draft leaves the Page with. */
  readonly wants: unknown
  /** How many changes wait, without the Status of a Page that is offline: that one says what it comes back as. */
  readonly waiting: number
  /** Whether the draft deletes the record. */
  readonly deletes: boolean
  /** Whether a colleague published something the draft changes too. */
  readonly moved: boolean
  /** Whether a change of the record waits for its time. */
  readonly scheduled: boolean
  /** Whether it is a file that stands on no Page, so that no visitor comes upon it. */
  readonly unused: boolean
}

/** What the button does: "Veröffentlichen" always means that visitors see this now. */
export type Act = "publish" | "offline" | "delete"

export interface Stand {
  /** The marks of the lists (Row.tsx), so that one state looks the same everywhere. */
  readonly mark: "online" | "offline" | "draft" | "edit" | "conf"
  readonly says: string
  readonly act: Act
  /** Whether the button has something to do. */
  readonly ready: boolean
}

const isOffline = (live: string | null) => live === null || live === "draft"

/** "Online" beside "Gespeichert" left open which of the two visitors see. */
export const STILL_THE_OLD = "Online ist noch die bisherige Fassung"

export const of = (facts: Facts): Stand => {
  const { live, waiting } = facts
  const act: Act = facts.deletes ? "delete" : !isOffline(live) && facts.wants === "draft" ? "offline" : "publish"
  const now = facts.unused ? "Auf keiner Seite" : live === null ? "Entwurf, noch nicht online" : live === "draft" ? "Nicht online" : "Online"
  const changed = waiting > 0 || act !== "publish"
  const says = ((): string => {
    if (act === "delete") return `${now}, soll gelöscht werden`
    if (act === "offline") return `${now}, soll von der Website`
    if (waiting === 0 || isOffline(live) || facts.moved || facts.unused) return now
    return STILL_THE_OLD
  })()
  const besides = facts.moved && changed ? ", inzwischen online geändert" : facts.scheduled && !changed && live !== null ? ". Eine Änderung ist geplant" : ""
  return {
    mark: facts.moved && changed ? "conf" : live === null ? "draft" : changed ? "edit" : isOffline(live) || facts.unused ? "offline" : "online",
    says: `${says}${besides}`,
    act,
    ready: changed || isOffline(live),
  }
}

export const LABELS: Readonly<Record<Act, string>> = { publish: "Veröffentlichen", offline: "Von der Website nehmen", delete: "Seite löschen" }

/** The Status a Publish leaves the Page with: whatever the draft holds, visitors see the Page afterwards. */
export const published = (live: string | null, wants: unknown, cameFrom: string | null): unknown => (isOffline(live) && wants === "draft" ? (cameFrom ?? "listed") : wants)

/** What becomes of the Pages below one that goes offline: nothing, since each is online or not for itself. */
export const ofChildren = (children: ReadonlyArray<Api.PageSummary>): string | undefined => {
  const online = children.filter((page) => page.created !== true && page.status !== "draft").length
  if (online === 0) return undefined
  return online === 1 ? "Die Seite darunter bleibt online." : `Die ${online} Seiten darunter bleiben online.`
}

export * as Online from "./Online.ts"
