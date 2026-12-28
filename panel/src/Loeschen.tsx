import { useAtomValue } from "@effect/atom-react"
import { useEffect, useState } from "react"
import { Api } from "./Api.ts"
import type { Editor } from "./Editor.ts"
import { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"
import { Link } from "./Link.ts"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import { Press } from "./Press.tsx"
import { Modal } from "./RichTextInput.tsx"

// The question before files are deleted: what else changes on the website, and what stays and why. The server
// works it out (src/Changes/FileDeletion.php), so the answer is what happens.

const WORDS = { document: ["Dokument", "Dokumente"], photo: ["Foto", "Fotos"], file: ["Datei", "Dateien"] } as const

const counted = (files: ReadonlyArray<Api.MediaFile>, count: number): string => {
  const kinds = new Set(files.map((file) => (Kind.of(file.type) === "image" ? "photo" : Kind.of(file.type) === "pdf" ? "document" : "file")))
  const [only] = kinds
  const [one, many] = WORDS[kinds.size === 1 && only !== undefined ? only : "file"]
  return count === 1 ? `1 ${one}` : `${count} ${many}`
}

const pageName = (page: Api.UsedOn) => page.title ?? PageTree.url(page.path)

export function Deletion(props: { readonly files: ReadonlyArray<string>; readonly controller: Editor.Controller; readonly onClose: () => void; readonly onDone?: () => void; readonly next?: string }) {
  const { controller, onClose } = props
  const library = useAtomValue(Library.libraryAtom)
  const auth = useAtomValue(Panel.authAtom)
  const [plan, setPlan] = useState<Api.Plan | null>(null)
  const [changed, setChanged] = useState(false)
  const [busy, setBusy] = useState(false)
  const [asked] = useState(props.files)
  useEffect(() => {
    let here = true
    void controller.files.plan(asked).then((answer) => {
      if (!here) return
      if (answer === null) onClose()
      else setPlan(answer)
    })
    return () => {
      here = false
    }
    // Asked once, for the files the dialog opened with.
  }, [])
  const files = library.kind === "loaded" ? library.files : []
  const of = (id: string) => files.find((file) => file.id === id)
  const nameOf = (id: string) => {
    const file = of(id)
    return file === undefined ? "Diese Datei" : `„${Link.fileName(file)}“`
  }
  if (plan === null)
    return (
      <Modal title="Löschen" onClose={onClose}>
        <p className="hint" role="status">
          Einen Moment, ich sehe nach, wo {asked.length === 1 ? "es" : "sie"} überall {asked.length === 1 ? "steht" : "stehen"} …
        </p>
      </Modal>
    )
  const going = plan.files.flatMap((id) => of(id) ?? [])
  const single = plan.files.length === 1
  const nothing = plan.files.length === 0
  const confirm = async () => {
    setBusy(true)
    const answer = await controller.files.remove(plan, asked, props.next)
    setBusy(false)
    if (answer === true) return props.onDone?.()
    if (answer === false) return onClose()
    setChanged(true)
    setPlan(answer)
  }
  return (
    <Modal title={nothing ? "Das bleibt vorerst" : single ? `${nameOf(plan.files[0] ?? "")} löschen?` : `${counted(going, plan.files.length)} löschen?`} onClose={onClose}>
      {changed && (
        <p className="rg-p" role="alert">
          Inzwischen hat sich etwas geändert. So sieht es jetzt aus:
        </p>
      )}
      {!nothing && (
        <p className="rg-p">
          {plan.pages.length === 0 ? `Auf der Website ändert sich nichts, ${single ? "es steht" : "sie stehen"} auf keiner Seite.` : `${single ? "Der Eintrag verschwindet" : "Die Einträge verschwinden"} auch auf: ${plan.pages.map(pageName).join(", ")}.`}{" "}
          {single ? "Danach liegt es im Papierkorb" : "Danach liegen sie im Papierkorb"} und {single ? "lässt sich" : "lassen sich"} zurückholen.
        </p>
      )}
      {plan.kept.length > 0 && (
        <>
          {!nothing && <p className="rg-p">{plan.kept.length === 1 ? "Eins bleibt:" : `${plan.kept.length} bleiben:`}</p>}
          <ul className="rg-list lo-kept" aria-label="Was bleibt">
            {plan.kept.map((kept) => (
              <li key={kept.file}>
                <b>{nameOf(kept.file)}</b>{" "}
                {kept.why === "planned" ? (
                  <>
                    bleibt, denn {auth.kind === "in" && kept.who?.id === auth.session.account.id ? "du brauchst" : `${kept.who?.name ?? "jemand"} braucht`} es für eine <a href="#/geplant">geplante Änderung</a>.
                  </>
                ) : kept.why === "draft" ? (
                  auth.kind === "in" && kept.who?.id === auth.session.account.id ? "steckt in einem Entwurf von dir. Veröffentliche oder verwirf ihn zuerst." : `bleibt, denn ${kept.who?.name ?? "jemand"} arbeitet gerade damit.`
                ) : (
                  <>
                    wird im Inhalt gebraucht. Nimm es dort zuerst heraus:{" "}
                    {kept.pages.map((page, i) => (
                      <span key={page.page}>
                        {i > 0 && ", "}
                        <a href={`#/seiten/${page.page}`}>{pageName(page)}</a>
                      </span>
                    ))}
                    .
                  </>
                )}
              </li>
            ))}
          </ul>
        </>
      )}
      <div className="dlg-b">
        {nothing ? (
          <button className="btn-pri" type="button" onClick={onClose}>
            Verstanden
          </button>
        ) : (
          <>
            <Press className="btn-pri" disabled={busy} onPress={() => confirm()}>
              {single ? "Löschen" : `${counted(going, plan.files.length)} löschen`}
            </Press>
            <button className="btn-sm" type="button" onClick={onClose}>
              Abbrechen
            </button>
          </>
        )}
      </div>
    </Modal>
  )
}

/** What is ticked in a list of files, and the way to delete it. It stays in sight while the list scrolls. */
export function Ticked(props: { readonly ticked: ReadonlySet<string>; readonly onTicked: (ticked: ReadonlySet<string>) => void; readonly controller: Editor.Controller }) {
  const [asking, setAsking] = useState(false)
  const count = props.ticked.size
  const clear = () => props.onTicked(new Set())
  if (count === 0) return null
  return (
    <div className="tk-bar" role="group" aria-label="Auswahl">
      <span role="status">{count} ausgewählt</span>
      <button className="btn-pri" type="button" onClick={() => setAsking(true)}>
        Löschen
      </button>
      <button className="btn-sm" type="button" onClick={clear}>
        Auswahl aufheben
      </button>
      {asking && (
        <Deletion
          files={[...props.ticked]}
          controller={props.controller}
          onClose={() => setAsking(false)}
          onDone={() => {
            setAsking(false)
            clear()
          }}
        />
      )}
    </div>
  )
}

/** The set with the entry in or out. */
export const toggled = (set: ReadonlySet<string>, id: string, on: boolean): ReadonlySet<string> => {
  const next = new Set(set)
  if (on) next.add(id)
  else next.delete(id)
  return next
}
