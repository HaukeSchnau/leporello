import { useAtomValue } from "@effect/atom-react"
import { useEffect } from "react"
import { Kept } from "./Kept.ts"
import { Uploads } from "./Uploads.ts"

// What goes up and what came of it: a row per file where it was chosen, all of them in the library, and
// a small sign in the bar while the person works elsewhere.

const STATE = { waiting: "wartet", preparing: "wird verkleinert …", storing: "wird gespeichert …" } as const

const summary = (uploads: ReadonlyArray<Uploads.Upload>): string => {
  const of = (kind: Uploads.State["kind"]) => uploads.filter((upload) => upload.state.kind === kind).length
  const failed = of("failed")
  return `${of("done") + of("held")} von ${uploads.length} Dateien hochgeladen${failed === 0 ? "" : `, ${failed} nicht`}`
}

/** The uploads of one Field, or all of them. */
export function UploadList({ uploads, place }: { readonly uploads: Uploads.Controller; readonly place?: string }) {
  // One the person is asked about has a window of its own (Dokumente.tsx), and its row would push the list down behind that.
  const all = useAtomValue(Uploads.uploadsAtom).filter((upload) => upload.state.kind !== "asking")
  const rows = place === undefined ? all : all.filter((upload) => upload.place === place)
  const broken = rows.filter((upload) => upload.state.kind === "failed" && upload.state.again)
  if (rows.length === 0) return null
  return (
    <div className="up">
      {rows.length > 1 && (
        <div className="up-h">
          <span role="status">{summary(rows)}</span>
          {broken.length > 1 && (
            <button className="chipbtn" type="button" onClick={() => uploads.again(broken.map((upload) => upload.id))}>
              Alle noch einmal versuchen
            </button>
          )}
          {!rows.some(Uploads.isPending) && (
            <button className="chipbtn" type="button" onClick={() => uploads.clear(place)}>
              Liste schließen
            </button>
          )}
        </div>
      )}
      <ul className="up-list" aria-label="Hochladen">
        {rows.map((upload) => (
          <Row key={upload.id} upload={upload} uploads={uploads} />
        ))}
      </ul>
    </div>
  )
}

function Row({ upload, uploads }: { readonly upload: Uploads.Upload; readonly uploads: Uploads.Controller }) {
  const { id, name, state } = upload
  return (
    <li className="up-row" data-state={state.kind}>
      <span className="up-name">{name}</span>
      {state.kind === "failed" ? (
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {upload.exchanges !== undefined && "Nicht hochgeladen, online ist weiter die bisherige Fassung. "}
          {state.message}
        </p>
      ) : (
        <span className="up-state">
          {state.kind === "sending" ? (
            `${state.percent} %`
          ) : state.kind === "done" ? (
            <a href={`#/medien/${state.file}`}>{state.note ?? "Hochgeladen"}</a>
          ) : state.kind === "held" ? (
            <>
              Hochgeladen, wartet auf <a href={`#/seiten/${upload.list?.record}`}>{upload.list?.title}</a>
            </>
          ) : (
            state.kind !== "asking" && STATE[state.kind]
          )}
        </span>
      )}
      <span className="up-acts">
        {state.kind === "failed" && state.again && (
          <button className="chipbtn" type="button" onClick={() => uploads.again([id])}>
            Noch einmal versuchen
          </button>
        )}
        {state.kind !== "storing" && !(state.kind === "done" && state.note === null) && (
          <button
            className="chipbtn"
            type="button"
            aria-label={Uploads.isPending(upload) ? `${name} abbrechen` : `Meldung zu ${name} schließen`}
            onClick={() => uploads.remove(id)}
          >
            {Uploads.isPending(upload) ? "Abbrechen" : "Schließen"}
          </button>
        )}
      </span>
      {state.kind === "sending" && <progress max={100} value={state.percent} aria-label={name} />}
    </li>
  )
}

/** What the last session left undone, until the person has read it. */
export function UploadsLeft({ uploads }: { readonly uploads: Uploads.Controller }) {
  const left = useAtomValue(Uploads.leftAtom)
  return left.length === 0 ? null : (
    <div className="notice up-left" role="status">
      {left.map((sentence) => (
        <p key={sentence}>{sentence}</p>
      ))}
      <button className="chipbtn" type="button" aria-label="Meldung schließen" onClick={uploads.read}>
        ×
      </button>
    </div>
  )
}

/** What a record's lists still wait for, in place of "Gespeichert", or null when they have every file. */
export const useComing = (record: string | null): string | null => {
  const count = useAtomValue(Uploads.uploadsAtom).filter((upload) => upload.list?.record === record && Uploads.isPending(upload)).length
  return count === 0 ? null : count === 1 ? "Noch 1 Datei unterwegs" : `Noch ${count} Dateien unterwegs`
}

/** The small sign in the bar. Until every file is where it belongs, closing the tab asks first. */
export function UploadSign() {
  const all = useAtomValue(Uploads.uploadsAtom)
  const active = all.filter(Uploads.isActive)
  const failed = all.filter((upload) => upload.state.kind === "failed").length
  const held = all.filter((upload) => upload.state.kind === "held")
  const isWaiting = useAtomValue(Uploads.waitingAtom)
  const isAsking = all.some((upload) => upload.state.kind === "asking")
  const isBusy = active.length > 0 || held.length > 0 || isWaiting
  useEffect(() => {
    if (!isBusy && !isAsking) return
    const ask = (event: BeforeUnloadEvent) => {
      // A new version goes on by itself at the next visit, so nobody has to stay for it.
      if (held.length > 0 || isWaiting || isAsking || active.some((upload) => upload.exchanges === undefined || !Kept.isSafe(upload.key))) event.preventDefault()
    }
    window.addEventListener("beforeunload", ask)
    return () => window.removeEventListener("beforeunload", ask)
  })
  if (!isBusy && failed === 0) return null
  const state = active[0]?.state
  const shown = active[0] ?? all.find((upload) => upload.state.kind === "failed")
  const waitsFor = held[0]?.list
  if (waitsFor !== undefined)
    return (
      <a className="up-sign" href={`#/seiten/${waitsFor.record}`} data-waits="">
        <i className="up-mk" aria-hidden="true" />
        <span>
          {active.length > 0 && `Noch ${active.length}, `}
          {held.length} {held.length === 1 ? "wartet" : "warten"} auf {waitsFor.title}
        </span>
      </a>
    )
  return (
    <a className="up-sign" href={shown === undefined ? "#/medien" : Uploads.hrefOf(shown)}>
      {isBusy ? (
        <>
          <i className="up-mk" aria-hidden="true" /> <span>{active.length > 1 ? `Noch ${active.length} Dateien` : active.length === 0 ? "Geht online …" : `Lädt hoch${state?.kind === "sending" ? `, ${state.percent} %` : ""}`}</span>
        </>
      ) : (
        <>
          <span className="problem-mk" aria-hidden="true">!</span> <span>{failed} nicht hochgeladen</span>
        </>
      )}
    </a>
  )
}
