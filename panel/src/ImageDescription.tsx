import { useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { useId } from "react"
import { AltText } from "./AltText.ts"
import type { Api } from "./Api.ts"
import { Editor } from "./Editor.ts"

/**
 * What an image shows, in words, right under it where the Field requires alt text. It is part of the
 * Page's draft while the draft brings the image onto the Page. After that the library changes it,
 * because a Page's Change set never holds media changes alone.
 */
export function ImageDescription(props: { readonly file: Api.MediaFile; readonly controller: Editor.Controller }) {
  const { file, controller } = props
  const id = useId()
  const [value, setValue] = useAtom(Editor.altAtom(file.id))
  const editable = useAtomValue(Editor.bringsAtom(file.id))
  const refused = useAtomValue(Editor.problemAtom(AltText.key(file.id)))
  const record = useAtomValue(Editor.recordAtom)
  const text = Predicate.isString(value) ? value : ""
  const others = (file.uses ?? []).filter((use) => use.page !== record).map((use) => `„${use.title ?? use.path}“`)

  if (!editable)
    return text === "" ? (
      <p className="problem alt-t" role="alert">
        <span className="problem-mk" aria-hidden="true">!</span> Zu diesem Bild fehlt eine Beschreibung. <a href={`#/medien/${file.id}`}>Jetzt beschreiben</a>
      </p>
    ) : (
      <p className="hint alt-t">
        Beschreibung: „{text}“ <a href={`#/medien/${file.id}`}>Ändern</a>
      </p>
    )

  const problem = text === "" ? "Bitte beschreib das Bild kurz. Erst dann lässt es sich speichern und veröffentlichen." : refused
  return (
    <div className="fld alt">
      <label className="fld-l" htmlFor={id}>
        Was ist auf dem Bild zu sehen?<span className="req"> (Pflichtfeld)</span>
      </label>
      <textarea
        id={id}
        className={problem === undefined ? "in" : "in bad"}
        rows={2}
        aria-invalid={problem !== undefined}
        aria-describedby={`${id}-about`}
        value={text}
        onChange={(event) => {
          // Alt text is one line; the box only wraps it.
          const next = event.currentTarget.value.replace(/[\r\n]+/g, " ")
          setValue(next === "" ? null : next)
          controller.schedule()
        }}
        onBlur={controller.settle}
      />
      <div className="fld-about alt-about" id={`${id}-about`}>
        {problem !== undefined && (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {problem}
          </span>
        )}
        <span className="hint">Für Menschen, die das Bild nicht sehen können: Sie bekommen den Satz vorgelesen. Zum Beispiel: Drei runde Brote auf einem Holzbrett.</span>
        {others.length > 0 && (
          <span className="hint">
            Dieses Bild ist auch auf {others.length === 1 ? "der Seite" : "den Seiten"} {others.join(", ")}. Dort ändert sich die Beschreibung mit.
          </span>
        )}
      </div>
    </div>
  )
}
