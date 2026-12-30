import { useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { useId, useRef } from "react"
import { AltText } from "./AltText.ts"
import type { Api } from "./Api.ts"
import { Editor } from "./Editor.ts"
import { Panel } from "./Panel.ts"
import { People } from "./People.ts"
import { PhotoPoint } from "./PhotoPoint.tsx"
import { useFocus } from "./Uebersetzung.tsx"

/** Why a photo has a description, wherever one is asked for. */
export const WHY = "Für alle, die das Foto nicht sehen können."

export const EXAMPLE = "Drei Kinder kneten Teig"

/**
 * What belongs to a photo wherever it stands, right where the person meets it on a Page: what of it stays visible,
 * and what it shows, in words. Both are part of the Page's draft and go online with it.
 */
export function PhotoDetails(props: { readonly file: Api.MediaFile; /** Of the image Field that holds it. */ readonly path: string; /** Whether a Field beside it says what it shows. */ readonly isDescribed: boolean; readonly shapes: ReadonlyArray<string>; readonly required: boolean; readonly controller: Editor.Controller }) {
  const { file, controller } = props
  const [point, setPoint] = useAtom(Editor.pointAtom(file.id))
  if (file.readOnly === true)
    return (
      <>
        <PhotoPoint file={file} shapes={[]} value={point} onChange={() => {}} />
        <Settled file={file} required={props.required} />
      </>
    )
  return (
    <>
      <PhotoPoint
        file={file}
        shapes={props.shapes}
        value={point}
        onChange={(next) => {
          setPoint(next)
          controller.schedule()
        }}
      />
      {!props.isDescribed && <Description {...props} />}
    </>
  )
}

/** The description of a photo that stands on Pages of others too, so it is theirs to change. */
function Settled({ file, required }: { readonly file: Api.MediaFile; readonly required: boolean }) {
  const auth = useAtomValue(Panel.authAtom)
  // Whose role changed while they are logged in hears no names before the next login.
  const whom = People.whom((auth.kind === "in" ? auth.session.ask : undefined) ?? ["jemand, der die ganze Website bearbeitet"])
  return (
    <div className="fld alt">
      <span className="fld-l">Beschreibung</span>
      <span>{file.alt ?? "Fehlt noch"}</span>
      <div className="fld-about alt-about">
        {required && file.alt === null ? (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> Dieses Foto braucht hier eine Beschreibung. Es steht auch auf anderen Seiten, deshalb kann sie nur {whom} schreiben. Oder nimm ein anderes Foto.
          </span>
        ) : (
          <span className="hint">Das Foto steht auch auf anderen Seiten. Die Beschreibung ändern kann {whom}.</span>
        )}
      </div>
    </div>
  )
}

/** The description below a photo in a grid, which says itself that it is missing. */
export function Caption(props: { readonly file: Api.MediaFile; readonly path: string; readonly controller: Editor.Controller }) {
  return props.file.readOnly === true ? <Settled file={props.file} required={false} /> : <OwnCaption {...props} />
}

function OwnCaption({ file, path, controller }: { readonly file: Api.MediaFile; readonly path: string; readonly controller: Editor.Controller }) {
  const id = useId()
  const box = useRef<HTMLDivElement>(null)
  useFocus(AltText.at(path), box)
  const [value, setValue] = useAtom(Editor.altAtom(file.id))
  const refused = useAtomValue(Editor.problemAtom(AltText.key(file.id)))
  const text = Predicate.isString(value) ? value : ""
  const others = useOthers(file)
  return (
    <div className="cap" ref={box}>
      <label className="fld-l" htmlFor={id}>
        {text === "" ? "Beschreibung fehlt" : "Beschreibung"}
      </label>
      <span className="grow" data-text={text}>
        <textarea
          id={id}
          className={refused === undefined ? "in" : "in bad"}
          rows={1}
          enterKeyHint="next"
          aria-invalid={refused !== undefined}
          aria-describedby={`${id}-about`}
          value={text}
          onChange={(event) => {
            const next = event.currentTarget.value.replace(/[\r\n]+/g, " ")
            setValue(next === "" ? null : next)
            controller.schedule()
          }}
          onBlur={controller.settle}
        />
      </span>
      <div className="fld-about alt-about" id={`${id}-about`}>
        {refused !== undefined && (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {refused}
          </span>
        )}
        {others.length > 0 && <span className="hint">Gilt auch auf: {others.join(", ")}.</span>}
      </div>
    </div>
  )
}

/** The other Pages a photo stands on, which show the same description. */
const useOthers = (file: Api.MediaFile) => {
  const record = useAtomValue(Editor.recordAtom)
  return (file.uses ?? []).filter((use) => use.page !== record).map((use) => `„${use.title ?? use.path}“`)
}

function Description(props: { readonly file: Api.MediaFile; readonly path: string; readonly required: boolean; readonly controller: Editor.Controller }) {
  const { file, controller } = props
  const id = useId()
  const box = useRef<HTMLDivElement>(null)
  useFocus(AltText.at(props.path), box)
  const [value, setValue] = useAtom(Editor.altAtom(file.id))
  const refused = useAtomValue(Editor.problemAtom(AltText.key(file.id)))
  const text = Predicate.isString(value) ? value : ""
  const others = useOthers(file)
  const problem = props.required && text === "" ? "Bitte beschreib das Foto kurz. Erst dann lässt es sich speichern und veröffentlichen." : refused
  return (
    <div className="fld alt" ref={box}>
      <label className="fld-l" htmlFor={id}>
        Beschreibung{props.required && <span className="req"> (Pflichtfeld)</span>}
      </label>
      <span className="grow" data-text={text} data-lines="">
        <textarea
          id={id}
          className={problem === undefined ? "in" : "in bad"}
          rows={1}
          placeholder={`Zum Beispiel: ${EXAMPLE}`}
          aria-invalid={problem !== undefined}
          aria-describedby={`${id}-about`}
          value={text}
          onChange={(event) => {
            // A description is one line; the box only wraps it.
            const next = event.currentTarget.value.replace(/[\r\n]+/g, " ")
            setValue(next === "" ? null : next)
            controller.schedule()
          }}
          onBlur={controller.settle}
        />
      </span>
      <div className="fld-about alt-about" id={`${id}-about`}>
        {problem !== undefined && (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {problem}
          </span>
        )}
        <span className="hint">{WHY}</span>
        {others.length > 0 && <span className="hint">Gilt auch auf: {others.join(", ")}.</span>}
      </div>
    </div>
  )
}
