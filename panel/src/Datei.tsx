import { useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { useState } from "react"
import { Api } from "./Api.ts"
import { useDrop } from "./Drop.ts"
import { Editor } from "./Editor.ts"
import { FieldEditor } from "./Formular.tsx"
import { WHY } from "./ImageDescription.tsx"
import { Kind } from "./Kind.ts"
import { Language } from "./Language.ts"
import { Link } from "./Link.ts"
import { Deletion } from "./Loeschen.tsx"
import { NewVersion, WHAT_IT_DOES } from "./NewVersion.tsx"
import { OneTab } from "./OneTab.ts"
import { PageTree } from "./PageTree.ts"
import { PdfPage } from "./PdfPage.tsx"
import { PhotoPoint } from "./PhotoPoint.tsx"
import { Player, Thumb } from "./Player.tsx"
import { Press } from "./Press.tsx"
import { TranslationInput } from "./Uebersetzung.tsx"
import { UploadList } from "./UploadList.tsx"
import { Uploads } from "./Uploads.ts"
import { useWebsiteUrl } from "./Website.tsx"
import { When } from "./When.ts"

/** One file, opened in the Editor like a Page: what it says about itself and a new version of it are the person's draft. */
export function MediaWorkspace({ editing, pages, controller }: { readonly editing: Editor.Editing; readonly pages: ReadonlyArray<Api.PageSummary>; readonly controller: Editor.Controller }) {
  const media = editing.media
  const deleting = useAtomValue(Editor.pageChangeAtom) === "delete"
  const exchanging = useAtomValue(Uploads.exchangingAtom(editing.page))
  if (media === null) return null
  // What a photo shows matters more than what it is called.
  const fields = Kind.of(media.record.file.type) === "image" ? editing.fields.toSorted((a, b) => Number(b.name === "alt") - Number(a.name === "alt")) : editing.fields
  return (
    <div className="ws ws-media">
      <FileCard editing={editing} media={media} pages={pages} controller={controller} deleting={deleting} />
      <div className="ws-card">
        {/* The server writes the draft once it has the new version, so nobody else does meanwhile. */}
        <section className="card formular" aria-label="Formular" inert={exchanging}>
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

function FileCard(props: { readonly editing: Editor.Editing; readonly media: Api.MediaDetail; readonly pages: ReadonlyArray<Api.PageSummary>; readonly controller: Editor.Controller; readonly deleting: boolean }) {
  const { editing, media, controller } = props
  const [asking, setAsking] = useState(false)
  const file = media.media.id
  const type = media.record.file.type
  const kind = Kind.of(type)
  const isUnused = media.uses.length === 0
  const title = editing.draft.values["title"]
  const name = Link.fileName({ ...media.media, title: Predicate.isString(title) ? title : null })
  const current = media.versions.find((entry) => entry.current)
  const drafted = editing.draft.values["$file"]
  // A step back in the draft may have taken the exchange out of it again.
  const next = media.next !== null && Predicate.hasProperty(drafted, "name") && drafted.name === media.next.version.name ? media.next : null
  const earlier = media.versions.filter((entry) => entry !== current && entry.version.name !== next?.version.name)
  const exchanged = { file, title: name }
  const arriving = useAtomValue(Uploads.exchangingAtom(file))
  const [before] = earlier
  // The day a version went is always known, and the day it came is not when the file was there before the history.
  const onlineUntil = (entry: (typeof media.versions)[number]) => {
    const end = media.versions[media.versions.indexOf(entry) - 1]?.at ?? null
    return end === null ? "Älteste Fassung" : `Online bis ${When.said(end)}`
  }
  useDrop(([chosen]) => chosen !== undefined && !props.deleting && controller.files.replace(chosen, exchanged))

  return (
    <section className="card media" aria-label="Datei">
      <header className="card-h">
        <h1 className="card-t">{name}</h1>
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
          {next === null && !arriving ? (
            current !== undefined && (
              <div className="media-view">
                {kind === "image" ? <Point file={media.media} shapes={media.shapes} controller={controller} /> : <Look version={current} name={name} />}
                <About version={current} />
                {/* The address answers all the same, and nobody who looks for it on the website finds it. */}
                {(current.at !== null || !isUnused) && <p className="hint">{isUnused ? `Hochgeladen ${since(current)}` : current.at === null ? "Online" : `Online seit ${since(current)}`}</p>}
                {before !== undefined && media.media.url !== null && (
                  <p className="hint">
                    Wer noch einen alten Link hat, bekommt jetzt auch diese Fassung.{" "}
                    <a href={oldUrl(file, before.version)} target={OneTab.WEBSITE}>
                      Alten Link öffnen
                    </a>
                  </p>
                )}
              </div>
            )
          ) : (
            <div className="nv">
              {current !== undefined && (
                <figure aria-label="Jetzt online">
                  <figcaption>Jetzt online</figcaption>
                  <div>
                    <Look version={current} name={`${name}, jetzt online`} />
                    <About version={current} />
                    {current.at !== null && <p className="hint">Seit {since(current)}</p>}
                  </div>
                </figure>
              )}
              <figure aria-label="Neue Fassung" data-next="" aria-busy={arriving}>
                <figcaption>{arriving || next === null ? "Neue Fassung, wird hochgeladen …" : "Neue Fassung, noch nicht online"}</figcaption>
                {!arriving && next !== null && <div>
                  {kind === "image" ? (
                    <Point file={{ ...media.media, url: next.url, thumbnail: next.thumbnail }} shapes={media.shapes} controller={controller} />
                  ) : (
                    <Look version={next} name={`${name}, neue Fassung`} />
                  )}
                  <About version={next} />
                </div>}
              </figure>
            </div>
          )}
          <div className="img-acts">
            <NewVersion file={file} type={type} name={name} label={next === null ? "Neue Fassung" : "Andere Datei nehmen"} controller={controller} />
            {kind === "pdf" && next === null && (
              <a className="btn-sm" href={current?.url ?? media.media.url ?? "#"} target="_blank" rel="noreferrer">
                PDF öffnen
              </a>
            )}
          </div>
          {!isUnused && next === null && !arriving && kind !== "image" && <p className="hint">{WHAT_IT_DOES}</p>}
          <UploadList uploads={controller.uploads} place={Uploads.at(file, "$file")} />
        </>
      )}
      <h2 className="fld-l media-h">{next === null || isUnused ? "Steht auf" : "Wird mit „Veröffentlichen“ ausgetauscht auf"}</h2>
      {isUnused ? (
        <p className="hint">Auf keiner Seite. Wer die Adresse der Datei kennt, kann sie trotzdem öffnen.</p>
      ) : (
        <ul className="media-uses" aria-label="Steht auf">
          {media.uses.map((use) => (
            <Use key={use.page} use={use} page={props.pages.find((page) => page.id === use.page)} controller={controller} />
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
                  {entry.called ?? onlineUntil(entry)}
                  <small className="hint">
                    {Kind.measures(entry.version)}
                    {entry.called !== null && `, ${onlineUntil(entry)}`}
                  </small>
                </span>
                <a className="chipbtn" href={entry.url} target="_blank" rel="noreferrer">
                  Ansehen
                </a>
                <Press className="chipbtn" onPress={() => controller.files.bringBack(exchanged, entry.version)}>
                  Zurückholen
                </Press>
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
      {asking && <Deletion files={[file]} controller={controller} next={kind === "image" ? "#/fotos" : "#/dokumente"} onClose={() => setAsking(false)} />}
    </section>
  )
}

/** A Page the file stands on: the way to where visitors see it, what is written beside it there, and the way to change that. */
function Use({ use, page, controller }: { readonly use: Api.FileUse; readonly page: Api.PageSummary | undefined; readonly controller: Editor.Controller }) {
  const url = useWebsiteUrl(page)
  const name = PageTree.called(use)
  const edit = (field: string | null) => controller.openAt(use.page, field, null, null)
  return (
    <li>
      <span className="use-h">
        {url === undefined ? <b>{name}</b> : (
          <a href={url} target={OneTab.WEBSITE} title="Auf der Website ansehen">
            {name}
          </a>
        )}
        {use.says.length === 0 && (
          <button className="chipbtn" type="button" aria-label={`„${name}“ bearbeiten`} onClick={() => edit(null)}>
            Bearbeiten
          </button>
        )}
      </span>
      {use.says.map(({ field, text }) => (
        <span className="use-t" key={`${field} ${text}`}>
          <small>Dort steht: „{text}“</small>
          <button className="chipbtn" type="button" aria-label={`Text auf „${name}“ ändern`} onClick={() => edit(field)}>
            Ändern
          </button>
        </span>
      ))}
    </li>
  )
}

/** A version as one sees it at once: a photo, the first page of a PDF, which opens the whole, or a player. */
function Look({ version, name }: { readonly version: Api.NextVersion; readonly name: string }) {
  switch (Kind.of(version.version.type)) {
    case "image":
      return <img className="nv-photo" src={version.thumbnail} alt={name} />
    case "pdf":
      return (
        <a className="pdf-a" href={version.url} target="_blank" rel="noreferrer" aria-label={`${name} öffnen`}>
          <PdfPage url={version.url} />
        </a>
      )
    default:
      return <Player type={version.version.type} url={version.url} name={name} />
  }
}

/** What a version was called and how large it is. */
function About({ version }: { readonly version: Api.NextVersion }) {
  return (
    <>
      <p className="nv-about">
        {version.called !== null && <b>{version.called}</b>} <span>{Kind.measures(version.version)}</span>
      </p>
      {Kind.isLargeWav(version.version) && <p className="hint">{Kind.WAV_IS_LARGE}</p>}
    </>
  )
}

/** The address a version had while it was online. The server leads from there to the one online now (src/Http/Front.php). */
const oldUrl = (file: string, { name }: Api.Version) => (name.endsWith(".pdf") ? `/media/${file}/${name.slice(0, 16)}/Dokument.pdf` : `/media/${file}/${name}`)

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
