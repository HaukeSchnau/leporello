import { useAtom } from "@effect/atom-react"
import * as Atom from "effect/reactivity/Atom"
import { useMemo, useState } from "react"
import type { Api } from "./Api.ts"
import { standsOn } from "./Dokumente.tsx"
import type { Editor } from "./Editor.ts"
import { WHY } from "./ImageDescription.tsx"
import { Link } from "./Link.ts"
import { Ticked, toggled } from "./Loeschen.tsx"
import { Thumb } from "./Player.tsx"
import { type Choice, isUnused, Shelf, START, type View } from "./Shelf.tsx"

/** What the person looks for among the photos, kept while they open one and come back (Narrowed.ts). */
export const viewAtom = Atom.make<View>(START).pipe(Atom.keepAlive)

/** What the person has typed and not put online yet, by file. It stays while they look at something else. */
const typedAtom = Atom.make<Readonly<Record<string, string>>>({}).pipe(Atom.keepAlive)

const UNDESCRIBED = "undescribed"
export const isUndescribed = (file: Api.MediaFile) => (file.alt ?? "") === ""

/** Every photo, newest first. Those without a description are described one after the other and go online together. */
export function Fotos({ files, controller }: { readonly files: ReadonlyArray<Api.MediaFile>; readonly controller: Editor.Controller }) {
  const [view, setView] = useAtom(viewAtom)
  const [ticked, setTicked] = useState<ReadonlySet<string>>(new Set())
  const missing = files.filter(isUndescribed).length
  const choices = useMemo(
    (): ReadonlyArray<Choice> => [
      { key: UNDESCRIBED, label: `Ohne Beschreibung (${missing.toLocaleString("de-DE")})`, takes: isUndescribed },
      { key: "unused", label: "Nicht verwendet", takes: isUnused },
    ],
    [missing],
  )
  // When every photo lacks one, the choice would narrow nothing down, so the way in stands alone.
  const describing = missing > 0 && view.only === UNDESCRIBED
  return (
    <>
      {missing > 0 && missing === files.length && (
        <button className="btn-sm" type="button" aria-pressed={describing} onClick={() => setView({ ...view, only: describing ? null : UNDESCRIBED })}>
          Fotos beschreiben
        </button>
      )}
      <Shelf files={files} view={view} onView={setView} choices={choices} search="Suchen: Titel, Beschreibung oder Seite">
        {(shown) =>
          describing ? (
            <Describing files={shown} controller={controller} />
          ) : (
            <>
              <Ticked ticked={ticked} onTicked={setTicked} controller={controller} />
              <ul className="lib-grid" aria-label="Fotos">
                {shown.map((file) => (
                  <li key={file.id} className="ph" data-ticked={ticked.has(file.id) ? "" : undefined}>
                    <label className="ph-tick">
                      <input type="checkbox" aria-label={`${Link.fileName(file)} auswählen`} checked={ticked.has(file.id)} onChange={(event) => setTicked(toggled(ticked, file.id, event.currentTarget.checked))} />
                    </label>
                    <a className="lib-item" href={`#/medien/${file.id}`}>
                      <Thumb type={file.type} src={file.thumbnail} />
                      <span className="lib-name">{Link.fileName(file)}</span>
                      <small className="lib-uses">{standsOn(file.uses ?? [])}</small>
                      {isUndescribed(file) && <small className="lib-uses ph-gap">ohne Beschreibung</small>}
                      {file.draft !== undefined && (
                        <small className="ri-draft">
                          <i className="mk-draft" aria-hidden="true" /> Entwurf
                        </small>
                      )}
                    </a>
                  </li>
                ))}
              </ul>
            </>
          )
        }
      </Shelf>
    </>
  )
}

/** The photos without a description, each with a box for it, and one button for all that were filled. */
function Describing({ files, controller }: { readonly files: ReadonlyArray<Api.MediaFile>; readonly controller: Editor.Controller }) {
  const [typed, setTyped] = useAtom(typedAtom)
  const [busy, setBusy] = useState(false)
  const ready = files.flatMap((file) => {
    const text = (typed[file.id] ?? "").trim()
    return text === "" ? [] : [{ file: file.id, field: "alt", before: file.alt, after: text }]
  })
  const publish = async () => {
    setBusy(true)
    if (await controller.files.describe(ready)) setTyped({})
    setBusy(false)
  }
  return (
    <>
      <p className="hint">{WHY} Ein Satz genügt, zum Beispiel: Drei runde Brote auf einem Holzbrett.</p>
      <ul className="ds" aria-label="Fotos ohne Beschreibung">
        {files.map((file) => (
          <li key={file.id}>
            <label className="ds-row">
              <Thumb type={file.type} src={file.thumbnail} />
              <span className="ds-t">
                <span className="lib-uses">
                  {Link.fileName(file)} · {standsOn(file.uses ?? [])}
                </span>
                <textarea
                  className="in"
                  rows={2}
                  aria-label={`Beschreibung für ${Link.fileName(file)}`}
                  placeholder="Was ist zu sehen?"
                  value={typed[file.id] ?? ""}
                  onChange={(event) => setTyped({ ...typed, [file.id]: event.currentTarget.value.replace(/[\r\n]+/g, " ") })}
                />
              </span>
            </label>
          </li>
        ))}
      </ul>
      <div className="tk-bar ds-bar">
        <button className="btn-pri" type="button" disabled={busy || ready.length === 0} onClick={() => void publish()}>
          {ready.length === 0 ? "Beschreibungen veröffentlichen" : ready.length === 1 ? "1 Beschreibung veröffentlichen" : `${ready.length} Beschreibungen veröffentlichen`}
        </button>
      </div>
    </>
  )
}
