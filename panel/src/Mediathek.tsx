import { RegistryContext, useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import * as Atom from "effect/reactivity/Atom"
import { useContext, useEffect, useId, useRef, useState } from "react"
import { Api } from "./Api.ts"
import { Editor } from "./Editor.ts"
import { FieldEditor } from "./Formular.tsx"
import { Kind } from "./Kind.ts"
import { Language } from "./Language.ts"
import { Library } from "./Library.ts"
import { PageTree } from "./PageTree.ts"
import { Player, Thumb } from "./Player.tsx"
import { Route } from "./Route.ts"
import { Shelf, START, type View } from "./Shelf.tsx"
import { TranslationInput } from "./Uebersetzung.tsx"
import { UploadList } from "./UploadList.tsx"
import { Uploads } from "./Uploads.ts"

// The media library: every file with the Pages that use it, and one file opened in the Editor like a
// Page, so its metadata, a new version and its deletion are an editing Change set that autosave,
// Schritt zurück, Publish and Rückgängig treat as they treat a Page's.

/** How the panel names a file: by its title, else its alt text. */
const nameOf = (file: { readonly title: string | null; readonly alt: string | null; readonly type: string }) =>
  file.title ?? file.alt ?? `${Kind.short(file.type)} ohne Titel`

const pagesText = (uses: ReadonlyArray<Api.UsedOn>) => uses.map((use) => use.title ?? PageTree.url(use.path)).join(", ")

/** What the person looks for in the library, kept while they open a file and come back. */
const viewAtom = Atom.make<View>(START).pipe(Atom.keepAlive)

/** Files dropped anywhere on the window go to `send`. The answer is whether some are held over it now. */
const useDrop = (send: (files: ReadonlyArray<File>) => void): boolean => {
  const [over, setOver] = useState(false)
  const latest = useRef(send)
  useEffect(() => {
    latest.current = send
  })
  useEffect(() => {
    // A picture dragged out of the panel itself counts as a file too.
    let own = false
    const holds = (event: DragEvent) => !own && event.dataTransfer?.types.includes("Files") === true
    const stop = new AbortController()
    const on = <K extends keyof WindowEventMap>(type: K, listener: (event: WindowEventMap[K]) => void) => window.addEventListener(type, listener, { signal: stop.signal })
    on("dragstart", () => void (own = true))
    on("dragend", () => void (own = false))
    on("dragover", (event) => {
      if (!holds(event)) return
      event.preventDefault()
      setOver(true)
    })
    on("dragleave", (event) => event.relatedTarget === null && setOver(false))
    on("drop", (event) => {
      if (!holds(event)) return
      event.preventDefault()
      setOver(false)
      latest.current([...(event.dataTransfer?.files ?? [])])
    })
    return () => stop.abort()
  }, [])
  return over
}

/** What the library is called while it shows one kind of file, which has an address of its own. */
const PLACES = { image: { title: "Fotos", hash: "#/fotos" }, pdf: { title: "Dokumente", hash: "#/dokumente" } } as const

/** Every file in the library, with the Pages that use it and whether the editor has a draft of it. `only` is the kind the address names. */
export function Mediathek({ controller, only }: { readonly controller: Editor.Controller; readonly only: "image" | "pdf" | null }) {
  const registry = useContext(RegistryContext)
  const library = useAtomValue(Library.libraryAtom)
  const [kept, setKept] = useAtom(viewAtom)
  const narrowed = kept.only !== "image" && kept.only !== "pdf" ? kept.only : null
  const view: View = { ...kept, only: only ?? narrowed }
  const setView = (next: View) => {
    setKept(next)
    const hash = next.only === "image" || next.only === "pdf" ? PLACES[next.only].hash : "#/medien"
    if (next.only !== view.only) window.location.hash = hash
  }
  const title = only === null ? "Fotos und Dateien" : PLACES[only].title
  useEffect(() => Library.refresh(registry), [registry])
  const showing = Route.useShowing()
  const files = library.kind === "loaded" ? library.files : NO_FILES
  const total = only === null ? files.length : files.filter((file) => Kind.of(file.type) === only).length

  const send = (chosen: ReadonlyArray<File>) => {
    if (chosen.length === 0) return
    controller.uploads.toLibrary(chosen, {
      place: Uploads.LIBRARY,
      done: (file, note) => {
        if (!showing.current) return registry.set(Editor.noticeAtom, Editor.IN_LIBRARY)
        // One file opens, so its description comes next. Several stay in the list, which leads to each.
        if (chosen.length > 1) return
        controller.arrive(note)
        window.location.hash = `#/medien/${file.id}`
      },
    })
  }
  const over = useDrop(send)

  return (
    <section className="card lib" aria-label={title} data-over={over ? "" : undefined}>
      <header className="card-h lib-h">
        <div>
          <h1 className="card-t">{title}</h1>
          {library.kind === "loaded" && <span className="card-sub">{total === 1 ? "1 Datei" : `${total.toLocaleString("de-DE")} Dateien`}</span>}
        </div>
        <label className="btn-sm img-up">
          <input
            type="file"
            multiple
            accept={Object.values(Kind.ACCEPT).join(",")}
            onChange={(event) => {
              const chosen = [...(event.currentTarget.files ?? [])]
              event.currentTarget.value = ""
              send(chosen)
            }}
          />
          Dateien hochladen
        </label>
      </header>
      {library.kind === "loading" && <p className="hint">Die Dateien werden geladen …</p>}
      {library.kind === "failed" && <p className="hint">Die Mediathek ließ sich gerade nicht laden.</p>}
      {library.kind === "loaded" && (
        <p className="card-lead">
          {files.length === 0 && "In der Mediathek ist noch nichts. "}Fotos und Dateien: {Kind.limits(Kind.ALL, library.maxBytes)}.<span className="lib-drop"> Du kannst sie auch hierher ziehen.</span>
        </p>
      )}
      <UploadList uploads={controller.uploads} />
      <Shelf files={files} view={view} onView={setView} narrows>
        {(shown) => (
          <ul className="lib-grid" aria-label="Dateien">
            {shown.map((file) => (
              <li key={file.id}>
                <a className="lib-item" href={`#/medien/${file.id}`}>
                  <Thumb type={file.type} src={file.thumbnail} />
                  <span className="lib-name">{nameOf(file)}</span>
                  {Kind.of(file.type) !== "image" && <small className="lib-uses">{Kind.measures(file.record.file)}</small>}
                  <small className="lib-uses">{(file.uses ?? []).length === 0 ? "Auf keiner Seite" : `Auf: ${pagesText(file.uses ?? [])}`}</small>
                  {file.draft !== undefined && (
                    <small className="ri-draft">
                      <i className="mk-draft" aria-hidden="true" /> Entwurf
                    </small>
                  )}
                </a>
              </li>
            ))}
          </ul>
        )}
      </Shelf>
    </section>
  )
}

const NO_FILES: ReadonlyArray<Api.MediaFile> = []

/** One file: its current version and the others kept, where it is used, deleting it, and its metadata in each language. */
export function MediaWorkspace({ editing, controller }: { readonly editing: Editor.Editing; readonly controller: Editor.Controller }) {
  const media = editing.media
  const deleting = useAtomValue(Editor.pageChangeAtom) === "delete"
  if (media === null) return null
  return (
    <div className="ws ws-media">
      <MediaFile editing={editing} media={media} controller={controller} deleting={deleting} />
      <div className="ws-card">
        <section className="card formular" aria-label="Formular">
          {deleting ? (
            <p className="hint">Mit der Datei gehen auch ihre Angaben.</p>
          ) : (
            <>
              <fieldset className="lang-set">
                <legend className="card-t">Deutsch</legend>
                {editing.fields.map((field) => (
                  <FieldEditor key={field.name} field={field} path={field.name} controller={controller} />
                ))}
              </fieldset>
              {editing.languages.map((lang) => (
                <fieldset className="lang-set" key={lang}>
                  <legend className="card-t">{Language.name(lang)}</legend>
                  {editing.fields.map((field) => (
                    <TranslationInput key={field.name} field={field} path={field.name} lang={lang} controller={controller} />
                  ))}
                </fieldset>
              ))}
            </>
          )}
        </section>
      </div>
    </div>
  )
}

function MediaFile(props: { readonly editing: Editor.Editing; readonly media: Api.MediaDetail; readonly controller: Editor.Controller; readonly deleting: boolean }) {
  const { editing, media, controller } = props
  const id = useId()
  const place = Uploads.at(media.media.id, "$file")
  const busy = useAtomValue(Uploads.uploadsAtom).some((upload) => upload.place === place && Uploads.isActive(upload))
  const [blocked, setBlocked] = useState(false)
  const drafted = editing.draft.values.$file
  const shown = media.versions.find((entry) => Predicate.hasProperty(drafted, "name") && entry.version.name === drafted.name) ?? media.versions.find((entry) => entry.current)
  const kind = Kind.of(media.record.file.type)
  const title = editing.draft.values.title
  const name = nameOf({ title: Predicate.isString(title) ? title : null, alt: media.media.alt, type: media.record.file.type })

  return (
    <section className="card media" aria-label="Datei">
      <header className="card-h">
        <h1 className="card-t">{name}</h1>
        <span className="card-sub">{shown === undefined ? "" : Kind.measures(shown.version)}</span>
      </header>
      {props.deleting ? (
        <div className="page-set">
          <p className="deleting" role="status">
            Diese Datei wird gelöscht, sobald du veröffentlichst. Danach liegt sie im Papierkorb.
          </p>
          <button className="btn-sm" type="button" onClick={controller.keepPage}>
            Datei behalten
          </button>
        </div>
      ) : (
        <>
          <figure className="media-view">
            {kind === "pdf" || shown === undefined ? (
              <a className="btn-sm" href={shown?.url ?? media.media.url ?? "#"} target="_blank" rel="noreferrer">
                PDF öffnen
              </a>
            ) : kind === "image" ? (
              <img src={shown.url} alt="" />
            ) : (
              <Player type={shown.version.type} url={shown.url} name={name} />
            )}
            {shown !== undefined && Kind.isLargeWav(shown.version) && <p className="hint">{Kind.WAV_IS_LARGE}</p>}
            {shown !== undefined && !shown.current && <figcaption className="hint">Diese Fassung ist online, sobald du veröffentlichst.</figcaption>}
          </figure>
          <div className="img-acts">
            <label className="btn-sm img-up" data-busy={busy ? "" : undefined}>
              <input
                type="file"
                accept={Kind.ACCEPT[kind]}
                disabled={busy}
                onChange={(event) => {
                  const file = event.currentTarget.files?.[0]
                  event.currentTarget.value = ""
                  if (file !== undefined) controller.replace(file, place)
                }}
              />
              Neue Fassung hochladen
            </label>
          </div>
          <UploadList uploads={controller.uploads} place={place} />
          {media.versions.length > 1 && (
            <fieldset className="media-versions">
              <legend className="fld-l">Fassungen</legend>
              <div className="img-lib" role="radiogroup" aria-label="Fassungen">
                {media.versions.map((entry) => (
                  <label className="img-pick" key={entry.version.name}>
                    <input type="radio" name={`${id}-version`} checked={entry === shown} onChange={() => controller.useVersion(entry.version)} />
                    <Thumb type={entry.version.type} src={entry.thumbnail} />
                    <span>
                      {entry.current ? "Jetzt online" : "Andere Fassung"}, {Kind.measures(entry.version)}
                    </span>
                  </label>
                ))}
              </div>
            </fieldset>
          )}
        </>
      )}
      <h2 className="fld-l media-h">Verwendet auf</h2>
      {media.uses.length === 0 ? (
        <p className="hint">Keine Seite verwendet diese Datei.</p>
      ) : (
        <ul className="media-uses" aria-label="Verwendet auf">
          {media.uses.map((use) => (
            <li key={use.page}>
              <a href={`#/seiten/${use.page}`}>{use.title ?? PageTree.url(use.path)}</a> {use.page !== Api.SITE && <small className="hint">{PageTree.url(use.path)}</small>}
            </li>
          ))}
        </ul>
      )}
      {!props.deleting && (
        <div className="page-del">
          <button className="btn-sm" type="button" onClick={() => (media.uses.length > 0 ? setBlocked(true) : controller.deleteMedia())}>
            Datei löschen
          </button>
          {blocked && (
            <p className="problem" role="alert">
              <span className="problem-mk" aria-hidden="true">!</span> Diese Datei wird noch verwendet auf: {pagesText(media.uses)}. Nimm sie dort zuerst heraus, dann kannst du sie
              löschen.
            </p>
          )}
        </div>
      )}
    </section>
  )
}
