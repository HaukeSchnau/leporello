import { RegistryContext } from "@effect/atom-react"
import { type ReactNode, useContext, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { Draft } from "./Draft.ts"
import type { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { Lines } from "./Kollegen.tsx"
import { Panel } from "./Panel.ts"
import { Press } from "./Press.tsx"
import { Modal } from "./RichTextInput.tsx"
import { useShowWhyNot } from "./Scroll.ts"
import { When } from "./When.ts"

// "Letzte Änderung zurücknehmen", right after a Publish, and "Diese Änderung zurücknehmen" at each entry of the history:
// it acts online at once, so it never looks like a step back in the draft. "Veröffentlichung zurücknehmen" read as if the
// whole Page went offline.

type Published = Extract<Editor.Outcome, { readonly kind: "published" }>

/** What the last Publish put online, one change or several, so that nobody takes three for the third. */
const nameOf = ({ draft }: Published) => (Draft.count(draft.draft) === 1 ? "Letzte Änderung zurücknehmen" : "Letzte Änderungen zurücknehmen")

/**
 * The question before a Publish is undone, or something undone goes online again. It says what is other on the website
 * afterwards, as the server works it out for doing it (src/Changes/Reverts.php), so what it says is what happens.
 */
export function UndoQuestion(props: {
  /** What the button that asked says. */
  readonly name: string
  readonly record: string
  readonly id: string
  /** Whether only what the entry changed on this record is undone, as its history offers. */
  readonly alone: boolean
  /** Whether the entry undid something itself, which is online again afterwards. */
  readonly again: boolean
  readonly controller: Editor.Controller
  readonly onClose: () => void
  readonly children?: ReactNode
}) {
  const { name, record, id, alone, again, controller, onClose } = props
  const registry = useContext(RegistryContext)
  const showWhyNot = useShowWhyNot()
  const [undoing, setUndoing] = useState<Api.Undoing | string | null>(null)
  useEffect(() => {
    let here = true
    void Attempt.run(
      Api.undoing({ page: record, id, alone }),
      (answer) => here && setUndoing(answer),
      (failure) => {
        if (typeof failure !== "string") Panel.signedOut(registry, failure)
        else if (here) setUndoing(failure)
      },
    )
    return () => {
      here = false
    }
  }, [registry, record, id, alone])
  const confirm = async () => {
    await controller.revert(undefined, alone ? id : undefined, again)
    onClose()
    showWhyNot()
  }
  const known = undoing !== null && typeof undoing !== "string" ? undoing : null
  return (
    <Modal title={`${name}?`} onClose={onClose}>
      {props.children}
      {undoing === null && <p className="hint" aria-busy="true">Einen Moment …</p>}
      {typeof undoing === "string" && (
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {undoing}
        </p>
      )}
      {known !== null && known.what.length === 0 && <p className="rg-p">{known.result === "alreadyReverted" ? "Das ist schon zurückgenommen." : known.result === undefined ? "Auf der Website ändert sich dadurch nichts: Es steht schon so da." : "Das lässt sich hier nicht mehr zurücknehmen."}</p>}
      {known !== null && known.what.length > 0 && (
        <>
          <p className="rg-p">Danach steht auf der Website:</p>
          <Lines lines={known.what} label="Was danach auf der Website steht" />
          <p className="rg-p">{known.asks ? "Einen Teil davon hat inzwischen jemand geändert. Dort entscheidest du gleich, was gilt." : "Alles andere bleibt, wie es ist."}</p>
        </>
      )}
      <div className="dlg-b">
        <Press className="btn-pri" disabled={known === null || known.what.length === 0} onPress={confirm}>
          {again ? "Ja, wieder veröffentlichen" : "Ja, zurücknehmen"}
        </Press>
        <button className="btn-sm" type="button" onClick={onClose}>
          Abbrechen
        </button>
      </div>
    </Modal>
  )
}

function Question(props: { readonly published: Published; readonly title: string | null; readonly controller: Editor.Controller; readonly onClose: () => void }) {
  const { at, id, draft: editing } = props.published
  const title = FieldPath.read(editing.draft.values["title"], "title")
  const name = `„${typeof title === "string" ? title : (props.title ?? editing.path)}“`
  return (
    <UndoQuestion name={nameOf(props.published)} record={editing.page} id={id} alone={false} again={false} controller={props.controller} onClose={props.onClose}>
      <p className="rg-p">
        Du hast {editing.media !== null ? "die Datei " : editing.page === Api.SITE ? "" : "die Seite "}
        {name} {When.said(new Date(at).toISOString())} veröffentlicht. Das nimmst du zurück.
      </p>
    </UndoQuestion>
  )
}

export function RevertButton(props: { readonly published: Published; readonly title: string | null; readonly controller: Editor.Controller }) {
  const [asking, setAsking] = useState(false)
  return (
    <>
      <button className="btn-sec" type="button" aria-haspopup="dialog" onClick={() => setAsking(true)}>
        {nameOf(props.published)}
      </button>
      {asking && <Question {...props} onClose={() => setAsking(false)} />}
    </>
  )
}
