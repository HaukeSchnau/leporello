import { useAtom, useAtomValue } from "@effect/atom-react"
import * as Atom from "effect/reactivity/Atom"
import { useMemo, useState } from "react"
import type { Api } from "./Api.ts"
import type { Editor } from "./Editor.ts"
import { Kind } from "./Kind.ts"
import { Link } from "./Link.ts"
import { Ticked, toggled } from "./Loeschen.tsx"
import { PageTree } from "./PageTree.ts"
import { type Choice, isUnused, Shelf, START, type View } from "./Shelf.tsx"
import { UploadList } from "./UploadList.tsx"
import { Uploads } from "./Uploads.ts"

/** What the person looks for among the documents, kept while they open one and come back. */
const viewAtom = Atom.make<View>(START).pipe(Atom.keepAlive)

const CHOICES: ReadonlyArray<Choice> = [
  ...(["pdf", "audio", "video"] as const).map((kind): Choice => ({ key: kind, label: Kind.PLURAL[kind], takes: (file) => Kind.of(file.type) === kind })),
  { key: "unused", label: "Nicht verwendet", takes: isUnused },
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
  const names = uses.slice(0, NAMED).map((use) => use.title ?? PageTree.url(use.path))
  return `Steht auf: ${names.join(", ")}${uses.length > NAMED ? ` und ${uses.length - NAMED} weiteren` : ""}`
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
    <li className="dk-row">
      <label className="dk-tick">
        <input type="checkbox" aria-label={`${name} auswählen`} checked={props.ticked} onChange={(event) => props.onTicked(event.currentTarget.checked)} />
      </label>
      <a className="dk-t" href={`#/medien/${file.id}`}>
        <b>{name}</b>
        <small>
          {Kind.of(file.type) !== "pdf" && `${Kind.short(file.type)} · `}
          {standsOn(file.uses ?? [])}
          {since}
          {file.draft !== undefined && " · Entwurf"}
        </small>
      </a>
      <NewVersion file={file.id} type={file.type} name={name} controller={controller} />
      <UploadList uploads={controller.uploads} place={Uploads.at(file.id, "$file")} />
    </li>
  )
}

/** One press and a file, and the new version is online wherever the old one stood. */
export function NewVersion(props: { readonly file: string; readonly type: string; readonly name: string; readonly controller: Editor.Controller }) {
  const place = Uploads.at(props.file, "$file")
  const busy = useAtomValue(Uploads.uploadsAtom).some((upload) => upload.place === place && Uploads.isActive(upload))
  return (
    <label className="btn-sm img-up dk-new" data-busy={busy ? "" : undefined}>
      <input
        type="file"
        aria-label={`Neue Fassung für ${props.name}`}
        accept={Kind.ACCEPT[Kind.of(props.type)]}
        disabled={busy}
        onChange={(event) => {
          const chosen = event.currentTarget.files?.[0]
          event.currentTarget.value = ""
          if (chosen !== undefined) props.controller.files.replace(chosen, props.file, place)
        }}
      />
      Neue Fassung
    </label>
  )
}
