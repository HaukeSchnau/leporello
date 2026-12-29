import { useAtom, useAtomValue } from "@effect/atom-react"
import * as Atom from "effect/reactivity/Atom"
import { useMemo, useState } from "react"
import type { Api } from "./Api.ts"
import type { Editor } from "./Editor.ts"
import { Kind } from "./Kind.ts"
import { Link } from "./Link.ts"
import { Ticked, toggled } from "./Loeschen.tsx"
import { PageTree } from "./PageTree.ts"
import { NewVersion } from "./NewVersion.tsx"
import { Modal } from "./RichTextInput.tsx"
import { type Choice, isUnused, Shelf, START, type View } from "./Shelf.tsx"
import { Uploads } from "./Uploads.ts"

/** What the person looks for among the documents, kept while they open one and come back (Narrowed.ts). */
export const viewAtom = Atom.make<View>(START).pipe(Atom.keepAlive)

const CHOICES: ReadonlyArray<Choice> = [
  ...(["pdf", "audio", "video"] as const).map((kind): Choice => ({ key: kind, label: Kind.PLURAL[kind], takes: (file) => Kind.of(file.type) === kind })),
  { key: "unused", label: "Auf keiner Seite", takes: isUnused },
]

const byName = new Intl.Collator("de", { numeric: true, sensitivity: "base" })

const date = new Intl.DateTimeFormat("de-DE", { day: "numeric", month: "long", year: "numeric" })

/** The day of a version, always with its year: whether a form is this year's is what people look for. */
const dayOf = (moment: string): string => {
  const at = new Date(moment)
  return at.toDateString() === new Date().toDateString() ? "heute" : date.format(at)
}

/** How many Pages a row names before it counts the rest. */
const NAMED = 4

export const standsOn = (uses: ReadonlyArray<Api.UsedOn>): string => {
  if (uses.length === 0) return "Steht auf keiner Seite"
  const names = uses.slice(0, NAMED).map(PageTree.called)
  return `Steht auf: ${names.join(", ")}${uses.length > NAMED ? ` und ${uses.length - NAMED} weiteren` : ""}`
}

const both = new Intl.ListFormat("de")

/** Asks about a document that goes to the library, or into a Field, and is likely the new version of one the website has. */
export function IsNewer({ controller }: { readonly controller: Editor.Controller }) {
  const asked = useAtomValue(Uploads.uploadsAtom).find((upload) => upload.state.kind === "asking")
  if (asked?.state.kind !== "asking") return null
  const { upload, older } = asked.state
  const uses = older.uses ?? []
  const names = uses.slice(0, NAMED).map(PageTree.called)
  return (
    <Modal key={asked.id} title={`Ist das die neue Fassung von „${Link.fileName(older)}“?`} onClose={() => controller.uploads.remove(asked.id)}>
      <p className="rg-p">
        Du hast „{upload.name}“ gewählt. Die bisherige Fassung steht auf {both.format(uses.length > NAMED ? [...names, `${uses.length - NAMED} weiteren`] : names)}.
      </p>
      <div className="dlg-b">
        <button className="btn-pri" type="button" onClick={() => controller.files.exchange(asked.id, upload, older)}>
          Ja, austauschen
        </button>
        <button className="btn-sm" type="button" onClick={() => controller.uploads.keepBoth(asked.id)}>
          Nein, beide behalten
        </button>
      </div>
    </Modal>
  )
}

/** Every document, by name: where it stands, since when, and a new version in one press. Sound and films are here too. */
export function Dokumente({ files, controller }: { readonly files: ReadonlyArray<Api.MediaFile>; readonly controller: Editor.Controller }) {
  const [view, setView] = useAtom(viewAtom)
  const [ticked, setTicked] = useState<ReadonlySet<string>>(new Set())
  const sorted = useMemo(() => files.toSorted((a, b) => byName.compare(Link.fileName(a), Link.fileName(b))), [files])
  return (
    <>
      <Shelf files={sorted} view={view} onView={setView} choices={CHOICES} search="Suchen: Titel oder Seite">
        {(shown, found) => {
          const all = found.every(({ id }) => ticked.has(id))
          return (
            <>
              {found.length > 1 && (
              <label className="dk-all">
                <input
                  type="checkbox"
                  checked={all}
                  ref={(box) => {
                    if (box !== null) box.indeterminate = !all && found.some(({ id }) => ticked.has(id))
                  }}
                  onChange={() => setTicked(new Set(all ? [...ticked].filter((id) => !found.some((file) => file.id === id)) : [...ticked, ...found.map(({ id }) => id)]))}
                />
                Alle {found.length.toLocaleString("de-DE")} auswählen
              </label>
              )}
              <Ticked ticked={ticked} onTicked={setTicked} controller={controller} />
              <ul className="dk" aria-label="Dokumente">
                {shown.map((file) => (
                  <Row key={file.id} file={file} ticked={ticked.has(file.id)} onTicked={(on) => setTicked(toggled(ticked, file.id, on))} controller={controller} />
                ))}
              </ul>
            </>
          )
        }}
      </Shelf>
    </>
  )
}

function Row(props: { readonly file: Api.MediaFile; readonly ticked: boolean; readonly onTicked: (on: boolean) => void; readonly controller: Editor.Controller }) {
  const { file, controller } = props
  const name = Link.fileName(file)
  const since = file.since == null ? "" : ` · Stand ${dayOf(file.since)}`
  return (
    <li className="dk-row" data-file={file.id}>
      <label className="dk-tick">
        <input type="checkbox" aria-label={`${name} auswählen`} checked={props.ticked} onChange={(event) => props.onTicked(event.currentTarget.checked)} />
      </label>
      <a className="dk-t" href={`#/medien/${file.id}`}>
        <b>{name}</b>
        <small>
          {Kind.of(file.type) !== "pdf" && `${Kind.short(file.type)} · `}
          {standsOn(file.uses ?? [])}
          {since}
          {file.draft !== undefined && " · Änderung noch nicht online"}
        </small>
      </a>
      <NewVersion file={file.id} type={file.type} name={name} controller={controller} />
    </li>
  )
}
