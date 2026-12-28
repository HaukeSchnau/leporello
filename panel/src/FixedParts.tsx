import { useAtomValue } from "@effect/atom-react"
import { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { PageTree } from "./PageTree.ts"

const takesSections = (template: Dump.Template) => template.fields.some((field) => field.type === "sections")

/**
 * Where other Pages have "Abschnitt hinzufügen", one whose Template has no sections Field says why it has none, and
 * where something new goes instead. The entries of an Area are all alike, so nobody looks for the button there.
 */
export function FixedParts(props: { readonly editing: Editor.Editing; readonly dump: Dump.Shape; readonly pages: ReadonlyArray<Api.PageSummary> }) {
  const { editing, dump, pages } = props
  const lang = useAtomValue(Editor.languageAtom)
  const page = pages.find(({ id }) => id === editing.page)
  const template = dump.templates[page?.template ?? ""]
  if (page === undefined || template === undefined || template.area !== undefined || takesSections(template) || !Object.values(dump.templates).some(takesSections) || lang !== null) return null
  const under = PageTree.below(pages, page.path).length > 0 ? page.path : PageTree.parent(page.path)
  return (
    <p className="hint form-end">
      Diese Seite hat feste Teile, neue Abschnitte gehen hier nicht. Neues passt in die Felder oder auf eine <a href={`#/seiten/neu${under === null ? "" : `/${under}`}`}>neue Seite</a>.
    </p>
  )
}
