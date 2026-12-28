import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { useContext, useEffect, useRef } from "react"
import { Api } from "./Api.ts"
import { Drafts } from "./Drafts.ts"
import { Editor } from "./Editor.ts"
import { Kind } from "./Kind.ts"
import { People } from "./People.ts"
import { Press } from "./Press.tsx"
import { When } from "./When.ts"
import { Vergleich } from "./Vergleich.tsx"

// What a colleague has open on the same Page or file: a line that says so, one press to see what it would change, and
// one to take it over. Nobody is locked out, and nothing of anyone's goes online with somebody else's Publish.

function Take(props: { readonly draft: Api.TeamDraft; readonly controller: Editor.Controller; readonly className: string }) {
  return (
    <Press className={props.className} onPress={() => props.controller.takeOver(props.draft)}>
      Entwurf übernehmen
    </Press>
  )
}

/** A line for each colleague who has something open here. */
export function Beside({ controller }: { readonly controller: Editor.Controller }) {
  const registry = useContext(RegistryContext)
  const others = useAtomValue(Drafts.besideAtom)
  const shown = useAtomValue(Drafts.shownAtom)
  return others
    .filter((draft) => draft.id !== shown?.id)
    .map((draft) => (
      <p className="beside" role="status" key={draft.id}>
        <span className="who" aria-hidden="true">
          {People.initials(draft.by)}
        </span>
        <span className="beside-t">{Drafts.says(draft)}</span>
        <button className="btn-sm" type="button" onClick={() => registry.set(Drafts.shownAtom, draft.id)}>
          Ansehen
        </button>
        {/* Who is typing right now is not to lose the page to a slip: they take it from where they see it. */}
        {!draft.writing && <Take draft={draft} controller={controller} className="btn-sm" />}
      </p>
    ))
}

/** A colleague's draft in place of the form: what it would change, the page as it would be, and the way to take it over. */
export function Entwurf(props: { readonly draft: Api.TeamDraft; readonly controller: Editor.Controller; /** Null for a new Page, which has no form of the person's own to go back to. */ readonly onClose: (() => void) | null }) {
  const { draft, controller, onClose } = props
  const lang = useAtomValue(Editor.languageAtom)
  const heading = useRef<HTMLHeadingElement>(null)
  const isPage = !draft.record.startsWith("md_")
  const isNew = draft.created !== undefined
  useEffect(() => heading.current?.focus(), [])
  return (
    <div className="ws ws-vl">
      <div className="ws-card">
        <section className="card vl" aria-labelledby="entwurf-h">
          <header className="vl-h">
            <h2 className="card-t" id="entwurf-h" ref={heading} tabIndex={-1}>
              {isNew ? "Neue Seite" : "Entwurf"} von {draft.by}
            </h2>
            {onClose !== null && (
              <button className="btn-sm" type="button" onClick={onClose}>
                Schließen
              </button>
            )}
          </header>
          <p className="hint">{draft.writing ? `${draft.by} schreibt gerade daran.` : draft.at === null ? "" : `Zuletzt gespeichert ${When.said(draft.at)}.`}</p>
          {!isNew && <Lines lines={draft.what} label="Was sich ändern würde" />}
          <div className="vl-acts">
            {/* While its author is at it, taking it over is the last thing to press. */}
            <Take draft={draft} controller={controller} className={draft.writing ? "btn-sec" : "btn-pri"} />
            <p className="hint">
              Danach ist es dein Entwurf: Du schreibst ihn fertig und veröffentlichst ihn. {draft.by} erfährt davon{draft.writing ? " und kann hier dann nicht weiterschreiben. Frag am besten kurz nach" : ""}.
            </p>
          </div>
        </section>
      </div>
      <div className="vl-page">
        {draft.file !== undefined && (
          <figure className="card media-view">
            {Kind.of(draft.file.type) === "image" && <img src={draft.file.url} alt="" />}
            <a className="btn-sm" href={draft.file.url} target="_blank" rel="noreferrer">
              Neue Datei öffnen
            </a>
          </figure>
        )}
        {isPage && (
          <>
            {!isNew && (
              <p className="vl-legend hint">
                <ins className="vl-then">Unterstrichen</ins> ist neu, <del className="vl-gone">durchgestrichen</del> fällt weg.
              </p>
            )}
            <Vergleich key={`${draft.id} ${draft.at}`} src={Api.draftUrl(draft.id, "preview", lang)} online={isNew ? null : Api.draftUrl(draft.id, "online", lang)} only="Neu" gone="Fällt weg" title={`Die Seite mit dem Entwurf von ${draft.by}`} />
          </>
        )}
      </div>
    </div>
  )
}

/** Changes as the server says them, a line each. */
export function Lines({ lines, label }: { readonly lines: ReadonlyArray<string>; readonly label: string }) {
  return (
    <ul className="lines" aria-label={label}>
      {lines.map((line) => (
        <li key={line}>{line}</li>
      ))}
    </ul>
  )
}
