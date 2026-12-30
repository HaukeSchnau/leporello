import { useId, useRef, useState } from "react"
import type { Editor } from "./Editor.ts"
import { Press } from "./Press.tsx"
import { Sections } from "./Sections.ts"
import { Abschnitt, type Context, Wert } from "./Wert.tsx"

/** What the person typed last in Fields the website has no more, or has as another kind, so that nothing vanishes without a word: they copy what they still need. */
export function GoneFields(props: { readonly gone: ReadonlyArray<Editor.Gone>; readonly controller: Editor.Controller; readonly context: Context }) {
  const id = useId()
  if (props.gone.length === 0) return null
  const [one] = props.gone.length === 1 ? props.gone : []
  // A photo that somebody else's Page has too by now, rather than a Field that an update took away.
  const isOnFiles = props.gone.every((entry) => entry.path.startsWith("md_"))
  return (
    <section className="card conflicts" aria-labelledby={id}>
      <h2 className="cf-h" id={id}>
        {isOnFiles ? "Was du zu einem Foto geschrieben hast, geht nicht mit online" : one === undefined ? `${props.gone.length} Felder gibt es so nicht mehr` : `Das Feld „${one.label}“ gibt es so nicht mehr`}
      </h2>
      <p className="cf-p">
        {isOnFiles
          ? "Das Foto steht inzwischen auch auf einer Seite, die du nicht bearbeitest, und seine Beschreibung gilt überall, wo es steht. Beim Foto steht, wer sie ändern kann. Kopier deinen Text und gib ihn weiter, wenn er noch gebraucht wird."
          : "Du hattest hier etwas geschrieben, das noch nicht online war. Inzwischen wurde die Website umgebaut. Brauchst du den Text noch, kopier ihn dir und setz ihn an anderer Stelle ein."}
      </p>
      {props.gone.map((entry) => (
        <Entry key={`${entry.key} ${entry.path}`} entry={entry} context={props.context} />
      ))}
      <div className="cf-acts">
        <Press className="btn-sec" onPress={() => props.controller.dropGone()}>
          Brauche ich nicht mehr
        </Press>
      </div>
    </section>
  )
}

function Entry({ entry, context }: { readonly entry: Editor.Gone; readonly context: Context }) {
  const shown = useRef<HTMLDivElement>(null)
  const [copied, setCopied] = useState(false)
  const sections = Sections.of(Array.isArray(entry.value) ? entry.value : [entry.value])
  const copy = async () => {
    await navigator.clipboard.writeText(shown.current?.innerText ?? "")
    setCopied(true)
  }
  return (
    <div className="cf-row" role="group" aria-label={entry.label}>
      <div className="cf-l">{entry.label}</div>
      <div className="gone-v" ref={shown}>
        {sections.length > 0 ? sections.map((section) => <Abschnitt key={section.id} section={section} context={context} />) : <Wert field={undefined} value={entry.value} context={context} />}
      </div>
      <button className="btn-sm" type="button" onClick={() => void copy()}>
        {copied ? "Text kopiert" : "Text kopieren"}
      </button>
    </div>
  )
}
