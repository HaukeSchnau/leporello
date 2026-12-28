import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import { Api } from "./Api.ts"
import { Editor } from "./Editor.ts"

// Which files of the draft the open Page itself doesn't show, read from the page beside the form. A photo may be
// there only for a list that announces the Page, and the form then says so.

interface Hidden {
  readonly page: string
  readonly files: ReadonlySet<string>
}

const hiddenAtom = Atom.make<Hidden | null>(null).pipe(Atom.keepAlive)

const filesIn = (text: string): ReadonlySet<string> => new Set(text.match(/md_[0-9A-HJKMNP-TV-Z]{26}/g))

/**
 * Notes which files of the draft the page rendered after the save `at` shows nowhere. Only a render of the draft as it is now
 * can say so. While a save and its render are on their way the last answer stays, so that the form doesn't jump under
 * the pointer with each of them.
 */
export const note = (registry: AtomRegistry.AtomRegistry, page: string, shown: Document, at: number) => {
  const open = registry.get(Editor.openAtom)
  if (open.kind !== "editing" || open.page !== page || at !== registry.get(Editor.savesAtom) || registry.get(Editor.savingAtom) !== "saved") return
  const there = filesIn(shown.body.innerHTML)
  registry.set(hiddenAtom, { page, files: new Set([...filesIn(JSON.stringify(open.draft.values))].filter((file) => !there.has(file))) })
}

/** Whether the open Page itself shows a file of its draft nowhere. */
export const isElsewhereAtom = Atom.family((file: string) =>
  Atom.make((get) => {
    const hidden = get(hiddenAtom)
    const record = get(Editor.recordAtom)
    return hidden !== null && hidden.page === record && record !== Api.SITE && hidden.files.has(file)
  }),
)

export * as Shown from "./Shown.ts"
