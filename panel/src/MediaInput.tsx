import { RegistryContext, useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { useContext, useEffect, useId, useMemo, useRef, useState } from "react"
import type { Api } from "./Api.ts"
import { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { FileWindow } from "./FileWindow.tsx"
import { PhotoDetails } from "./ImageDescription.tsx"
import { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"
import { Player, Thumb } from "./Player.tsx"
import { Shown } from "./Shown.ts"
import { UploadList } from "./UploadList.tsx"
import { Uploads } from "./Uploads.ts"
import { Worded } from "./Worded.tsx"

/** How many of the Page's own photos are offered for its large one. */
const OWN = 6
const NONE: ReadonlyArray<string> = []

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
  const pick = useRef<HTMLButtonElement>(null)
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
  }
  const close = () => {
    setPicking(false)
    // Once the window is gone, since it keeps the focus to itself.
    requestAnimationFrame(() => pick.current?.focus({ preventScroll: true }))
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
  const other = onlyImages ? "Anderes Foto hochladen" : "Andere Datei hochladen"
  const message = needsAlt ? undefined : problem
  // The large photo of a report is mostly one that stands in it already. An entry of a list brings its own.
  const others = useAtomValue(Editor.otherPhotosAtom(path))
  // They stay once one is chosen, and don't come when one is taken out, so that no button moves.
  const record = useAtomValue(Editor.recordAtom)
  const [started, setStarted] = useState({ record, empty: value === null })
  if (started.record !== record) setStarted({ record, empty: value === null })
  const own = !onlyImages || !started.empty || path.includes("/") || others === "" ? NONE : others.split(" ").filter((id) => library.kind !== "loaded" || files.some((file) => file.id === id)).slice(0, OWN)

  return (
    <fieldset className="fld img" aria-describedby={`${id}-about`}>
      <legend className="fld-l">
        {field.label}
        {field.required === true && <span className="req"> (Pflichtfeld)</span>}
      </legend>
      <div className="img-now" data-kind={onlyImages ? "photo" : "file"}>
        <span className="img-name">
          {shown ??
            (Predicate.isString(value)
              ? library.kind === "loaded"
                ? `${onlyImages ? "Dieses Foto" : "Diese Datei"} gibt es nicht mehr.`
                : "\u00a0"
              : onlyImages
                ? "Kein Foto"
                : "Keine Datei")}
          {chosen !== undefined && !onlyImages && <small className="hint"> {Kind.measures(chosen.record.file)}</small>}
        </span>
      </div>
      {own.length > 0 && (
        <div className="img-own" role="group" aria-label="Von dieser Seite">
          <span className="hint">Von dieser Seite nehmen:</span>
          {own.map((id) => {
            const file = files.find((candidate) => candidate.id === id)
            return (
              <button
                key={id}
                type="button"
                aria-label={file === undefined ? "Foto von dieser Seite" : nameOf(file)}
                disabled={file === undefined || busy}
                aria-pressed={id === value}
                onClick={() => choose(id)}
              >
                {file !== undefined && <Thumb type={file.type} src={file.thumbnail} />}
              </button>
            )
          })}
        </div>
      )}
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
          <span className="wide" data-other={other}>
            {value === null ? (onlyImages ? "Foto hochladen" : "Datei hochladen") : other}
          </span>
        </label>
        <button ref={pick} className="btn-sm" type="button" aria-haspopup="dialog" onClick={() => setPicking(true)}>
          {onlyImages ? "Aus den Fotos wählen" : "Aus den Dokumenten wählen"}
        </button>
        {/* One that must be there is exchanged, and goes with what it belongs to. */}
        {value !== null && field.required !== true && (
          <button className="btn-sm" type="button" onClick={() => choose(null)}>
            Entfernen
          </button>
        )}
      </div>
      {chosen?.url != null && <Player type={chosen.type} url={chosen.url} name={nameOf(chosen)} />}
      <UploadList uploads={controller.uploads} place={place} />
      {picking && (
        <FileWindow
          photos={onlyImages}
          files={files}
          note={
            library.kind === "loading"
              ? `${onlyImages ? "Die Fotos" : "Die Dokumente"} werden geladen …`
              : library.kind === "loaded" && files.length === 0
                ? onlyImages
                  ? "Es gibt noch keine Fotos."
                  : "Es gibt noch keine Dateien, die hierher passen."
                : undefined
          }
          onClose={close}
        >
          {(shown) => (
            <div className={onlyImages ? "img-lib" : "img-lib img-rows"} role="radiogroup" aria-label={onlyImages ? "Fotos" : "Dokumente"}>
              {shown.map((file) => (
                <div className="img-row" key={file.id}>
                  <label className="img-pick">
                    <input
                      type="radio"
                      name={`${id}-library`}
                      checked={file.id === value}
                      onChange={() => {
                        choose(file.id)
                        close()
                      }}
                    />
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
        </FileWindow>
      )}
      {/* While another photo is on its way, what someone types would describe the one that goes. */}
      {isPhoto && !busy && <PhotoDetails key={chosen.id} file={chosen} path={path} isDescribed={field.describedBy !== undefined} shapes={field.crops ?? []} required={field.requireAlt === true} controller={controller} />}
      <div className="fld-about" id={`${id}-about`}>
        {message !== undefined ? (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> <Worded text={message} />
          </span>
        ) : (
          <>
            {isMissed && <span className="hint">Fast alle anderen haben hier {onlyImages ? "ein Foto" : "eine Datei"}.</span>}
            {/* Last of all, since it comes when the page beside the form has caught up. */}
            {isPhoto && !busy && isElsewhere && (
              <span className="hint" role="note">
                Auf dieser Seite selbst ist das Foto nicht zu sehen{(field.crops ?? []).length > 0 && ", nur dort, wo andere Seiten sie ankündigen"}.
              </span>
            )}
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
