import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import { Api } from "./Api.ts"
import { Editor } from "./Editor.ts"

// Which files the open Page itself shows, read from the page beside the form. A photo may be there only for a list
// that announces the Page, and the form then says so.

/** The files the page beside the form shows, as the Site rendered it after the save `at`. */
const filesAtom = Atom.make<{ readonly page: string; readonly at: number; readonly files: ReadonlySet<string> } | null>(null).pipe(Atom.keepAlive)

/** Notes which files the rendered page shows. */
export const note = (registry: AtomRegistry.AtomRegistry, page: string, shown: Document, at: number) =>
  registry.set(filesAtom, { page, at, files: new Set(shown.body.innerHTML.match(/md_[0-9A-HJKMNP-TV-Z]{26}/g)) })

/** Whether the open Page itself shows a file of its draft nowhere. Only a render of the draft as it is now can say so. */
export const isElsewhereAtom = Atom.family((file: string) =>
  Atom.make((get) => {
    const known = get(filesAtom)
    const record = get(Editor.recordAtom)
    return file !== "" && known !== null && known.page === record && record !== Api.SITE && known.at === get(Editor.savesAtom) && get(Editor.savingAtom) === "saved" && !known.files.has(file)
  }),
)

export * as Shown from "./Shown.ts"
