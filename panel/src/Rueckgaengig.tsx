import { useAtomValue } from "@effect/atom-react"
import { useState } from "react"
import { AltText } from "./AltText.ts"
import { Api } from "./Api.ts"
import { Draft } from "./Draft.ts"
import { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { Language } from "./Language.ts"
import { Library } from "./Library.ts"
import { Link } from "./Link.ts"
import { Modal } from "./RichTextInput.tsx"
import { useShowWhyNot } from "./Scroll.ts"
import { Sections } from "./Sections.ts"
import { labelAt } from "./Uebersetzung.tsx"
import { choiceAt } from "./VariantAndTone.tsx"
import { Visibility } from "./Visibility.ts"

// "Rückgängig" after a Publish says on its face how much it takes back, by the count the bar showed
// before, and once pressed the Page, when it went online and which Fields changed.

type Published = Extract<Editor.Outcome, { readonly kind: "published" }>

const RECORD_KEYS: Readonly<Record<string, string>> = { $path: "Adresse", $slug: "Adresse", $file: "Fassung der Datei", focus: "Was sichtbar bleibt" }

/** A Field change in a person's words, such as "Abschnitt 1: Titelbild, Überschrift". */
export const describe = (editing: Editor.Editing, change: Draft.Sent, files: ReadonlyArray<Api.MediaFile>): string => {
  if (change.page !== undefined) {
    const file = files.find((candidate) => candidate.id === change.page)
    const name = file === undefined ? "" : ` „${Link.fileName(file)}“`
    const key = Draft.keyOf(change)
    return AltText.isKey(key) ? `Beschreibung des Bildes${name}` : AltText.isPoint(key) ? `Was vom Bild${name} sichtbar bleibt` : `Datei${name}`
  }
  const lang = change.lang === undefined ? "" : ` (${Language.name(change.lang)})`
  if (change.field === "$status") return change.after === "draft" ? "Von der Website genommen" : change.before === "draft" ? "Wieder online" : `Wer die Seite sieht: ${Visibility.label(change.after)}`
  const own = RECORD_KEYS[change.field]
  if (own !== undefined) return `${own}${lang}`
  const [stack = "", id, rest] = change.field.split("/")
  if (id === "$order") return "Reihenfolge der Abschnitte"
  if (stack in editing.draft.stacks && id !== undefined && rest === undefined) {
    const gone = change.after === null
    const section = Sections.of(gone ? editing.draft.before[stack] : editing.draft.values[stack]).find((candidate) => candidate.id === id)
    return `Abschnitt „${(section === undefined ? undefined : editing.kit[section.type]?.label) ?? "ohne Namen"}“ ${gone ? "entfernt" : "hinzugefügt"}`
  }
  return `${choiceAt(editing, change.field)?.label ?? labelAt(editing, change.field)}${lang}`
}

const time = new Intl.DateTimeFormat("de-DE", { hour: "2-digit", minute: "2-digit" })
const day = new Intl.DateTimeFormat("de-DE", { day: "numeric", month: "long" })

const when = (at: number): string => {
  const date = new Date(at)
  return `${date.toDateString() === new Date().toDateString() ? "heute" : `am ${day.format(date)}`} um ${time.format(date)} Uhr`
}

export function RevertButton(props: { readonly published: Published; readonly title: string | null; readonly controller: Editor.Controller }) {
  const [asking, setAsking] = useState(false)
  const [busy, setBusy] = useState(false)
  const showWhyNot = useShowWhyNot()
  const library = useAtomValue(Library.libraryAtom)
  const { at, draft: editing } = props.published
  const media = editing.media !== null
  const title = FieldPath.read(editing.draft.values["title"], "title")
  const name = `„${typeof title === "string" ? title : (props.title ?? editing.path)}“`
  const files = library.kind === "loaded" ? library.files : []
  const changes = Draft.changesOf(editing.draft).map((change) => describe(editing, change, files))
  const confirm = async () => {
    setBusy(true)
    await props.controller.revert()
    setBusy(false)
    setAsking(false)
    showWhyNot()
  }
  return (
    <>
      <button className="btn-sec" type="button" aria-haspopup="dialog" onClick={() => setAsking(true)}>
        {editing.created ? "Neue Seite" : changes.length === 1 ? "1 Änderung" : `${changes.length} Änderungen`} rückgängig machen
      </button>
      {asking && (
        <Modal title="Veröffentlichung zurücknehmen?" onClose={() => setAsking(false)}>
          <p className="rg-p">
            Du hast {media ? "die Datei " : editing.page === Api.SITE ? "" : "die Seite "}
            {name} {when(at)} veröffentlicht.
          </p>
          {editing.created ? (
            <p className="rg-p">Wenn du das zurücknimmst, verschwindet die neue Seite von der Website und aus der Liste der Seiten. Ihr Inhalt ist dann weg.</p>
          ) : (
            <>
              <p className="rg-p">{changes.length === 1 ? "Diese Änderung nimmst du zurück:" : `Diese ${changes.length} Änderungen nimmst du zurück:`}</p>
              <ul className="rg-list" aria-label="Was zurückgenommen wird">
                {changes.map((change, index) => (
                  <li key={index}>{change}</li>
                ))}
              </ul>
              <p className="rg-p">Danach steht auf der Website wieder, was vorher dort stand.</p>
            </>
          )}
          <div className="dlg-b">
            <button className="btn-pri" type="button" disabled={busy} onClick={() => void confirm()}>
              Ja, zurücknehmen
            </button>
            <button className="btn-sm" type="button" onClick={() => setAsking(false)}>
              Abbrechen
            </button>
          </div>
        </Modal>
      )}
    </>
  )
}
