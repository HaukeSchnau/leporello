import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { useCallback, useContext, useEffect, useRef, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { Canvas } from "./Canvas.ts"
import { useNarrow } from "./Dock.tsx"
import { Draft } from "./Draft.ts"
import { Editor } from "./Editor.ts"
import { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"
import { Marks } from "./Marks.ts"
import { Panel } from "./Panel.ts"
import { Modal } from "./RichTextInput.tsx"
import { describe } from "./Rueckgaengig.tsx"
import { Versions } from "./Versions.ts"
import { When } from "./When.ts"

// Verlauf: the versions of the open Page or file in place of its form, and the one picked in the middle, with what
// differs from now marked. Bringing one back changes the draft alone.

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

const nameOf = (entry: Api.HistoryEntry) => (entry.at === null ? "Ältester Stand" : When.said(entry.at))

export function Verlauf({ editing, controller }: { readonly editing: Editor.Editing; readonly controller: Editor.Controller }) {
  const registry = useContext(RegistryContext)
  const narrow = useNarrow()
  const [entries, setEntries] = useState<ReadonlyArray<Api.HistoryEntry> | null>(null)
  const [more, setMore] = useState(false)
  const [newest, setNewest] = useState<number | null>(null)
  const [picked, setPicked] = useState<Api.HistoryEntry | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const heading = useRef<HTMLHeadingElement>(null)
  const { page } = editing
  const failed = useCallback((shown: string | Api.Unauthorized) => (typeof shown === "string" ? setProblem(shown) : Panel.signedOut(registry, shown)), [registry])

  useEffect(() => {
    let here = true
    void Attempt.run(
      Api.versions(page),
      (answer) => {
        if (!here) return
        setEntries(answer.versions)
        setMore(answer.more)
        setNewest(answer.newest)
        if (!narrow) setPicked((now) => now ?? answer.versions[0] ?? null)
      },
      failed,
    )
    return () => {
      here = false
    }
    // A Publish while it shows adds a version.
  }, [page, editing.draft.before, failed, narrow])
  useEffect(() => heading.current?.focus(), [])

  const close = () => {
    registry.set(Versions.shownAtom, false)
    document.getElementById("verlauf-button")?.focus()
  }
  const older = () =>
    Attempt.run(
      Api.versions(page, entries?.at(-1)?.seq),
      (answer) => {
        setEntries((now) => [...(now ?? []), ...answer.versions])
        setMore(answer.more)
      },
      failed,
    )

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
      {problem !== null && (
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {problem}
        </p>
      )}
      {entries === null && problem === null && <p className="hint" aria-busy="true">Der Verlauf wird geladen …</p>}
      {entries?.length === 0 && <p className="hint">Hier hat noch niemand etwas geändert.</p>}
      <ol className="vl-list">
        {entries?.map((entry) => (
          <li key={entry.seq}>
            <button className="vl-e" type="button" aria-current={picked?.seq === entry.seq ? "true" : undefined} onClick={() => setPicked(entry)}>
              <span className="vl-at">
                {nameOf(entry)}
                {entry.seq === newest && <span className="vl-now">Jetzt online</span>}
              </span>
              {entry.who !== null && <span className="vl-who">{entry.who.name}</span>}
              {entry.who !== null && <span className="vl-what">{entry.what}</span>}
            </button>
          </li>
        ))}
      </ol>
      {more && (
        <button className="btn-sm" type="button" onClick={() => void older()}>
          Ältere zeigen
        </button>
      )}
    </section>
  )

  return (
    <div className="ws ws-vl">
      {(!narrow || picked === null) && <div className="ws-card">{list}</div>}
      {picked !== null && newest !== null && <Fassung key={picked.seq} editing={editing} controller={controller} entry={picked} newest={newest} {...(narrow ? { onBack: () => setPicked(null) } : {})} />}
    </div>
  )
}

/** One version: what it says about itself, the way to bring it back, and the page or file as it was. */
function Fassung(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly entry: Api.HistoryEntry; readonly newest: number; readonly onBack?: () => void }) {
  const { editing, controller, entry, newest } = props
  const registry = useContext(RegistryContext)
  const library = useAtomValue(Library.libraryAtom)
  const [version, setVersion] = useState<Api.RecordVersion | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const [asking, setAsking] = useState(false)
  const { page } = editing
  useEffect(() => Library.load(registry), [registry])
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
  }, [page, entry.seq, registry])

  const isNow = entry.seq === newest
  const changes = version === null ? null : differencesIn(editing, version, library.kind === "loaded" ? library.files : [])
  const count = Draft.count(editing.draft)
  const bringBack = () => {
    if (version === null) return
    setAsking(false)
    registry.set(Versions.shownAtom, false)
    controller.bringBack(version, (lost) => ["Die Fassung liegt jetzt in deinem Entwurf. Online ändert sich erst etwas, wenn du veröffentlichst.", ...staysAway(version, lost)].join(" "))
    window.scrollTo({ top: 0 })
  }

  return (
    <div className="vl-page">
      <section className="card vl-about" aria-label="Diese Fassung">
        {props.onBack !== undefined && (
          <button className="btn-sm" type="button" onClick={props.onBack}>
            Zurück zum Verlauf
          </button>
        )}
        <p className="vl-title" role="status">
          {isNow ? "So ist es jetzt online" : `So war es ${entry.at === null ? "am Anfang" : `nach der Änderung ${entry.who === null ? "" : `von ${entry.who.name} `}(${When.said(entry.at)})`}`}
        </p>
        {problem !== null && (
          <p className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {problem}
          </p>
        )}
        {!isNow && changes !== null && version !== null && (
          <>
            {changes.length === 0 ? (
              <p className="hint">Der Inhalt ist derselbe wie jetzt.</p>
            ) : (
              <>
                <p className="hint">Anders als jetzt: {changes.join(", ")}.</p>
                {editing.media === null && (
                  <p className="hint">
                    <ins className="vl-then">Unterstrichen</ins> steht nur in dieser Fassung, <del className="vl-gone">durchgestrichen</del> nur jetzt online.
                  </p>
                )}
              </>
            )}
            {staysAway(version, []).map((sentence) => (
              <p className="hint" key={sentence}>
                {sentence}
              </p>
            ))}
            {(changes.length > 0 || count > 0) && (
              <button className="btn-pri" type="button" onClick={() => (count > 0 ? setAsking(true) : bringBack())}>
                Diese Fassung zurückholen
              </button>
            )}
          </>
        )}
      </section>
      {editing.media === null ? <Damals page={page} seq={entry.seq} newest={newest} /> : version?.kind === "media" && <Datei version={version} />}
      {asking && (
        <Modal title="Deinen Entwurf ersetzen?" onClose={() => setAsking(false)}>
          <p className="rg-p">
            In deinem Entwurf {count === 1 ? "steckt 1 Änderung, die" : `stecken ${count} Änderungen, die`} noch nicht online {count === 1 ? "ist" : "sind"}. Die alte Fassung kommt an ihre Stelle. Mit „Schritt zurück“ holst du sie wieder.
          </p>
          <div className="dlg-b">
            <button className="btn-pri" type="button" onClick={bringBack}>
              Entwurf ersetzen
            </button>
            <button className="btn-sm" type="button" onClick={() => setAsking(false)}>
              Abbrechen
            </button>
          </div>
        </Modal>
      )}
    </div>
  )
}

/** What bringing the version back would change online, by the names the panel has for it. */
const differencesIn = (editing: Editor.Editing, version: Api.RecordVersion, files: ReadonlyArray<Api.MediaFile>): ReadonlyArray<string> => {
  const then = Versions.differences(editing, version)
  return [...new Set(Draft.changesOf(then.draft).map((change) => describe(then, change, files)))]
}

const quoted = (names: ReadonlyArray<string>) => names.map((name) => `„${name}“`).join(", ")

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
  if (version.address || version.status) sentences.push(`${version.address && version.status ? "Adresse und Sichtbarkeit bleiben" : version.address ? "Die Adresse bleibt" : "Die Sichtbarkeit bleibt"}, wie jetzt.`)
  return sentences
}

/** The page as it was, in a frame like that of the preview, with what differs from now marked. */
function Damals({ page, seq, newest }: { readonly page: string; readonly seq: number; readonly newest: number }) {
  const lang = useAtomValue(Editor.languageAtom)
  const frame = useRef<HTMLIFrameElement>(null)
  const src = Api.versionUrl(page, seq, lang)
  useEffect(() => {
    let next = 0
    let here = true
    let observer: ResizeObserver | undefined
    const fit = () => frame.current !== null && Canvas.fit(frame.current)
    const inert = (event: Event) => event.preventDefault()
    const look = () => {
      const then = frame.current?.contentDocument
      if (then === null || then === undefined || then.readyState === "loading" || !then.URL.endsWith(src) || then.head === null) {
        next = requestAnimationFrame(look)
        return
      }
      // Links and forms stay inert: this is not the live Site.
      then.addEventListener("click", inert, { capture: true })
      fit()
      observer = new ResizeObserver(fit)
      for (const element of Canvas.measured(then)) observer.observe(element)
      if (seq === newest) return
      void fetch(Api.versionUrl(page, newest, lang), { credentials: "same-origin" }).then(async (answer) => {
        if (!answer.ok || !here) return
        Marks.draw(then, new DOMParser().parseFromString(await answer.text(), "text/html"))
        fit()
      })
    }
    look()
    window.addEventListener("resize", fit)
    return () => {
      here = false
      cancelAnimationFrame(next)
      observer?.disconnect()
      window.removeEventListener("resize", fit)
    }
  }, [src, page, seq, newest, lang])
  return (
    <div className="seite">
      <iframe ref={frame} className="seite-frame" title="Die Seite in dieser Fassung" src={src} sandbox={Canvas.sandbox()} />
    </div>
  )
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
