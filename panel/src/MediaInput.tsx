import { RegistryContext, useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { useContext, useEffect, useId, useMemo, useState } from "react"
import type { Api } from "./Api.ts"
import { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { PhotoDetails } from "./ImageDescription.tsx"
import { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"
import { Player, Thumb } from "./Player.tsx"
import { Shelf, START } from "./Shelf.tsx"
import { Shown } from "./Shown.ts"
import { UploadList } from "./UploadList.tsx"
import { Uploads } from "./Uploads.ts"
import { Worded } from "./Worded.tsx"

/** How the panel names a file: by its title, else its alt text. */
const nameOf = (file: Api.MediaFile) => file.title ?? file.alt ?? `${Kind.short(file.type)} ohne Titel`

/**
 * An image or a file Field: the file it holds, a new one uploaded from this device, or one picked from
 * the library, of the kinds it takes. The browser shrinks a photo before it goes to the server.
 */
export function MediaInput({ field, path, controller }: { readonly field: Dump.OtherField; readonly path: string; readonly controller: Editor.Controller }) {
  const registry = useContext(RegistryContext)
  const id = useId()
  const [value, setValue] = useAtom(Editor.valueAtom(path))
  const problem = useAtomValue(Editor.problemAtom(path))
  const library = useAtomValue(Library.libraryAtom)
  const [picking, setPicking] = useState(false)
  const [view, setView] = useState(START)
  const place = Uploads.at(useAtomValue(Editor.recordAtom), path)
  const busy = useAtomValue(Uploads.uploadsAtom).some((upload) => upload.place === place && Uploads.isActive(upload))
  useEffect(() => Library.load(registry), [registry])
  const kinds = Dump.picks(field) ?? []
  const files = useMemo(() => (library.kind === "loaded" ? library.files.filter((file) => (Dump.picks(field) ?? []).includes(Kind.of(file.type))) : []), [library, field])
  const chosen = files.find((file) => file.id === value)
  const onlyImages = field.of === "image"

  const choose = (next: string | null) => {
    setValue(next)
    controller.settle()
    setPicking(false)
  }
  const send = (file: File) => {
    const record = registry.get(Editor.recordAtom)
    controller.uploads.toLibrary([file], {
      place,
      kinds,
      done: ({ id: next }) => {
        // Another record may have a Field at the same path, and the person may have picked another file by now.
        if (!controller.holds(record, path) || registry.get(Editor.valueAtom(path)) !== value) return registry.set(Editor.noticeAtom, Editor.IN_LIBRARY)
        choose(next)
      },
    })
  }
  const shown = chosen === undefined ? null : nameOf(chosen)
  const isMissed = useAtomValue(Editor.isMissedAtom(path))
  const alt = useAtomValue(Editor.altAtom(chosen?.id ?? ""))
  const isPhoto = chosen !== undefined && Kind.of(chosen.type) === "image"
  const isElsewhere = useAtomValue(Shown.isElsewhereAtom(chosen?.id ?? ""))
  // The server refuses a photo without a description here, and the box for it says so.
  const needsAlt = field.requireAlt === true && chosen !== undefined && alt === null
  const message = needsAlt ? undefined : problem

  return (
    <fieldset className="fld img" aria-describedby={`${id}-about`}>
      <legend className="fld-l">
        {field.label}
        {field.required === true && <span className="req"> (Pflichtfeld)</span>}
      </legend>
      <div className="img-now">
        {value === null && onlyImages && <span className="img-thumb" />}
        <span className="img-name">
          {shown ??
            (Predicate.isString(value)
              ? library.kind === "loaded"
                ? `${onlyImages ? "Dieses Foto" : "Diese Datei"} gibt es nicht mehr.`
                : "\u00a0"
              : onlyImages
                ? "Kein Foto"
                : "Keine Datei")}
          {isMissed && <small className="hint"> Fast alle anderen haben hier {onlyImages ? "ein Foto" : "eine Datei"}.</small>}
          {chosen !== undefined && !onlyImages && <small className="hint"> {Kind.measures(chosen.record.file)}</small>}
        </span>
      </div>
      {chosen?.url != null && <Player type={chosen.type} url={chosen.url} name={nameOf(chosen)} />}
      <div className="img-acts">
        <label className="btn-sm img-up" data-busy={busy ? "" : undefined}>
          <input
            type="file"
            accept={kinds.map((kind) => Kind.ACCEPT[kind]).join(",")}
            disabled={busy}
            onChange={(event) => {
              const file = event.currentTarget.files?.[0]
              event.currentTarget.value = ""
              if (file !== undefined) send(file)
            }}
          />
          {value === null ? (onlyImages ? "Foto hochladen" : "Datei hochladen") : onlyImages ? "Anderes Foto hochladen" : "Andere Datei hochladen"}
        </label>
        <button className="btn-sm" type="button" aria-expanded={picking} aria-controls={`${id}-library`} onClick={() => setPicking(!picking)}>
          {onlyImages ? "Aus den Fotos wählen" : "Aus den Dokumenten wählen"}
        </button>
        {value !== null && (
          <button className="btn-sm" type="button" onClick={() => choose(null)}>
            Entfernen
          </button>
        )}
      </div>
      <UploadList uploads={controller.uploads} place={place} />
      {picking && (
        <div className="img-shelf" id={`${id}-library`} role="radiogroup" aria-label={onlyImages ? "Fotos" : "Dokumente"}>
          {library.kind === "loading" && <span className="hint">{onlyImages ? "Die Fotos" : "Die Dokumente"} werden geladen …</span>}
          {library.kind === "loaded" && files.length === 0 && (
            <span className="hint">{onlyImages ? "Es gibt noch keine Fotos." : "Es gibt noch keine Dateien, die hierher passen."}</span>
          )}
          <Shelf files={files} view={view} onView={setView} startsWithSearch search={onlyImages ? "Foto suchen" : "Dokument suchen"}>
            {(shown) => (
              <div className={onlyImages ? "img-lib" : "img-lib img-rows"}>
                {shown.map((file) => (
                  <div className="img-row" key={file.id}>
                    <label className="img-pick">
                      <input type="radio" name={`${id}-library`} checked={file.id === value} onChange={() => choose(file.id)} />
                      <Thumb type={file.type} src={file.thumbnail} />
                      <span>
                        {nameOf(file)}
                        {!onlyImages && <small> {Kind.measures(file.record.file)}</small>}
                      </span>
                    </label>
                    {file.url !== null && <Player type={file.type} url={file.url} name={nameOf(file)} inList />}
                  </div>
                ))}
              </div>
            )}
          </Shelf>
        </div>
      )}
      {/* Below the buttons: it comes with the library, and must not push them away from under a press. While another
          photo is on its way, what someone types would describe the one that goes. */}
      {isPhoto && !picking && !busy && isElsewhere && (
        <p className="hint" role="note">
          Auf dieser Seite selbst ist das Foto nicht zu sehen{(field.crops ?? []).length > 0 && ", nur dort, wo andere Seiten sie ankündigen"}.
        </p>
      )}
      {isPhoto && !picking && !busy && <PhotoDetails key={chosen.id} file={chosen} shapes={field.crops ?? []} required={field.requireAlt === true} controller={controller} />}
      <div className="fld-about" id={`${id}-about`}>
        {message !== undefined ? (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> <Worded text={message} />
          </span>
        ) : (
          <>
            {library.kind === "failed" && <span className="hint">{onlyImages ? "Die Fotos ließen" : "Die Dateien ließen"} sich gerade nicht laden.</span>}
            {library.kind === "loaded" && !onlyImages && (
              <span className="hint">
                {field.help} {Kind.limits(kinds, library.maxBytes)}.
              </span>
            )}
          </>
        )}
      </div>
    </fieldset>
  )
}
