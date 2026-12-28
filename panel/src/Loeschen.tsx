import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { useContext, useEffect, useState } from "react"
import type { Api } from "./Api.ts"
import { Areas } from "./Areas.ts"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"
import { Link } from "./Link.ts"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import { Press } from "./Press.tsx"
import { Problem } from "./Problem.tsx"
import { Modal } from "./RichTextInput.tsx"

// The one question before something is deleted. Of files it says what else changes on the website, and what stays and
// why. The server works that out (src/Changes/FileDeletion.php), so the answer is what happens.

const WORDS = { document: ["Dokument", "Dokumente"], photo: ["Foto", "Fotos"], file: ["Datei", "Dateien"] } as const

const counted = (files: ReadonlyArray<Api.MediaFile>, count: number): string => {
  const kinds = new Set(files.map((file) => (Kind.of(file.type) === "image" ? "photo" : Kind.of(file.type) === "pdf" ? "document" : "file")))
  const [only] = kinds
  const [one, many] = WORDS[kinds.size === 1 && only !== undefined ? only : "file"]
  return count === 1 ? `1 ${one}` : `${count} ${many}`
}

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
          {plan.pages.length === 0 ? `Auf der Website ändert sich nichts, ${single ? "es steht" : "sie stehen"} auf keiner Seite.` : `${single ? "Der Eintrag verschwindet" : "Die Einträge verschwinden"} auch auf: ${plan.pages.map(PageTree.called).join(", ")}.`}{" "}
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
                        <a href={`#/seiten/${page.page}`}>{PageTree.called(page)}</a>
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

/** What a Page is called where it is deleted: an entry of an Area by its Template's name, and any other a Page. */
export const nounOf = (template: Dump.Template | undefined): string => (template?.area === undefined ? "Seite" : template.label)

const NOTHING: ReadonlyArray<string> = []

/** The one question before a Page is deleted, from its settings and from the list of its Area. It says whose work goes too, and offers the files that stand on no other Page. */
export function PageDeletion({ page, controller, onClose }: { readonly page: Api.PageSummary; readonly controller: Editor.Controller; readonly onClose: () => void }) {
  const registry = useContext(RegistryContext)
  const library = useAtomValue(Library.libraryAtom)
  const auth = useAtomValue(Panel.authAtom)
  const open = useAtomValue(Editor.openAtom)
  const count = useAtomValue(Editor.countAtom)
  const [along, setAlong] = useState(NOTHING)
  const [busy, setBusy] = useState(false)
  const [problem, setProblem] = useState<string | null>(null)
  useEffect(() => Library.load(registry), [registry])
  if (auth.kind !== "in") return null
  const area = Areas.all(auth.dump).find(({ name }) => name === page.template)
  const noun = nounOf(auth.dump.templates[page.template])
  const drafts = auth.drafts.filter((draft) => draft.record === page.id)
  const isBegun = open.kind === "editing" && open.page === page.id ? count > 0 : drafts.some(({ mine }) => mine)
  const others = [...new Set(drafts.filter(({ mine }) => !mine).map(({ by }) => by))]
  const only = library.kind === "loaded" ? library.files.filter((file) => file.readOnly !== true && file.uses?.length === 1 && file.uses[0]?.page === page.id) : []
  const confirm = async () => {
    setBusy(true)
    const failure = await controller.deletePage(page, along, area === undefined ? "#/seiten" : Areas.href(area))
    setBusy(false)
    if (failure === null) onClose()
    else setProblem(failure)
  }
  return (
    <Modal title={`${noun} „${page.title ?? "Ohne Titel"}“ löschen?`} onClose={onClose}>
      {library.kind === "loading" ? (
        // The files come with it, and would push the buttons away.
        <p className="hint" role="status">
          Einen Moment …
        </p>
      ) : (
        <>
          <p className="rg-p">
            {page.status === "draft" ? "Besucher sehen das schon jetzt nicht." : "Besucher sehen das dann sofort nicht mehr."} Es liegt danach im Papierkorb, und du kannst es zurückholen
            {isBegun ? ", auch was du hier geändert und noch nicht veröffentlicht hast" : ""}.
          </p>
          {others.length > 0 && (
            <p className="rg-p">
              {others.join(" und ")} {others.length === 1 ? "hat" : "haben"} hier etwas geändert, das noch nicht online ist.
            </p>
          )}
          {only.length > 0 && (
            <fieldset className="del-files">
              <legend className="fld-l">{only.length === 1 ? "Diese Datei steht nur hier. Auch löschen?" : "Diese Dateien stehen nur hier. Auch löschen?"}</legend>
              {only.map((file) => (
                <label className="del-file" key={file.id}>
                  <input type="checkbox" checked={along.includes(file.id)} onChange={(event) => setAlong(event.currentTarget.checked ? [...along, file.id] : along.filter((id) => id !== file.id))} />
                  {file.thumbnail !== null && file.type.startsWith("image/") && <img className="img-thumb" src={file.thumbnail} alt="" />}
                  <span>{Link.fileName(file)}</span>
                </label>
              ))}
            </fieldset>
          )}
          <Problem problem={problem} />
          <div className="dlg-b">
            <Press className="btn-pri" running={busy} onPress={confirm}>
              {noun} löschen
            </Press>
            <button className="btn-sm" type="button" onClick={onClose}>
              Abbrechen
            </button>
          </div>
        </>
      )}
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
