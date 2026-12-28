import * as Atom from "effect/reactivity/Atom"
import type { Api } from "./Api.ts"
import { Editor } from "./Editor.ts"
import { When } from "./When.ts"

// What colleagues have open on the record someone looks at.

export const besideAtom = Atom.make((get): ReadonlyArray<Api.TeamDraft> => {
  const open = get(Editor.openAtom)
  return open.kind === "editing" ? open.others : []
})

const pickedAtom = Atom.make<string | null>(null).pipe(Atom.keepAlive)

/** The colleague's draft that shows in place of the form, while there is one. */
export const shownAtom = Atom.writable(
  (get) => get(besideAtom).find((draft) => draft.id === get(pickedAtom)) ?? null,
  (ctx, id: string | null) => ctx.set(pickedAtom, id),
)

const counted = (draft: Api.TeamDraft): string => (draft.changes === 1 ? "1 Änderung" : `${draft.changes} Änderungen`)

/** Whose it is and since when, or that they are at it now. */
export const says = (draft: Api.TeamDraft): string =>
  draft.writing ? `${draft.by} schreibt gerade hier. Du kannst auch schreiben, ihr überschreibt euch nichts.` : `${draft.by} hat hier ${counted(draft)} offen${draft.at === null ? "" : `, zuletzt ${When.said(draft.at)}`}.`

export * as Drafts from "./Drafts.ts"
