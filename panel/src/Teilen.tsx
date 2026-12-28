import { RegistryContext, useAtomValue } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { useCallback, useContext, useEffect, useId, useState } from "react"
import { Api } from "./Api.ts"
import { Editor } from "./Editor.ts"
import { Panel } from "./Panel.ts"
import { Press } from "./Press.tsx"
import { Problem } from "./Problem.tsx"

const when = new Intl.DateTimeFormat("de-DE", { dateStyle: "medium", timeStyle: "short" })
const at = (time: string) => when.format(new Date(time))

/** Who may look at the editor's draft of the open Page before it is online, and how. */
export function Teilen(props: { readonly page: string; readonly csrf: string }) {
  // Only a draft the server holds can be shared; the first autosave may still be on its way.
  const hasDraft = useAtomValue(Editor.heldAtom)
  if (!hasDraft) return null
  return (
    <PreviewLinks
      record={props.page}
      csrf={props.csrf}
      team="Dein Team braucht keinen Link: Jeder findet deinen Entwurf auf der Startseite unter „Noch nicht online“."
      shows="die Website mit deinen Änderungen"
      ends="oder bis du veröffentlichst"
    />
  )
}

/**
 * Preview links to an unpublished Change set, a Page's draft or a Proposal: whoever has one sees the
 * whole Site with the set applied, without logging in, for 7 days, until it is revoked or the set is
 * published or dropped. The link stands here for as long as it lives.
 */
export function PreviewLinks(props: {
  /** The Page whose draft it is, or the Proposal. */
  readonly record: string
  readonly csrf: string
  /** Who sees it without a link. */
  readonly team?: string
  /** What the link shows, and what ends it early, in the sentence that hands it over. */
  readonly shows: string
  readonly ends: string
}) {
  const registry = useContext(RegistryContext)
  const id = useId()
  const [open, setOpen] = useState(false)
  const [links, setLinks] = useState<ReadonlyArray<Api.PreviewLink> | null>(null)
  const [copied, setCopied] = useState<string | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const { record: page, csrf } = props

  const run = useCallback(
    async <A,>(effect: Effect.Effect<A, Api.Unauthorized | Api.Stale | Api.Conflicted | Api.Invalid | Api.Refused | Api.Offline>, then: (value: A) => void) => {
      const result = await Effect.runPromise(Effect.result(effect))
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

  useEffect(() => {
    let current = true
    if (open) void run(Api.previewLinks(page), (now) => current && setLinks(now))
    return () => {
      current = false
    }
  }, [run, page, open])

  const create = () => run(Api.createPreviewLink({ csrf, page }), (link) => setLinks((now) => [...(now ?? []), link]))
  const revoke = (link: string) => run(Api.revokePreviewLink({ csrf, page, id: link }), setLinks)
  const copy = (url: string) =>
    navigator.clipboard.writeText(url).then(
      () => setCopied(url),
      () => setCopied(null),
    )

  return (
    <section className="teilen" aria-label="Jemandem zeigen">
      <div className="teilen-row">
        <button className="btn-sm" type="button" aria-expanded={open} aria-controls={id} onClick={() => setOpen(!open)}>
          Jemandem zeigen
        </button>
      </div>
      {open && (
        <div className="teilen-new" id={id}>
          {props.team !== undefined && <p>{props.team}</p>}
          <Problem problem={problem} />
          {links?.map((link) => (
            <div className="teilen-link" key={link.id}>
              {link.url === null ? (
                <p>
                  Ein Link vom {at(link.createdAt)} gilt noch bis {at(link.expiresAt)}.
                </p>
              ) : (
                <>
                  <label className="fld">
                    <span className="fld-l">Vorschau-Link für alle anderen</span>
                    <input className="in" readOnly value={link.url} onFocus={(event) => event.currentTarget.select()} />
                  </label>
                  <p className="hint">
                    Wer den Link hat, sieht {props.shows}, ohne Anmeldung, bis {at(link.expiresAt)} {props.ends}.
                  </p>
                </>
              )}
              <div className="teilen-row">
                {link.url !== null && (
                  <button className="btn-sm" type="button" onClick={() => link.url !== null && void copy(link.url)}>
                    {copied === link.url ? "Link kopiert" : "Link kopieren"}
                  </button>
                )}
                <Press className="btn-sm" aria-label="Link ungültig machen" onPress={() => revoke(link.id)}>
                  Ungültig machen
                </Press>
              </div>
            </div>
          ))}
          {links !== null && !links.some(({ url }) => url !== null) && (
            <Press className="btn-sm" onPress={create}>
              Vorschau-Link für alle anderen erstellen
            </Press>
          )}
        </div>
      )}
    </section>
  )
}
