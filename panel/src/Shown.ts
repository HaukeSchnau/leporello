import * as Option from "effect/Option"
import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import { Api } from "./Api.ts"
import { Editor } from "./Editor.ts"

// Which files of the draft the open Page itself doesn't show, read from the page beside the form. A photo may be
// there only for a list that announces the Page, and the form then says so.

interface Files {
  readonly page: string
  readonly files: ReadonlySet<string>
}

/** The files the page beside the form shows, as the Site rendered it after the save `at`. */
const shownAtom = Atom.make<(Files & { readonly at: number }) | null>(null).pipe(Atom.keepAlive)

const filesIn = (text: string): ReadonlySet<string> => new Set(text.match(/md_[0-9A-HJKMNP-TV-Z]{26}/g))

/** Notes which files the rendered page shows. It may be there before the record it belongs to. */
export const note = (registry: AtomRegistry.AtomRegistry, page: string, shown: Document, at: number) => registry.set(shownAtom, { page, at, files: filesIn(shown.body.innerHTML) })

/**
 * The files of the draft that the page shows nowhere. Only a render of the draft as it is now can say so, which the
 * server has to hold in full: a photo just chosen is on no page yet, and nothing is said of it until its own render.
 * While a save and its render are on their way the last answer stays, so that the form doesn't jump under the pointer with each of them.
 */
const hiddenAtom = Atom.make<Files | null>((get) => {
  const shown = get(shownAtom)
  const open = get(Editor.openAtom)
  if (shown === null || open.kind !== "editing" || open.page !== shown.page || shown.at !== get(Editor.savesAtom) || get(Editor.statusAtom) !== "saved") return Option.getOrNull(get.self<Files | null>())
  return { page: shown.page, files: new Set([...filesIn(JSON.stringify(open.draft.values))].filter((file) => !shown.files.has(file))) }
}).pipe(Atom.keepAlive)

/** Whether the open Page itself shows a file of its draft nowhere. */
export const isElsewhereAtom = Atom.family((file: string) =>
  Atom.make((get) => {
    const hidden = get(hiddenAtom)
    const record = get(Editor.recordAtom)
    return hidden !== null && hidden.page === record && record !== Api.SITE && hidden.files.has(file)
  }),
)

export * as Shown from "./Shown.ts"
