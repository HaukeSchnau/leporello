import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { type FormEvent, useContext, useEffect, useId, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { MomentBox, momentOf } from "./DateInput.tsx"
import { useNarrow } from "./Dock.tsx"
import { Editor } from "./Editor.ts"
import { Icon } from "./Icon.tsx"
import { Lines } from "./Kollegen.tsx"
import { Panel } from "./Panel.ts"
import { Press } from "./Press.tsx"
import { Route } from "./Route.ts"
import { Schedule } from "./Schedule.ts"
import { Typed } from "./Typed.ts"

// Scheduling: a draft gets a start and an optional end, and every scheduled change shows where it
// stands, on its own screen and on its Page. Conflicts show on every screen, so the next login sees them.

const labels: Readonly<Record<Schedule.State, string>> = { planned: "Geplant", warning: "Konflikt droht", conflict: "Konflikt", stuck: "Nicht online gegangen", missed: "Zeit verpasst", lost: "Geht nicht online", held: "Zurückgehalten" }

function Tag({ state }: { readonly state: Schedule.State }) {
  return (
    <span className="gpl-tag" data-kind={state}>
      <i className="gpl-mk" aria-hidden="true" /> {labels[state]}
    </span>
  )
}

const nameOf = (entry: Api.Scheduled) => entry.title ?? "Ohne Titel"

/** What happens when, or what did not. */
const sentence = (entry: Api.Scheduled): string => {
  const start = entry.start === null ? "" : Schedule.shown(entry.start)
  const end = entry.end === null ? "" : Schedule.shown(entry.end)
  const state = Schedule.stateOf(entry)
  if (state === "lost") {
    const isPast = entry.status !== "approved"
    const gone = `${entry.lost.map((name) => `„${name}“`).join(", ")} gibt es auf der Website nicht mehr`
    if (entry.kind === "revert") return `${isPast ? `Sollte am ${end}` : `Soll am ${end}`} wieder zurückgenommen werden. Das geht nicht mehr: ${gone}. Heb das Ende auf, dann bleibt alles online, wie es ist.`
    return `${isPast ? `Sollte am ${start} online gehen` : `Soll am ${start} online gehen`}. Das geht so nicht: ${gone}. Hol die Änderung ${
      entry.by === "assistant" ? "zurück zur Prüfung" : "in den Entwurf. Dort siehst du, was darin stand, und alles andere kannst du neu planen"
    }.`
  }
  if (state === "held") {
    const back = entry.kind === "revert"
    const what = entry.offline === true ? (back ? "wieder online kommen" : "von der Website gehen") : back ? "wieder zurückgenommen werden" : "online gehen"
    const why = `${entry.held} hat das geplant und darf inzwischen nicht mehr alles davon ändern.`
    if (entry.status === "approved") return `Soll am ${back ? end : start} ${what}, wird aber zurückgehalten: ${why} Gib es frei, wenn es dabei bleiben soll.`
    return `Sollte am ${back ? end : start} ${what} und wurde zurückgehalten: ${why} ${back ? "Wähl ein neues Ende, oder heb es auf, wenn alles so bleiben soll." : `Wähl eine neue Zeit, oder veröffentliche es gleich: Hol die Änderung dafür ${entry.by === "assistant" ? "zurück zur Prüfung" : "in den Entwurf"}.`}`
  }
  if (entry.offline === true && state !== "stuck") {
    if (entry.kind === "revert" && state !== "conflict" && state !== "missed") return `Ist nicht online und kommt am ${end} wieder.${state === "warning" ? " Jemand hat das inzwischen anders eingestellt. So bleibt am Ende alles, wie es ist." : ""}`
    if (entry.kind === "change" && (state === "planned" || state === "warning"))
      return `Ist ab ${start} nicht mehr online${entry.end === null ? "" : ` und kommt am ${end} wieder`}.${state === "warning" ? " Jemand hat dieselben Felder inzwischen geändert. So bleibt die Seite online." : ""}`
  }
  if (entry.kind === "revert") {
    if (state === "conflict") return `Sollte am ${end} wieder zurückgenommen werden. Jemand hat dieselben Felder inzwischen geändert, deshalb ist alles online geblieben, wie es war.`
    if (state === "stuck") return `Sollte am ${end} wieder zurückgenommen werden, das lässt sich aber nicht veröffentlichen.`
    if (state === "missed") return `Sollte am ${end} wieder zurückgenommen werden. Zu der Zeit wurde an der Technik der Website gearbeitet, deshalb ist alles online geblieben, wie es war. Wähl ein neues Ende, oder heb es auf, wenn alles so bleiben soll.`
    return `Ist online und wird am ${end} wieder zurückgenommen.${state === "warning" ? " Jemand hat dieselben Felder inzwischen geändert. So bleibt am Ende alles online, wie es ist." : ""}`
  }
  if (state === "conflict") return `Sollte am ${start} online gehen. Jemand hat dieselben Felder inzwischen geändert, deshalb ist nichts davon online gegangen.`
  if (state === "stuck") return `Sollte am ${start} online gehen, lässt sich aber nicht veröffentlichen. Hol die Änderung in den Entwurf und prüf sie dort.`
  if (state === "missed")
    return `Sollte am ${start} online gehen. Zu der Zeit wurde an der Technik der Website gearbeitet, deshalb ist nichts davon online gegangen. Wähl eine neue Zeit, oder veröffentliche es gleich: Hol die Änderung dafür ${entry.by === "assistant" ? "zurück zur Prüfung" : "in den Entwurf"}.`
  return `Geht am ${start} online${entry.end === null ? " und bleibt es" : ` und wird am ${end} wieder zurückgenommen`}.${state === "warning" ? " Jemand hat dieselben Felder inzwischen geändert. So geht die Änderung nicht online." : ""}`
}

/** Start and end on the Site's wall clock. A scheduled end alone has no start to set. */
function Times(props: {
  /** What tells this form from the same one elsewhere. */
  readonly name: string
  /** Whether the change takes a Page off the Website. */
  readonly offline?: boolean
  readonly start: string | null
  readonly end: string
  readonly submit: string
  readonly onSubmit: (start: string | null, end: string | null) => Promise<string | null>
  readonly onClose: () => void
}) {
  const zone = useAtomValue(Schedule.listAtom)?.zone
  const id = useId()
  const [start, setStart] = Typed.useTyped(`${props.name} beginn`, props.start)
  const [end, setEnd] = Typed.useTyped(`${props.name} ende`, props.end)
  const [problem, setProblem] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const submit = (event: FormEvent) => {
    event.preventDefault()
    const [from, until] = [start === null ? null : (momentOf(start) ?? undefined), start === null ? (momentOf(end) ?? undefined) : momentOf(end)]
    if (from === undefined || until === undefined) return setProblem("Bitte gib Datum und Uhrzeit an, zum Beispiel 11.02.2027 und 14:30.")
    setBusy(true)
    void props.onSubmit(from, until).then((refused) => {
      setBusy(false)
      setProblem(refused)
    })
  }
  return (
    <form className="gpl-times" onSubmit={submit}>
      <div className="gpl-fields">
        {start !== null && (
          <div className="fld">
            <label className="fld-l" htmlFor={`${id}-start`}>
              {props.offline === true ? "Nicht mehr online ab" : "Online ab"}
            </label>
            <MomentBox id={`${id}-start`} timeLabel="Uhrzeit zum Beginn" value={start} focused onChange={setStart} />
          </div>
        )}
        <div className="fld">
          <label className="fld-l" htmlFor={`${id}-end`}>
            {props.offline === true ? "Wieder online ab" : "Wieder zurück am"}
            {start === null ? "" : " (freiwillig)"}
          </label>
          <MomentBox id={`${id}-end`} timeLabel="Uhrzeit zum Ende" value={end} onChange={setEnd} />
        </div>
      </div>
      {zone !== undefined && <p className="gpl-hint">Es gilt die Uhr der Website: {zone}.</p>}
      {problem !== null && (
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {problem}
        </p>
      )}
      <div className="gpl-acts">
        <Press className="btn-pri" type="submit" running={busy}>
          {props.submit}
        </Press>
        <button className="btn-sec" type="button" onClick={props.onClose}>
          Abbrechen
        </button>
      </div>
    </form>
  )
}

function Entry(props: { readonly entry: Api.Scheduled; readonly controller: Editor.Controller; readonly csrf: string; readonly named: boolean }) {
  const { entry, csrf } = props
  const registry = useContext(RegistryContext)
  const [editing, setEditing] = useState(false)
  const [problem, setProblem] = useState<string | null>(null)
  const showing = Route.useShowing()
  const state = Schedule.stateOf(entry)
  const revert = entry.kind === "revert"
  const href = entry.record.startsWith("md_") ? `#/medien/${entry.record}` : `#/seiten/${entry.record}`

  const failed = (refused: string | Api.Unauthorized) => (typeof refused === "string" ? setProblem(refused) : Panel.signedOut(registry, refused))
  const move = async (start: string | null, end: string | null): Promise<string | null> => {
    let refusal: string | null = null
    await Attempt.run(
      Api.moveScheduled({ csrf, id: entry.id, before: { start: entry.start, end: entry.end }, start, end }),
      () => {
        setEditing(false)
        setProblem(null)
      },
      (refused) => {
        if (typeof refused === "string") refusal = refused
        else Panel.signedOut(registry, refused)
      },
    )
    void Schedule.refresh(registry)
    return refusal
  }
  const cancelEnd = () => move(entry.start, null).then(setProblem)
  const takeBack = () =>
    Attempt.run(
      Api.takeBackScheduled({ csrf, id: entry.id, rev: entry.rev }),
      ({ record }) => {
        void Schedule.refresh(registry)
        void Panel.refreshPages(registry)
        if (record === undefined || !showing.current) return
        const there = record.startsWith("md_") ? `#/medien/${record}` : `#/seiten/${record}`
        // The route opens another record; the one that is open needs a fresh look.
        if (window.location.hash === there) void props.controller.open(record)
        else window.location.hash = there
      },
      failed,
    )

  const takeBackLabel = entry.by === "assistant" && !revert ? "Zurück zur Prüfung" : entry.mine && !revert ? "Zurück in den Entwurf" : "In meinen Entwurf holen"
  // A scheduled end is no draft anyone wrote: only a conflict gives someone a reason to edit it.
  const canTakeBack = !revert || state !== "planned"
  return (
    <li className="gpl-entry">
      <Tag state={state} />
      {props.named && (
        <p className="gpl-name">
          <a href={href}>{nameOf(entry)}</a>
        </p>
      )}
      <p className="gpl-what">{sentence(entry)}</p>
      {/* A Page that comes or goes is all there is to say, and the sentence says it. */}
      {entry.offline !== true && entry.what.length > 0 && <Lines lines={entry.what} label={revert ? "Was dann auf der Website steht" : "Was online geht"} />}
      <p className="gpl-hint">
        {entry.changes === 1 ? "1 Änderung" : `${entry.changes} Änderungen`} {entry.by === "assistant" ? "von einem Assistenten" : entry.mine ? "von dir" : `von ${entry.name}`}
        {entry.note === null ? "" : `: ${entry.note}`}
      </p>
      {problem !== null && !editing && (
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {problem}
        </p>
      )}
      {editing ? (
        <Times name={`zeiten ${entry.id}`} start={entry.start} end={entry.end ?? ""} submit="Zeiten speichern" onSubmit={move} onClose={() => setEditing(false)} />
      ) : (
        <div className="gpl-acts">
          {state === "held" && entry.status === "approved" && (
            <Press className="btn-sm" onPress={() => move(entry.start, entry.end).then(setProblem)}>
              Freigeben
            </Press>
          )}
          {state !== "conflict" && state !== "lost" && (
            <button className="btn-sm" type="button" onClick={() => setEditing(true)}>
              {revert ? "Ende ändern" : "Zeiten ändern"}
            </button>
          )}
          {entry.end !== null && (revert || state === "planned" || state === "warning" || state === "stuck") && (
            <Press className="btn-sm" onPress={cancelEnd}>
              Ende aufheben
            </Press>
          )}
          {canTakeBack && (
            <Press className="btn-sm" onPress={takeBack}>
              {takeBackLabel}
            </Press>
          )}
        </div>
      )}
    </li>
  )
}

/** The screen that lists every scheduled change. */
export function Geplant(props: { readonly controller: Editor.Controller; readonly csrf: string }) {
  const schedule = useAtomValue(Schedule.listAtom)
  return (
    <section className="card" aria-label="Geplante Änderungen">
      <h1 className="card-t">Geplante Änderungen</h1>
      {schedule !== null && schedule.scheduled.length === 0 && (
        <p className="card-lead">Gerade ist nichts geplant. Bearbeite eine Seite und wähl „Später veröffentlichen“.</p>
      )}
      {schedule !== null && schedule.scheduled.length > 0 && (
        <ul className="gpl-list">
          {schedule.scheduled.map((entry) => (
            <Entry key={entry.id} entry={entry} controller={props.controller} csrf={props.csrf} named />
          ))}
        </ul>
      )}
    </section>
  )
}

/** On the open Page: the form that schedules its draft, and what is scheduled on it already. */
export function GeplantOnPage(props: { readonly controller: Editor.Controller; readonly csrf: string }) {
  const registry = useContext(RegistryContext)
  const planning = useAtomValue(Schedule.planningAtom)
  const entries = useAtomValue(Schedule.onOpenAtom)
  const count = useAtomValue(Editor.countAtom)
  const record = useAtomValue(Editor.recordAtom)
  const live = useAtomValue(Editor.liveAtom)
  const wants = useAtomValue(Editor.valueAtom("$status"))
  const offline = live !== "draft" && live !== null && wants === "draft"
  const lines = useDraftLines(planning)
  const close = () => {
    registry.set(Schedule.planningAtom, false)
    if (offline) props.controller.planOffline(false)
  }
  return (
    <>
      {planning && (count > 0 || live === "draft") && (
        <section className="card gpl-card" aria-label={offline ? "Später von der Website nehmen" : "Später veröffentlichen"}>
          <h2 className="card-t">{offline ? "Wann soll die Seite von der Website?" : live === "draft" ? "Wann soll die Seite wieder online gehen?" : "Wann sollen deine Änderungen online gehen?"}</h2>
          {!offline && lines.length > 0 && <Lines lines={lines} label="Was online geht" />}
          <Times name={`einplanen ${record}`} offline={offline} start="" end="" submit={offline ? "Später von der Website nehmen" : "Später veröffentlichen"} onSubmit={props.controller.publishLater} onClose={close} />
        </section>
      )}
      {entries.length > 0 && (
        <section className="card gpl-card" aria-label="Auf dieser Seite geplant">
          <ul className="gpl-list">
            {entries.map((entry) => (
              <Entry key={entry.id} entry={entry} controller={props.controller} csrf={props.csrf} named={false} />
            ))}
          </ul>
        </section>
      )}
    </>
  )
}

/** What the open draft would change online, as the server holds it, while `isAsked`. */
const useDraftLines = (isAsked: boolean): ReadonlyArray<string> => {
  const registry = useContext(RegistryContext)
  const open = useAtomValue(Editor.openAtom)
  const id = open.kind === "editing" ? open.draft.changeSet : null
  const saves = useAtomValue(Editor.savesAtom)
  const [lines, setLines] = useState<ReadonlyArray<string>>([])
  useEffect(() => {
    if (!isAsked || id === null) return setLines([])
    let here = true
    void Attempt.run(
      Api.teamDraft(id),
      ({ what }) => here && setLines(what),
      (failure) => typeof failure !== "string" && Panel.signedOut(registry, failure),
    )
    return () => {
      here = false
    }
  }, [registry, isAsked, id, saves])
  return lines
}

/** Opens the form that schedules the draft. */
export function PlanButton(props: { readonly disabled: boolean; /** Asked on a press: nothing is planned while something is missing, which this shows. */ readonly isReady: () => boolean }) {
  const registry = useContext(RegistryContext)
  const planning = useAtomValue(Schedule.planningAtom)
  const narrow = useNarrow()
  return (
    <button className="btn-sec btn-names" type="button" aria-label="Später veröffentlichen" aria-expanded={planning && !props.disabled} disabled={props.disabled} onClick={() => (planning || props.isReady()) && registry.update(Schedule.planningAtom, (open) => !open)}>
      {/* A phone has three of these side by side. */}
      {narrow ? "Später" : "Später veröffentlichen"}
    </button>
  )
}

/** The rail's way to the screen, with how many wait and how many need someone. */
export function GeplantLink(props: { readonly current: boolean }) {
  const scheduled = useAtomValue(Schedule.listAtom)?.scheduled ?? []
  const open = scheduled.filter((entry) => Schedule.stateOf(entry) !== "planned").length
  if (scheduled.length === 0) return null
  return (
    <ul>
      <li>
        <a className="ri" href="#/geplant" title="Geplante Änderungen" aria-current={props.current ? "page" : undefined}>
          <Icon name="clock" />
          <span className="ri-l">Geplante Änderungen</span>
          <small className="ri-draft gpl-tag" data-kind={open > 0 ? "conflict" : "planned"}>
            <i className="gpl-mk" aria-hidden="true" /> {open === 0 ? `${scheduled.length} geplant` : open === 1 ? "1 braucht dich" : `${open} brauchen dich`}
          </small>
        </a>
      </li>
    </ul>
  )
}

/** Keeps the list fresh, and says on every screen but the list's own what did not go as scheduled. */
export function GeplantNotice(props: { readonly quiet: boolean }) {
  const registry = useContext(RegistryContext)
  const scheduled = useAtomValue(Schedule.listAtom)?.scheduled ?? []
  useEffect(() => {
    const look = () => void Schedule.refresh(registry)
    look()
    window.addEventListener("focus", look)
    return () => window.removeEventListener("focus", look)
  }, [registry])
  if (props.quiet) return null
  return scheduled
    .filter((entry) => entry.status !== "approved" || entry.lost.length > 0 || entry.held !== undefined)
    .map((entry) => (
      <p className="notice gpl-notice" role="status" key={entry.id}>
        <Tag state={Schedule.stateOf(entry)} /> „{nameOf(entry)}“: {sentence(entry)}{" "}
        <a className="chipbtn" href="#/geplant">
          Ansehen
        </a>
      </p>
    ))
}
