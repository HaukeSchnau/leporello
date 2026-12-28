import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { useCallback, useContext, useEffect, useRef, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { useNarrow } from "./Dock.tsx"
import { Draft } from "./Draft.ts"
import { Editor } from "./Editor.ts"
import { Kind } from "./Kind.ts"
import { Lines, WritesHere } from "./Kollegen.tsx"
import { Panel } from "./Panel.ts"
import { People } from "./People.ts"
import { Press } from "./Press.tsx"
import { Modal } from "./RichTextInput.tsx"
import { UndoQuestion } from "./Rueckgaengig.tsx"
import { Said } from "./Said.ts"
import { useShowWhyNot } from "./Scroll.ts"
import { Vergleich } from "./Vergleich.tsx"
import { Versions } from "./Versions.ts"
import { When } from "./When.ts"

// Verlauf: who changed what on the open Page or file, in place of its form, and the one picked in the middle with the
// page as it was after it. One change can be taken back alone, which visitors see at once, or a whole version brought
// back into the draft.

/** In the bar beside "Veröffentlichen". A Page that was never online has no history. */
export function VerlaufButton({ editing }: { readonly editing: Editor.Editing }) {
  const registry = useContext(RegistryContext)
  const shown = useAtomValue(Versions.shownAtom)
  if (editing.created) return null
  return (
    <button className="btn-sec btn-names" type="button" id="verlauf-button" aria-pressed={shown} onClick={() => registry.set(Versions.shownAtom, !shown)}>
      Verlauf
    </button>
  )
}

const nameOf = (entry: Api.VersionEntry) => (entry.at === null ? "Älteste Fassung" : When.said(entry.at))
/** What the button at an entry says it takes back: that entry, not the Page. */
const takesBack = (entry: Api.VersionEntry) => (entry.what.length === 1 ? "Diese Änderung zurücknehmen" : "Diese Änderungen zurücknehmen")
const byOf = (entry: Api.VersionEntry) => (entry.who === null ? "" : People.whose({ ...entry, who: entry.who }))

export function Verlauf({ editing, controller, at }: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; /** The entry to start at. */ readonly at: number | null }) {
  const registry = useContext(RegistryContext)
  const narrow = useNarrow()
  const [entries, setEntries] = useState<ReadonlyArray<Api.VersionEntry> | null>(null)
  const [more, setMore] = useState(false)
  const [newest, setNewest] = useState<number | null>(null)
  const [picked, setPicked] = useState<Api.VersionEntry | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const heading = useRef<HTMLHeadingElement>(null)
  const known = useRef<number | null>(null)
  const { page } = editing
  const failed = useCallback((shown: string | Api.Unauthorized) => (typeof shown === "string" ? setProblem(shown) : Panel.signedOut(registry, shown)), [registry])

  useEffect(() => {
    let here = true
    void Attempt.run(
      Api.versions(page, at === null || known.current !== null ? undefined : at + 1),
      (answer) => {
        if (!here) return
        // What was asked for may lie further back than the newest thirty.
        const start = at === null || known.current !== null ? undefined : answer.versions.find((entry) => entry.seq === at)
        setEntries(answer.versions)
        setMore(answer.more)
        setNewest(answer.newest)
        // The person put something online from here: that is what they look at next. What a colleague did takes nothing from the screen.
        const isNewer = known.current !== null && known.current !== answer.newest && registry.get(Editor.outcomeAtom) !== null
        // Until then, the entry it knew stays the one to compare with: the outcome may be heard of after the entry.
        if (known.current === null || isNewer) known.current = answer.newest ?? 0
        if (isNewer) heading.current?.scrollIntoView({ block: "nearest" })
        // Whoever went back to the list on a phone meanwhile stays there.
        setPicked((now) => (narrow && now === null ? (start ?? null) : ((isNewer ? null : now) ?? start ?? answer.versions[0] ?? null)))
      },
      failed,
    )
    return () => {
      here = false
    }
    // A Publish while it shows adds a version.
  }, [page, at, editing.draft.before, editing.outcome, failed, narrow, registry])
  useEffect(() => heading.current?.focus(), [])

  const close = useCallback(() => {
    registry.set(Versions.shownAtom, false)
    document.getElementById("verlauf-button")?.focus()
  }, [registry])
  useEffect(() => {
    // An open dialog takes the key for itself.
    const onKey = (event: KeyboardEvent) => event.key === "Escape" && !event.defaultPrevented && document.querySelector("dialog[open]") === null && close()
    window.addEventListener("keydown", onKey)
    return () => window.removeEventListener("keydown", onKey)
  }, [close])
  const older = () =>
    Attempt.run(
      Api.versions(page, entries?.at(-1)?.seq),
      (answer) => {
        setEntries((now) => [...(now ?? []), ...answer.versions])
        setMore(answer.more)
      },
      failed,
    )
  const isAll = entries === null || newest === null || entries[0]?.seq === newest || entries[0]?.seq === 0

  const list = (
    <section className="card vl" aria-labelledby="verlauf-h">
      <header className="vl-h">
        <h2 className="card-t" id="verlauf-h" ref={heading} tabIndex={-1}>
          Verlauf
        </h2>
        <button className="btn-sm" type="button" onClick={close}>
          Schließen
        </button>
      </header>
      <WritesHere />
      {problem !== null && (
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {problem}
        </p>
      )}
      {entries === null && problem === null && <p className="hint" aria-busy="true">Der Verlauf wird geladen …</p>}
      {entries?.length === 0 && <p className="hint">Hier hat noch niemand etwas geändert.</p>}
      {!isAll && (
        <Press className="btn-sm" onPress={() => Attempt.run(Api.versions(page), (answer) => (setEntries(answer.versions), setMore(answer.more)), failed)}>
          Neuere zeigen
        </Press>
      )}
      <ol className="vl-list">
        {entries?.map((entry) => (
          <li key={entry.seq}>
            <button className="vl-e" type="button" aria-current={picked?.seq === entry.seq ? "true" : undefined} onClick={() => setPicked(entry)}>
              <span className="vl-at">
                {nameOf(entry)}
                {entry.seq === newest && <span className="vl-now">Jetzt online</span>}
              </span>
              {entry.who !== null && <span className="vl-who">{byOf(entry)}</span>}
              {entry.who !== null && <span className="vl-what">{Said.short(entry.what, 2)}</span>}
            </button>
          </li>
        ))}
      </ol>
      {more && (
        <Press className="btn-sm" onPress={() => older()}>
          Ältere zeigen
        </Press>
      )}
    </section>
  )

  return (
    <div className="ws ws-vl">
      {(!narrow || picked === null) && <div className="ws-card">{list}</div>}
      {picked !== null && newest !== null && <Stand key={picked.seq} editing={editing} controller={controller} entry={picked} newest={newest} {...(narrow ? { onBack: () => setPicked(null) } : {})} />}
    </div>
  )
}

/** One entry: what it changed, the way to take that back, and the page or file as it was after it, with the way to bring all of that back. */
function Stand(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly entry: Api.VersionEntry; readonly newest: number; readonly onBack?: () => void }) {
  const { editing, controller, entry, newest } = props
  const registry = useContext(RegistryContext)
  const lang = useAtomValue(Editor.languageAtom)
  const [version, setVersion] = useState<Api.RecordVersion | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const [asking, setAsking] = useState<"replace" | "undo" | null>(null)
  const showWhyNot = useShowWhyNot()
  // What of the version could not come along, once it is in the draft.
  const [brought, setBrought] = useState<ReadonlyArray<string> | null>(null)
  const { page } = editing
  useEffect(() => {
    let here = true
    void Attempt.run(
      Api.version(page, entry.seq),
      (answer) => here && setVersion(answer),
      (shown) => {
        if (!here) return
        if (typeof shown === "string") setProblem(shown)
        else Panel.signedOut(registry, shown)
      },
    )
    return () => {
      here = false
    }
  }, [page, entry.seq, newest, registry])

  const isNow = entry.seq === newest
  const count = Draft.count(editing.draft)
  const bringBack = () => {
    if (version === null) return
    setAsking(null)
    setBrought(controller.bringBack(version))
  }
  const publish = async () => {
    await controller.publish()
    showWhyNot()
  }

  return (
    <div className="vl-page">
      <section className="card vl-about" aria-label="Diese Veröffentlichung">
        {props.onBack !== undefined && (
          <button className="btn-sm" type="button" onClick={props.onBack}>
            Zurück zum Verlauf
          </button>
        )}
        <h3 className="vl-title">{entry.at === null ? "Älteste Fassung" : `${byOf(entry)}, ${When.said(entry.at)}`}</h3>
        {entry.at !== null && <Lines lines={entry.what} label="Was geändert wurde" />}
        {problem !== null && (
          <p className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {problem}
          </p>
        )}
        {brought === null ? (
          <>
            <div className="vl-acts">
              {entry.undo === "can" && (
                <button className={entry.undoes === true ? "btn-sec" : "btn-pri"} type="button" aria-haspopup="dialog" onClick={() => setAsking("undo")}>
                  {entry.undoes === true ? "Doch wieder veröffentlichen" : takesBack(entry)}
                </button>
              )}
              {!isNow && version !== null && version.what.length > 0 && (
                <button className="btn-sec" type="button" {...(count > 0 ? { "aria-haspopup": "dialog" } : {})} onClick={() => (count > 0 ? setAsking("replace") : bringBack())}>
                  Diese Fassung zurückholen
                </button>
              )}
            </div>
            {entry.undo === "done" && <p className="hint">Das ist schon zurückgenommen.</p>}
            {isNow ? (
              <p className="hint">So ist es jetzt online.</p>
            ) : (
              version !== null && (
                <>
                  <p className="hint">
                    {entry.at === null ? "So war es zuerst." : "So war es danach."}
                    {version.what.length === 0 && (isOther(version) ? " Der Text ist derselbe wie jetzt." : " Der Inhalt ist derselbe wie jetzt.")}
                    {version.what.length > 0 && editing.media === null && (
                      <>
                        {" "}
                        <ins className="vl-then">Unterstrichen</ins> steht nur in dieser Fassung, <del className="vl-gone">durchgestrichen</del> nur jetzt online.
                      </>
                    )}
                  </p>
                  {staysAway(version, []).map((sentence) => (
                    <p className="hint" key={sentence}>
                      {sentence}
                    </p>
                  ))}
                </>
              )
            )}
          </>
        ) : (
          <>
            <p className="vl-brought" role="status">
              Diese Fassung liegt jetzt in deinem Entwurf. Besucher sehen sie, sobald du veröffentlichst.
            </p>
            {version !== null &&
              staysAway(version, brought).map((sentence) => (
                <p className="hint" key={sentence}>
                  {sentence}
                </p>
              ))}
            <div className="vl-acts">
              <Press className="btn-pri" disabled={count === 0} onPress={publish}>
                Veröffentlichen
              </Press>
              <button
                className="btn-sec"
                type="button"
                onClick={() => {
                  registry.set(Versions.shownAtom, false)
                  window.scrollTo({ top: 0 })
                }}
              >
                Weiter bearbeiten
              </button>
            </div>
          </>
        )}
      </section>
      {editing.media === null ? (
        <Vergleich src={Api.versionUrl(page, entry.seq, lang)} online={isNow ? null : Api.versionUrl(page, newest, lang)} only="Nur in dieser Fassung" gone="Nur jetzt online" title="Die Seite in dieser Fassung" />
      ) : (
        version?.kind === "media" && <Datei version={version} />
      )}
      {asking === "undo" && entry.id !== null && <UndoQuestion name={entry.undoes === true ? "Doch wieder veröffentlichen" : takesBack(entry)} record={page} id={entry.id} alone again={entry.undoes === true} controller={controller} onClose={() => setAsking(null)} />}
      {asking === "replace" && (
        <Modal title="Deinen Entwurf ersetzen?" onClose={() => setAsking(null)}>
          <p className="rg-p">Danach steht in deinem Entwurf:</p>
          {version !== null && <Lines lines={version.what} label="Was danach in deinem Entwurf steht" />}
          <p className="rg-p">
            Jetzt {count === 1 ? "steckt darin 1 Änderung, die" : `stecken darin ${count} Änderungen, die`} noch nicht online {count === 1 ? "ist" : "sind"} und dann {count === 1 ? "verschwindet" : "verschwinden"}. Mit „Schritt zurück“ holst du sie wieder.
          </p>
          <div className="dlg-b">
            <button className="btn-pri" type="button" onClick={bringBack}>
              Entwurf ersetzen
            </button>
            <button className="btn-sm" type="button" onClick={() => setAsking(null)}>
              Abbrechen
            </button>
          </div>
        </Modal>
      )}
    </div>
  )
}

const quoted = (names: ReadonlyArray<string>) => names.map((name) => `„${name}“`).join(", ")

/** Whether something a visitor meets was other in a version, though it holds the same text: who saw the Page where, or what its photos say. */
const isOther = (version: Api.RecordVersion): boolean => version.kind === "page" && (version.photos > 0 || version.address || version.status)

/** What of a version doesn't come back with it, a sentence each. */
const staysAway = (version: Api.RecordVersion, lost: ReadonlyArray<string>): ReadonlyArray<string> => {
  const sentences: Array<string> = []
  if (lost.length > 0) sentences.push(`${quoted(lost)} gibt es auf der Website nicht mehr und kommt nicht mit.`)
  if (version.kind === "media") return version.kept ? sentences : [...sentences, "Die Datei selbst ist von damals nicht mehr da. Zurück kommen nur ihre Angaben."]
  for (const { record, title, trash } of version.gone) {
    const file = record.startsWith("md_")
    const name = title === null ? (file ? "Eine Datei" : "Eine verlinkte Seite") : `${file ? "Die Datei" : "Die verlinkte Seite"} „${title}“`
    sentences.push(`${name} ist gelöscht${file ? " und fehlt dann" : ""}.${trash ? " Du kannst sie vorher aus dem Papierkorb holen." : ""}`)
  }
  if (version.photos > 0) sentences.push(`${version.photos === 1 ? "Ein Foto hatte" : `${version.photos} Fotos hatten`} noch eine andere Beschreibung oder keine. Die Beschreibung bleibt, wie sie jetzt ist.`)
  if (version.address || version.status) sentences.push(`${version.address && version.status ? "Adresse und Sichtbarkeit bleiben" : version.address ? "Die Adresse bleibt" : "Die Sichtbarkeit bleibt"}, wie jetzt.`)
  return sentences
}

function Datei({ version }: { readonly version: Extract<Api.RecordVersion, { readonly kind: "media" }> }) {
  if (version.url === undefined) return null
  return (
    <figure className="card media-view">
      {Kind.of(version.record.file.type) === "image" ? (
        <img src={version.url} alt="" />
      ) : (
        <a className="btn-sm" href={version.url} target="_blank" rel="noreferrer">
          Datei öffnen
        </a>
      )}
      <figcaption className="hint">{Kind.measures(version.record.file)}</figcaption>
    </figure>
  )
}
