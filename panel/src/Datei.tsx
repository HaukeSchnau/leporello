import { useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { useState } from "react"
import { Api } from "./Api.ts"
import { NewVersion } from "./Dokumente.tsx"
import { Editor } from "./Editor.ts"
import { FieldEditor } from "./Formular.tsx"
import { WHY } from "./ImageDescription.tsx"
import { Kind } from "./Kind.ts"
import { Language } from "./Language.ts"
import { Link } from "./Link.ts"
import { Deletion } from "./Loeschen.tsx"
import { PageTree } from "./PageTree.ts"
import { PhotoPoint } from "./PhotoPoint.tsx"
import { Player, Thumb } from "./Player.tsx"
import { TranslationInput } from "./Uebersetzung.tsx"
import { UploadList } from "./UploadList.tsx"
import { Uploads } from "./Uploads.ts"
import { When } from "./When.ts"

/** One file, opened in the Editor like a Page: what it says about itself is a draft, and a new version is online at once. */
export function MediaWorkspace({ editing, controller }: { readonly editing: Editor.Editing; readonly controller: Editor.Controller }) {
  const media = editing.media
  const deleting = useAtomValue(Editor.pageChangeAtom) === "delete"
  if (media === null) return null
  // What a photo shows matters more than what it is called.
  const fields = Kind.of(media.record.file.type) === "image" ? editing.fields.toSorted((a, b) => Number(b.name === "alt") - Number(a.name === "alt")) : editing.fields
  return (
    <div className="ws ws-media">
      <FileCard editing={editing} media={media} controller={controller} deleting={deleting} />
      <div className="ws-card">
        <section className="card formular" aria-label="Formular">
          {deleting ? (
            <p className="hint">Mit der Datei gehen auch ihre Angaben.</p>
          ) : (
            <>
              <fieldset className="lang-set">
                {editing.languages.length > 0 && <legend className="card-t">Deutsch</legend>}
                {fields.map((field) => (
                  <FieldEditor key={field.name} field={field.name === "alt" ? { ...field, help: WHY } : field} path={field.name} controller={controller} />
                ))}
              </fieldset>
              {editing.languages.map((lang) => (
                <fieldset className="lang-set" key={lang}>
                  <legend className="card-t">{Language.name(lang)}</legend>
                  {fields.map((field) => (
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

function FileCard(props: { readonly editing: Editor.Editing; readonly media: Api.MediaDetail; readonly controller: Editor.Controller; readonly deleting: boolean }) {
  const { editing, media, controller } = props
  const [asking, setAsking] = useState(false)
  const drafted = editing.draft.values["$file"]
  // A draft from before new versions went online at once may still hold one.
  const shown = media.versions.find((entry) => Predicate.hasProperty(drafted, "name") && entry.version.name === drafted.name) ?? media.versions.find((entry) => entry.current)
  const type = media.record.file.type
  const kind = Kind.of(type)
  const title = editing.draft.values["title"]
  const name = Link.fileName({ ...media.media, title: Predicate.isString(title) ? title : null })
  const earlier = media.versions.filter((entry) => entry !== shown)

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
          <div className="media-view">
            {kind === "image" ? (
              <Point file={media.media} shapes={media.shapes} controller={controller} />
            ) : kind === "pdf" || shown === undefined ? null : (
              <Player type={shown.version.type} url={shown.url} name={name} />
            )}
            {shown !== undefined && Kind.isLargeWav(shown.version) && <p className="hint">{Kind.WAV_IS_LARGE}</p>}
            {shown !== undefined && !shown.current && <p className="hint">Diese Fassung ist online, sobald du veröffentlichst.</p>}
          </div>
          {shown !== undefined && shown.at !== null && <p className="hint">Online seit {since(shown)}</p>}
          <div className="img-acts">
            <NewVersion file={media.media.id} type={type} name={name} controller={controller} />
            {kind === "pdf" && (
              <a className="btn-sm" href={shown?.url ?? media.media.url ?? "#"} target="_blank" rel="noreferrer">
                PDF öffnen
              </a>
            )}
          </div>
          <UploadList uploads={controller.uploads} place={Uploads.at(media.media.id, "$file")} />
        </>
      )}
      <h2 className="fld-l media-h">Steht auf</h2>
      {media.uses.length === 0 ? (
        <p className="hint">Auf keiner Seite.</p>
      ) : (
        <ul className="media-uses" aria-label="Steht auf">
          {media.uses.map((use) => (
            <li key={use.page}>
              <a href={`#/seiten/${use.page}`}>{use.title ?? PageTree.url(use.path)}</a> {use.page !== Api.SITE && <small className="hint">{PageTree.url(use.path)}</small>}
            </li>
          ))}
        </ul>
      )}
      {!props.deleting && earlier.length > 0 && (
        <>
          <h2 className="fld-l media-h">Frühere Fassungen</h2>
          <ul className="fv" aria-label="Frühere Fassungen">
            {earlier.map((entry) => (
              <li key={entry.version.name}>
                {kind === "image" && <Thumb type={entry.version.type} src={entry.thumbnail} />}
                <span className="fv-t">
                  {entry.at === null ? "Von Anfang an dabei" : since(entry)}
                  <small className="hint">{Kind.measures(entry.version)}</small>
                </span>
                <a className="chipbtn" href={entry.url} target="_blank" rel="noreferrer">
                  Ansehen
                </a>
                <button className="chipbtn" type="button" onClick={() => void controller.files.bringBack(media.media.id, entry.version)}>
                  Zurückholen
                </button>
              </li>
            ))}
          </ul>
        </>
      )}
      {!props.deleting && (
        <div className="page-del">
          <button className="btn-sm" type="button" onClick={() => setAsking(true)}>
            {kind === "image" ? "Foto löschen" : kind === "pdf" ? "Dokument löschen" : "Datei löschen"}
          </button>
        </div>
      )}
      {asking && (
        <Deletion
          files={[media.media.id]}
          controller={controller}
          onClose={() => setAsking(false)}
          onDone={() => {
            window.location.hash = kind === "image" ? "#/fotos" : "#/dokumente"
          }}
        />
      )}
    </section>
  )
}

const since = ({ at, who }: Api.MediaDetail["versions"][number]) => `${at === null ? "" : When.said(at)}${who === null || who.id === null ? "" : `, ${who.name}`}`

function Point({ file, shapes, controller }: { readonly file: Api.MediaFile; readonly shapes: ReadonlyArray<string>; readonly controller: Editor.Controller }) {
  const [point, setPoint] = useAtom(Editor.valueAtom("focus"))
  return (
    <PhotoPoint
      file={file}
      shapes={shapes}
      value={point}
      onChange={(next) => {
        setPoint(next)
        controller.settle()
      }}
    />
  )
}
