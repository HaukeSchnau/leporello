import { RegistryContext, useAtomValue } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { useCallback, useContext, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { Editor } from "./Editor.ts"
import { Panel } from "./Panel.ts"

const when = new Intl.DateTimeFormat("de-DE", { dateStyle: "medium", timeStyle: "short" })
const at = (time: string) => when.format(new Date(time))

/** Preview links to the editor's draft of the open Page. */
export function Teilen(props: { readonly page: string; readonly csrf: string }) {
  // Only a draft the server holds can be shared; the first autosave may still be on its way.
  const hasDraft = useAtomValue(Editor.heldAtom)
  return (
    <PreviewLinks
      record={props.page}
      csrf={props.csrf}
      shareable={hasDraft}
      hint={hasDraft ? "Zeigt die ganze Website mit deinen Änderungen, ohne Anmeldung." : "Sobald du etwas änderst, kannst du eine Vorschau teilen."}
      shows="die Website mit deinen Änderungen"
      ends="oder bis du veröffentlichst"
    />
  )
}

/**
 * Preview links to an unpublished Change set, a Page's draft or a Proposal: whoever has one sees the
 * whole Site with the set applied, without logging in, for 7 days, until it is revoked or the set is
 * published or dropped.
 */
export function PreviewLinks(props: {
  /** The Page whose draft it is, or the Proposal. */
  readonly record: string
  readonly csrf: string
  /** Whether there is something to share now. */
  readonly shareable: boolean
  readonly hint: string
  /** What the link shows, and what ends it early, in the sentence that hands it over. */
  readonly shows: string
  readonly ends: string
}) {
  const registry = useContext(RegistryContext)
  const [links, setLinks] = useState<ReadonlyArray<Api.PreviewLink>>([])
  const [handed, setHanded] = useState<Api.NewPreviewLink | null>(null)
  const [copied, setCopied] = useState(false)
  const [problem, setProblem] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const { record: page, csrf, shareable: hasDraft } = props

  const run = useCallback(
    async <A,>(effect: Effect.Effect<A, Api.Unauthorized | Api.Stale | Api.Conflicted | Api.Invalid | Api.Refused | Api.Offline>, then: (value: A) => void) => {
      setBusy(true)
      const result = await Effect.runPromise(Effect.result(effect))
      setBusy(false)
      if (Result.isSuccess(result)) {
        setProblem(null)
        return then(result.success)
      }
      switch (result.failure._tag) {
        case "Api.Unauthorized":
          return Panel.signedOut(registry, result.failure)
        case "Api.Refused":
          return setProblem(result.failure.message)
        default:
          return setProblem("Der Server ist gerade nicht erreichbar. Versuch es gleich noch einmal.")
      }
    },
    [registry],
  )

  // A draft that went live or was undone takes its links with it; the next draft starts without any.
  useEffect(() => {
    let current = true
    setHanded(null)
    if (hasDraft) void run(Api.previewLinks(page), (now) => current && setLinks(now))
    else setLinks([])
    return () => {
      current = false
    }
  }, [run, page, hasDraft])

  const create = () =>
    void run(Api.createPreviewLink({ csrf, page }), (link) => {
      setCopied(false)
      setHanded(link)
      setLinks((now) => [...now, { id: link.id, createdAt: link.createdAt, expiresAt: link.expiresAt }])
    })
  const revoke = (id: string) =>
    void run(Api.revokePreviewLink({ csrf, page, id }), (remaining) => {
      setLinks(remaining)
      if (handed?.id === id) setHanded(null)
    })
  const copy = async (url: string) => {
    try {
      await navigator.clipboard.writeText(url)
      setCopied(true)
    } catch {
      setCopied(false)
    }
  }

  return (
    <section className="teilen" aria-label="Vorschau teilen">
      <div className="teilen-row">
        <button className="btn-sm" type="button" onClick={create} disabled={!hasDraft || busy}>
          Vorschau-Link erstellen
        </button>
        <span className="teilen-hint">
          {props.hint}
        </span>
      </div>
      {problem !== null && (
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {problem}
        </p>
      )}
      {handed !== null && (
        <div className="teilen-new" role="status">
          <label className="fld">
            <span className="fld-l">Vorschau-Link</span>
            <input className="in" readOnly value={handed.url} onFocus={(event) => event.currentTarget.select()} />
          </label>
          <p className="card-lead">
            Wer den Link hat, sieht {props.shows} bis {at(handed.expiresAt)}, {props.ends}. Du siehst den Link nur jetzt.
          </p>
          <button className="btn-sm" type="button" onClick={() => void copy(handed.url)}>
            {copied ? "Kopiert" : "Link kopieren"}
          </button>
        </div>
      )}
      {links.length > 0 && (
        <ul className="teilen-list" aria-label="Aktive Vorschau-Links">
          {links.map((link) => (
            <li key={link.id}>
              <span>
                Link vom {at(link.createdAt)}, gilt bis {at(link.expiresAt)}
              </span>
              <button className="btn-sm" type="button" disabled={busy} aria-label={`Link vom ${at(link.createdAt)} widerrufen`} onClick={() => revoke(link.id)}>
                Widerrufen
              </button>
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}
