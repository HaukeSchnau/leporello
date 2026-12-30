import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { useContext, useEffect, useMemo } from "react"
import type { Api } from "./Api.ts"
import { Dokumente } from "./Dokumente.tsx"
import { useDrop } from "./Drop.ts"
import { Editor } from "./Editor.ts"
import { Fotos } from "./Fotos.tsx"
import { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"
import { Link } from "./Link.ts"
import { WHAT_IT_DOES } from "./NewVersion.tsx"
import { Route } from "./Route.ts"
import { UploadList } from "./UploadList.tsx"
import { Uploads } from "./Uploads.ts"

// The media library in two lists: the photos, and everything a person calls a document, with sound and films.
// One file opens in the Editor like a Page (Datei.tsx).

const PLACES = {
  image: { title: "Fotos", one: "1 Foto", many: "Fotos", upload: "Fotos hochladen", kinds: ["image"] },
  pdf: { title: "Dokumente", one: "1 Dokument", many: "Dokumente", upload: "Dokumente hochladen", kinds: ["pdf", "audio", "video"] },
} as const

const NO_FILES: ReadonlyArray<Api.MediaFile> = []

/** The photos or the documents of the Site; `only` is what the address names, and without a kind it is the photos. */
export function Mediathek({ controller, only }: { readonly controller: Editor.Controller; readonly only: "image" | "pdf" | null }) {
  const registry = useContext(RegistryContext)
  const library = useAtomValue(Library.libraryAtom)
  useEffect(() => void Library.refresh(registry), [registry])
  const showing = Route.useShowing()
  const place = PLACES[only ?? "image"]
  const all = library.kind === "loaded" ? library.files : NO_FILES
  const files = useMemo(() => all.filter((file) => file.readOnly !== true && place.kinds.some((kind) => kind === Kind.of(file.type))), [all, place])

  const send = (chosen: ReadonlyArray<File>) => {
    if (chosen.length === 0) return
    controller.uploads.toLibrary(chosen, {
      place: Uploads.LIBRARY,
      done: (file, note) => {
        if (!showing.current) return registry.set(Editor.noticeAtom, Editor.IN_LIBRARY)
        // One file opens, so its title or its description comes next. Several stay in the list, which leads to each.
        if (chosen.length > 1) return
        controller.arrive(note === Uploads.KNOWN ? null : note)
        window.location.hash = `#/medien/${file.id}`
      },
    })
  }
  // One dropped on a document's own line is meant for that document.
  const over = useDrop((dropped, on) => {
    const target = files.find((file) => file.id === on?.closest("[data-file]")?.getAttribute("data-file"))
    const [first] = dropped
    if (target === undefined || first === undefined || dropped.length > 1) return send(dropped)
    controller.files.replace(first, { file: target.id, title: Link.fileName(target) })
  })

  return (
    <section className="card lib" aria-label={place.title} data-over={over ? "" : undefined}>
      <header className="card-h lib-h">
        <div>
          <h1 className="card-t">{place.title}</h1>
          {library.kind === "loaded" && <span className="card-sub">{files.length === 1 ? place.one : `${files.length.toLocaleString("de-DE")} ${place.many}`}</span>}
        </div>
        <label className="btn-sm img-up">
          <input
            type="file"
            multiple
            accept={place.kinds.map((kind) => Kind.ACCEPT[kind]).join(",")}
            onChange={(event) => {
              const chosen = [...(event.currentTarget.files ?? [])]
              event.currentTarget.value = ""
              send(chosen)
            }}
          />
          {place.upload}
        </label>
      </header>
      {place.title === "Dokumente" && (library.kind !== "loaded" || files.length > 0) && <p className="hint">{WHAT_IT_DOES}</p>}
      {library.kind === "loading" && <p className="hint">Einen Moment …</p>}
      {library.kind === "failed" && <p className="hint">Das ließ sich gerade nicht laden.</p>}
      {library.kind === "loaded" && files.length === 0 && (
        <p className="card-lead">
          Hier ist noch nichts.{place.kinds[0] === "pdf" && ` Es passen ${Kind.limits(place.kinds, library.maxBytes)}.`}
          <span className="lib-drop"> Du kannst Dateien auch hierher ziehen.</span>
        </p>
      )}
      <UploadList uploads={controller.uploads} place={Uploads.LIBRARY} />
      {files.length > 0 && (place.title === "Fotos" ? <Fotos files={files} controller={controller} /> : <Dokumente files={files} controller={controller} />)}
    </section>
  )
}
