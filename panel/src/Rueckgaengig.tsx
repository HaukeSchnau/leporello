import { RegistryContext } from "@effect/atom-react"
import { useContext, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { Draft } from "./Draft.ts"
import type { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { Lines } from "./Kollegen.tsx"
import { Panel } from "./Panel.ts"
import { Modal } from "./RichTextInput.tsx"
import { useShowWhyNot } from "./Scroll.ts"
import { When } from "./When.ts"

// "Rückgängig" after a Publish says on its face how much it takes back, by the count the bar showed
// before, and once pressed the Page, when it went online and what changed, in the words of the history.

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

function Question(props: { readonly published: Published; readonly title: string | null; readonly controller: Editor.Controller; readonly onClose: () => void }) {
  const [busy, setBusy] = useState(false)
  const showWhyNot = useShowWhyNot()
  const lines = useLines(props.published)
  const { at, draft: editing } = props.published
  const title = FieldPath.read(editing.draft.values["title"], "title")
  const name = `„${typeof title === "string" ? title : (props.title ?? editing.path)}“`
  const confirm = async () => {
    setBusy(true)
    await props.controller.revert()
    setBusy(false)
    props.onClose()
    showWhyNot()
  }
  return (
    <Modal title="Veröffentlichung zurücknehmen?" onClose={props.onClose}>
      <p className="rg-p">
        Du hast {editing.media !== null ? "die Datei " : editing.page === Api.SITE ? "" : "die Seite "}
        {name} {When.said(new Date(at).toISOString())} veröffentlicht. Das nimmst du zurück:
      </p>
      {lines === null ? <p className="hint" aria-busy="true">Einen Moment …</p> : <Lines lines={lines} label="Was zurückgenommen wird" />}
      <p className="rg-p">Danach steht auf der Website wieder, was vorher dort stand.</p>
      <div className="dlg-b">
        <button className="btn-pri" type="button" disabled={busy} onClick={() => void confirm()}>
          Ja, zurücknehmen
        </button>
        <button className="btn-sm" type="button" onClick={props.onClose}>
          Abbrechen
        </button>
      </div>
    </Modal>
  )
}

export function RevertButton(props: { readonly published: Published; readonly title: string | null; readonly controller: Editor.Controller }) {
  const [asking, setAsking] = useState(false)
  const count = Draft.count(props.published.draft.draft)
  return (
    <>
      <button className="btn-sec" type="button" aria-haspopup="dialog" onClick={() => setAsking(true)}>
        {count === 1 ? "1 Änderung" : `${count} Änderungen`} rückgängig machen
      </button>
      {asking && <Question {...props} onClose={() => setAsking(false)} />}
    </>
  )
}
