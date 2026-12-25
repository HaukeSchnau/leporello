import { RegistryContext, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { useContext, useEffect, useId, useState } from "react"
import { Api } from "./Api.ts"
import { Editor } from "./Editor.ts"
import { FieldEditor } from "./Formular.tsx"
import { Kind } from "./Kind.ts"
import { Language } from "./Language.ts"
import { Library } from "./Library.ts"
import { PageTree } from "./PageTree.ts"
import { Player, Thumb } from "./Player.tsx"
import { Route } from "./Route.ts"
import { TranslationInput } from "./Uebersetzung.tsx"

// The media library: every file with the Pages that use it, and one file opened in the Editor like a
// Page, so its metadata, a new version and its deletion are an editing Change set that autosave,
// Schritt zurück, Publish and Rückgängig treat as they treat a Page's.

/** How the panel names a file: by its title, else its alt text. */
const nameOf = (file: { readonly title: string | null; readonly alt: string | null; readonly type: string }) =>
  file.title ?? file.alt ?? `${Kind.short(file.type)} ohne Titel`

const pagesText = (uses: ReadonlyArray<Api.UsedOn>) => uses.map((use) => use.title ?? PageTree.url(use.path)).join(", ")

type Sending = { readonly kind: "idle" } | { readonly kind: "sending" } | { readonly kind: "failed"; readonly message: string }

/** Every file in the library, with the Pages that use it and whether the editor has a draft of it. */
export function Mediathek({ controller }: { readonly controller: Editor.Controller }) {
  const registry = useContext(RegistryContext)
  const library = useAtomValue(Library.libraryAtom)
  const [sending, setSending] = useState<Sending>({ kind: "idle" })
  useEffect(() => Library.refresh(registry), [registry])
  const showing = Route.useShowing()
  const [filter, setFilter] = useState<Kind.Kind | null>(null)
  const files = library.kind === "loaded" ? library.files : []
  const kinds = Kind.ALL.filter((kind) => files.some((file) => Kind.of(file.type) === kind))
  const shown = filter === null || !kinds.includes(filter) ? files : files.filter((file) => Kind.of(file.type) === filter)

  const send = async (file: File) => {
    setSending({ kind: "sending" })
    const answer = await controller.upload(file)
    if (typeof answer === "string") return setSending({ kind: "failed", message: answer })
    setSending({ kind: "idle" })
    if (!showing.current) return registry.set(Editor.noticeAtom, Editor.IN_LIBRARY)
    controller.arrive(answer.text === false ? Editor.PDF_UNREAD : null)
    window.location.hash = `#/medien/${answer.media.id}`
  }

  return (
    <section className="card lib" aria-label="Mediathek">
      <header className="card-h lib-h">
        <div>
          <h1 className="card-t">Mediathek</h1>
          {library.kind === "loaded" && <span className="card-sub">{library.files.length === 1 ? "1 Datei" : `${library.files.length} Dateien`}</span>}
        </div>
        <label className="btn-sm img-up" data-busy={sending.kind === "sending" ? "" : undefined}>
          <input
            type="file"
            accept={Object.values(Kind.ACCEPT).join(",")}
            disabled={sending.kind === "sending"}
            onChange={(event) => {
              const file = event.currentTarget.files?.[0]
              event.currentTarget.value = ""
              if (file !== undefined) void send(file)
            }}
          />
          Datei hochladen
        </label>
      </header>
      {sending.kind === "sending" && (
        <p className="hint" role="status">
          Die Datei wird hochgeladen …
        </p>
      )}
      {sending.kind === "failed" && (
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {sending.message}
        </p>
      )}
      {library.kind === "loading" && <p className="hint">Die Dateien werden geladen …</p>}
      {library.kind === "failed" && <p className="hint">Die Mediathek ließ sich gerade nicht laden.</p>}
      {library.kind === "loaded" && (
        <p className="card-lead">
          {files.length === 0 && "In der Mediathek ist noch nichts. "}Fotos und Dateien: {Kind.limits(Kind.ALL, library.maxBytes)}.
        </p>
      )}
      {kinds.length > 1 && (
        <div className="lib-kinds" role="group" aria-label="Zeigen">
          {[null, ...kinds].map((kind) => (
            <button className="btn-sm" type="button" key={kind} aria-pressed={kind === filter} onClick={() => setFilter(kind)}>
              {kind === null ? "Alle" : Kind.PLURAL[kind]}
            </button>
          ))}
        </div>
      )}
      {shown.length > 0 && (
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
    </section>
  )
}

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
  const [sending, setSending] = useState<Sending>({ kind: "idle" })
  const [blocked, setBlocked] = useState(false)
  const drafted = editing.draft.values.$file
  const shown = media.versions.find((entry) => Predicate.hasProperty(drafted, "name") && entry.version.name === drafted.name) ?? media.versions.find((entry) => entry.current)
  const kind = Kind.of(media.record.file.type)
  const title = editing.draft.values.title
  const name = nameOf({ title: Predicate.isString(title) ? title : null, alt: media.media.alt, type: media.record.file.type })

  const replace = async (file: File) => {
    setSending({ kind: "sending" })
    const message = await controller.replace(file)
    setSending(message === null ? { kind: "idle" } : { kind: "failed", message })
  }

  return (
    <section className="card media" aria-label="Datei">
      <header className="card-h">
        <h1 className="card-t">{name}</h1>
        <span className="card-sub">{shown === undefined ? "" : Kind.measures(shown.version)}</span>
      </header>
      {props.deleting ? (
        <div className="page-set">
          <p className="deleting" role="status">
            Diese Datei wird gelöscht, sobald du veröffentlichst.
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
            <label className="btn-sm img-up" data-busy={sending.kind === "sending" ? "" : undefined}>
              <input
                type="file"
                accept={Kind.ACCEPT[kind]}
                disabled={sending.kind === "sending"}
                onChange={(event) => {
                  const file = event.currentTarget.files?.[0]
                  event.currentTarget.value = ""
                  if (file !== undefined) void replace(file)
                }}
              />
              Neue Fassung hochladen
            </label>
          </div>
          {sending.kind === "sending" && (
            <p className="hint" role="status">
              Die neue Fassung wird hochgeladen …
            </p>
          )}
          {sending.kind === "failed" && (
            <p className="problem" role="alert">
              <span className="problem-mk" aria-hidden="true">!</span> {sending.message}
            </p>
          )}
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
