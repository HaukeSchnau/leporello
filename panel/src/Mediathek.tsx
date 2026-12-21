import { RegistryContext, useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { useContext, useEffect, useId, useState } from "react"
import type { Api } from "./Api.ts"
import { Draft } from "./Draft.ts"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { FieldEditor } from "./Formular.tsx"
import { Library } from "./Library.ts"

// The media library: every file with the Pages that use it, and one file opened in the Editor like a
// Page, so its metadata, a new version and its deletion are an editing Change set that autosave,
// Schritt zurück, Publish and Rückgängig treat as they treat a Page's.

const LANGUAGES: Readonly<Record<string, string>> = { de: "Deutsch", en: "Englisch", fr: "Französisch", nl: "Niederländisch", da: "Dänisch", pl: "Polnisch" }

const isPdf = (type: string) => type === "application/pdf"

/** How the panel names a file: by its title, else its alt text. */
const nameOf = (file: { readonly title: string | null; readonly alt: string | null; readonly type: string }) =>
  file.title ?? file.alt ?? (isPdf(file.type) ? "PDF ohne Titel" : "Bild ohne Titel")

const pagesText = (uses: ReadonlyArray<Api.UsedOn>) => uses.map((use) => use.title ?? `/${use.path}/`).join(", ")

const sizeOf = (version: Api.Version) =>
  version.width === undefined || version.height === undefined
    ? `PDF, ${Math.max(1, Math.round(version.size / 1024)).toLocaleString("de-DE")} KB`
    : `${version.width} × ${version.height} px`

type Sending = { readonly kind: "idle" } | { readonly kind: "sending" } | { readonly kind: "failed"; readonly message: string }

/** Every file in the library, with the Pages that use it and whether the editor has a draft of it. */
export function Mediathek({ controller }: { readonly controller: Editor.Controller }) {
  const registry = useContext(RegistryContext)
  const library = useAtomValue(Library.libraryAtom)
  const [sending, setSending] = useState<Sending>({ kind: "idle" })
  useEffect(() => Library.refresh(registry), [registry])

  const send = async (file: File) => {
    setSending({ kind: "sending" })
    const answer = await controller.upload(file)
    if (typeof answer === "string") return setSending({ kind: "failed", message: answer })
    setSending({ kind: "idle" })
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
            accept="image/*,application/pdf"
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
      {library.kind === "loaded" && library.files.length === 0 && <p className="card-lead">In der Mediathek ist noch nichts. Lade ein Bild oder eine PDF hoch.</p>}
      {library.kind === "loaded" && library.files.length > 0 && (
        <ul className="lib-grid" aria-label="Dateien">
          {library.files.map((file) => (
            <li key={file.id}>
              <a className="lib-item" href={`#/medien/${file.id}`}>
                {isPdf(file.type) || file.thumbnail === null ? (
                  <span className="lib-thumb lib-pdf" aria-hidden="true">
                    PDF
                  </span>
                ) : (
                  <img className="lib-thumb" src={file.thumbnail} alt="" loading="lazy" />
                )}
                <span className="lib-name">{nameOf(file)}</span>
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
                  <legend className="card-t">{LANGUAGES[lang] ?? lang}</legend>
                  {editing.fields.map((field) => (
                    <TranslationInput key={field.name} field={field} lang={lang} controller={controller} />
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
  const pdf = isPdf(media.record.file.type)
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
        <span className="card-sub">{shown === undefined ? "" : sizeOf(shown.version)}</span>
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
            {pdf || shown === undefined ? (
              <a className="btn-sm" href={shown?.url ?? media.media.url ?? "#"} target="_blank" rel="noreferrer">
                PDF öffnen
              </a>
            ) : (
              <img src={shown.url} alt="" />
            )}
            {shown !== undefined && !shown.current && <figcaption className="hint">Diese Fassung ist online, sobald du veröffentlichst.</figcaption>}
          </figure>
          <div className="img-acts">
            <label className="btn-sm img-up" data-busy={sending.kind === "sending" ? "" : undefined}>
              <input
                type="file"
                accept={pdf ? "application/pdf" : "image/*"}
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
                    {pdf ? (
                      <span className="lib-thumb lib-pdf" aria-hidden="true">
                        PDF
                      </span>
                    ) : (
                      <img src={entry.thumbnail} alt="" loading="lazy" />
                    )}
                    <span>
                      {entry.current ? "Jetzt online" : "Andere Fassung"}, {sizeOf(entry.version)}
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
              <a href={`#/seiten/${use.page}`}>{use.title ?? `/${use.path}/`}</a> <small className="hint">/{use.path}/</small>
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

/**
 * A metadata Field in a language the Site translates into. Its value is a Translation, `{value}` as
 * the panel sends it; the server gives it the `source` it is made from. Emptied, it is removed.
 */
function TranslationInput(props: { readonly field: Dump.Field; readonly lang: string; readonly controller: Editor.Controller }) {
  const id = useId()
  const key = Draft.key(props.field.name, props.lang)
  const [value, setValue] = useAtom(Editor.valueAtom(key))
  const problem = useAtomValue(Editor.problemAtom(key))
  const text = Predicate.hasProperty(value, "value") && Predicate.isString(value.value) ? value.value : ""
  const multiline = props.field.type === "text" && props.field.multiline === true
  const input = {
    id,
    className: problem === undefined ? "in" : "in bad",
    "aria-invalid": problem !== undefined,
    "aria-describedby": `${id}-about`,
    value: text,
    onBlur: props.controller.settle,
    onChange: (event: { readonly currentTarget: { readonly value: string } }) => {
      const next = event.currentTarget.value
      setValue(next === "" ? null : { value: next })
      props.controller.schedule()
    },
  }
  return (
    <div className="fld">
      <label className="fld-l" htmlFor={id}>
        {props.field.label} ({LANGUAGES[props.lang] ?? props.lang})
      </label>
      {multiline ? <textarea rows={3} {...input} /> : <input type="text" {...input} />}
      <div className="fld-about" id={`${id}-about`}>
        {problem !== undefined && (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {problem}
          </span>
        )}
      </div>
    </div>
  )
}
