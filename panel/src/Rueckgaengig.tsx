import { RegistryContext } from "@effect/atom-react"
import { useContext, useEffect, useState } from "react"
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

// "Letzte Änderung zurücknehmen", right after a Publish: it acts online at once, so it never looks like a step back in
// the draft. Pressed, it says what went online when, in the words of the history. "Veröffentlichung zurücknehmen" read
// as if the whole Page went offline.

type Published = Extract<Editor.Outcome, { readonly kind: "published" }>

/** What the published Change set changed, null while the server is asked, and empty where it can't say. */
const useLines = (published: Published): ReadonlyArray<string> | null => {
  const registry = useContext(RegistryContext)
  const [lines, setLines] = useState<ReadonlyArray<string> | null>(null)
  const { id, draft } = published
  useEffect(() => {
    let here = true
    void Attempt.run(
      Api.versions(draft.page),
      ({ versions }) => here && setLines(versions.find((entry) => entry.id === id)?.what ?? []),
      (failure) => {
        if (typeof failure !== "string") Panel.signedOut(registry, failure)
        else if (here) setLines([])
      },
    )
    return () => {
      here = false
    }
  }, [registry, id, draft.page])
  return lines
}

/** What the last Publish put online, one change or several, so that nobody takes three for the third. */
const nameOf = ({ draft }: Published) => (Draft.count(draft.draft) === 1 ? "Letzte Änderung zurücknehmen" : "Letzte Änderungen zurücknehmen")

function Question(props: { readonly published: Published; readonly title: string | null; readonly controller: Editor.Controller; readonly onClose: () => void }) {
  const showWhyNot = useShowWhyNot()
  const lines = useLines(props.published)
  const { at, draft: editing } = props.published
  const title = FieldPath.read(editing.draft.values["title"], "title")
  const name = `„${typeof title === "string" ? title : (props.title ?? editing.path)}“`
  const confirm = async () => {
    await props.controller.revert()
    props.onClose()
    showWhyNot()
  }
  return (
    <Modal title={`${nameOf(props.published)}?`} onClose={props.onClose}>
      <p className="rg-p">
        Du hast {editing.media !== null ? "die Datei " : editing.page === Api.SITE ? "" : "die Seite "}
        {name} {When.said(new Date(at).toISOString())} veröffentlicht. Das nimmst du zurück:
      </p>
      {lines === null ? <p className="hint" aria-busy="true">Einen Moment …</p> : <Lines lines={lines} label="Was zurückgenommen wird" />}
      <p className="rg-p">Danach steht auf der Website wieder, was vorher dort stand.</p>
      <div className="dlg-b">
        <Press className="btn-pri" onPress={confirm}>
          Ja, zurücknehmen
        </Press>
        <button className="btn-sm" type="button" onClick={props.onClose}>
          Abbrechen
        </button>
      </div>
    </Modal>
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
