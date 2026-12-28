import { RegistryContext } from "@effect/atom-react"
import { useCallback, useContext, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { Editor } from "./Editor.ts"
import { Library } from "./Library.ts"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import { Press } from "./Press.tsx"
import { Modal } from "./RichTextInput.tsx"
import { Said } from "./Said.ts"
import { When } from "./When.ts"

const KINDS: Readonly<Record<string, string>> = { page: "Seite", image: "Bild", pdf: "PDF", audio: "Ton", video: "Film" }

interface Asked {
  readonly item: Api.Deleted
  /** Why it can't come back as it was, or null to ask about the Pages below it. */
  readonly why: string | null
  readonly offers: ReadonlyArray<Api.Offer>
}

const offerText = (offer: Api.Offer): string => {
  switch (offer.way) {
    case "above":
      return `Zusammen mit „${offer.name ?? ""}“ zurückholen`
    case "moved":
      return `Unter „${offer.name ?? ""}“ zurückholen`
    case "top":
      return "Ganz oben zurückholen"
    case "address":
      return `Unter der Adresse ${PageTree.url(offer.path ?? "")} zurückholen`
    case "draft":
      return "In deinen Entwurf zurückholen"
  }
}

/** The deleted Pages and files, and the drafts the person discarded in the last 30 days, each with the way back. */
export function Papierkorb({ session }: { readonly session: Api.Session }) {
  const registry = useContext(RegistryContext)
  const [items, setItems] = useState<ReadonlyArray<Api.Deleted> | null>(null)
  const [drafts, setDrafts] = useState<ReadonlyArray<Api.Dropped>>([])
  const [asked, setAsked] = useState<Asked | null>(null)
  const [erasing, setErasing] = useState<Api.Deleted | null>(null)
  const [done, setDone] = useState<{ readonly text: string; readonly record: string | null } | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const failed = useCallback((shown: string | Api.Unauthorized) => (typeof shown === "string" ? setProblem(shown) : Panel.signedOut(registry, shown)), [registry])
  const load = useCallback(() => Attempt.run(Api.trash, ({ trash, drafts }) => (setItems(trash), setDrafts(drafts)), failed), [failed])
  useEffect(() => {
    void load()
    // The list says it, and has the way back.
    if (registry.get(Editor.goneAtom) !== null) {
      registry.set(Editor.goneAtom, null)
      registry.set(Editor.noticeAtom, null)
    }
  }, [load, registry])

  const bringBack = async (item: Api.Deleted, how: { readonly way?: Api.Offer["way"]; readonly below?: boolean } = {}) => {
    setBusy(true)
    setProblem(null)
    setDone(null)
    await Attempt.run(
      Api.bringBack({ csrf: session.csrf, record: item.record, ...how }),
      async (back) => {
        if (back.result === "cannot") return setAsked({ item, why: back.error, offers: back.offers })
        setAsked(null)
        const more = back.count - 1
        setDone({ record: item.record, text: `„${item.title}“ ${state(item, back)}${more > 0 ? ` Mit ihr ${more === 1 ? "kam 1 weitere Seite" : `kamen ${more} weitere Seiten`} zurück.` : ""}${back.gone > 0 ? " Eine Datei darauf gibt es nicht mehr." : ""}` })
        Library.refresh(registry)
        await Promise.all([load(), Panel.refreshPages(registry)])
      },
      (shown) => {
        setAsked(null)
        failed(shown)
        void load()
      },
    )
    setBusy(false)
  }

  /** A discarded draft goes back to being the person's own, and opens. */
  const resume = async (draft: Api.Dropped) => {
    setProblem(null)
    setDone(null)
    await Attempt.run(
      Api.restoreDraft({ csrf: session.csrf, page: draft.record, id: draft.id }),
      async () => {
        setDone({ record: draft.record, text: `Dein Entwurf „${draft.title ?? "Ohne Titel"}“ ist wieder da. Online ist davon noch nichts.` })
        await Promise.all([load(), Panel.refreshPages(registry)])
      },
      (shown) => {
        failed(shown)
        void load()
      },
    )
  }

  const erase = async (item: Api.Deleted) => {
    setBusy(true)
    setProblem(null)
    setDone(null)
    await Attempt.run(Api.erase({ csrf: session.csrf, record: item.record }), () => setDone({ record: null, text: `„${item.title}“ ist endgültig gelöscht.` }), failed)
    setErasing(null)
    await load()
    setBusy(false)
  }

  return (
    <section className="card pk" aria-labelledby="papierkorb-h">
      <header className="card-h">
        <h1 className="card-t" id="papierkorb-h">
          Papierkorb
        </h1>
      </header>
      {done !== null && (
        <p className="notice notice-now" role="status">
          {done.text} {done.record !== null && <a href={done.record.startsWith("md_") ? `#/medien/${done.record}` : `#/seiten/${done.record}`}>{done.record.startsWith("md_") ? "Datei öffnen" : "Seite öffnen"}</a>}
        </p>
      )}
      {problem !== null && (
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {problem}
        </p>
      )}
      {items === null && problem === null && <p className="hint" aria-busy="true">Der Papierkorb wird geladen …</p>}
      {items?.length === 0 && drafts.length === 0 && <p className="hint">Der Papierkorb ist leer.</p>}
      {drafts.length > 0 && (
        <ul className="pk-list" aria-label="Verworfene Entwürfe">
          {drafts.map((draft) => (
            <li className="pk-e" key={draft.id}>
              <span className="pk-text">
                <span className="pk-title">{draft.title ?? "Ohne Titel"}</span>
                <span className="hint">
                  {draft.created === undefined ? `Entwurf: ${Said.short(draft.what)}` : "Entwurf, war nie online"} · verworfen von dir, {When.said(draft.at)}
                </span>
              </span>
              <Press className="btn-sec" disabled={busy} aria-label={`Entwurf „${draft.title ?? "Ohne Titel"}“ zurückholen`} onPress={() => resume(draft)}>
                Zurückholen
              </Press>
            </li>
          ))}
        </ul>
      )}
      <ul className="pk-list" aria-label="Gelöscht">
        {items?.map((item) => (
          <li className="pk-e" key={item.record}>
            {item.thumbnail !== null && <img className="pk-pic" src={item.thumbnail} alt="" loading="lazy" />}
            <span className="pk-text">
              <span className="pk-title">{item.title}</span>
              <span className="hint">
                {KINDS[item.kind] ?? "Datei"}
                {item.path === undefined ? "" : ` ${PageTree.url(item.path)}`} · gelöscht von {item.who.name}, {When.said(item.at)}
              </span>
            </span>
            <Press className="btn-sec" disabled={busy} aria-label={`„${item.title}“ zurückholen`} onPress={() => ((item.below ?? 0) > 0 ? setAsked({ item, why: null, offers: [] }) : bringBack(item))}>
              Zurückholen
            </Press>
            {session.account.role === "admin" && (
              <button className="chipbtn" type="button" disabled={busy} aria-label={`„${item.title}“ endgültig löschen`} onClick={() => setErasing(item)}>
                Endgültig löschen
              </button>
            )}
          </li>
        ))}
      </ul>
      {erasing !== null && (
        <Modal title={`„${erasing.title}“ endgültig löschen?`} onClose={() => setErasing(null)}>
          <p className="rg-p">Das kann niemand zurücknehmen. In Sicherungskopien, bei Suchmaschinen und in Browsern kann noch eine Weile etwas davon liegen{erasing.kind === "page" ? "" : ", und was auf Seiten über die Datei stand, bleibt in deren Verlauf"}.</p>
          <div className="dlg-b">
            <Press className="btn-pri" disabled={busy} onPress={() => erase(erasing)}>
              Endgültig löschen
            </Press>
            <button className="btn-sm" type="button" onClick={() => setErasing(null)}>
              Abbrechen
            </button>
          </div>
        </Modal>
      )}
      {asked !== null && (
        <Modal title={`„${asked.item.title}“ zurückholen`} onClose={() => setAsked(null)}>
          {asked.why === null ? (
            <>
              <p className="rg-p">{asked.item.below === 1 ? "Darunter lag 1 Seite, die auch im Papierkorb ist." : `Darunter lagen ${asked.item.below ?? 0} Seiten, die auch im Papierkorb sind.`}</p>
              <div className="dlg-b">
                <Press className="btn-pri" disabled={busy} onPress={() => bringBack(asked.item, { below: true })}>
                  Alle zurückholen
                </Press>
                <Press className="btn-sec" disabled={busy} onPress={() => bringBack(asked.item)}>
                  Nur diese Seite
                </Press>
              </div>
            </>
          ) : (
            <>
              <p className="rg-p">So wie vorher geht es nicht. {asked.why}</p>
              <div className="dlg-b">
                {asked.offers.map((offer, index) => (
                  <Press className={index === 0 ? "btn-pri" : "btn-sec"} disabled={busy} key={offer.way} onPress={() => bringBack(asked.item, { way: offer.way })}>
                    {offerText(offer)}
                  </Press>
                ))}
                <button className="btn-sm" type="button" onClick={() => setAsked(null)}>
                  Abbrechen
                </button>
              </div>
            </>
          )}
        </Modal>
      )}
    </section>
  )
}

const state = (item: Api.Deleted, back: Extract<Api.BroughtBack, { readonly result: "live" | "draft" }>): string => {
  if (back.result === "draft") return "liegt jetzt in deinem Entwurf. Ergänze, was fehlt, und veröffentliche."
  // Its entries in lists came along, which visitors see at once.
  if (item.record.startsWith("md_")) return (back.pages ?? 0) > 0 ? "ist wieder da, auch auf der Website." : "ist wieder da."
  return back.status === "draft" ? "ist wieder da. Besucher sehen die Seite nicht, wie vorher." : "ist wieder online."
}
