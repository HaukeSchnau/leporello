import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { useContext, useState } from "react"
import { Api } from "./Api.ts"
import { Draft } from "./Draft.ts"
import { Drafts } from "./Drafts.ts"
import { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { PlanButton } from "./Geplant.tsx"
import { Online } from "./Online.ts"
import { draftAge } from "./PageList.tsx"
import { Press } from "./Press.tsx"
import { Modal } from "./RichTextInput.tsx"
import { RevertButton } from "./Rueckgaengig.tsx"
import { Schedule } from "./Schedule.ts"
import { useShowWhyNot } from "./Scroll.ts"
import { labelAt, spokenAt } from "./Uebersetzung.tsx"
import { useComing } from "./UploadList.tsx"
import { Uploads } from "./Uploads.ts"
import { choiceAt } from "./VariantAndTone.tsx"
import { VerlaufButton } from "./Verlauf.tsx"
import { Visibility } from "./Visibility.ts"
import { SeeOnline } from "./Website.tsx"

// What the bar says and offers while a record is open: whether visitors see it now, and the one button that
// changes that (Online.ts).

const counted = (count: number): string => `${count} ${count === 1 ? "Änderung" : "Änderungen"}`

const SAVING = { saving: "Wird gespeichert …", failed: "Nicht gespeichert, neuer Versuch gleich", incomplete: "Noch nicht alles gespeichert", saved: "Gespeichert" } as const

/** Whether a draft exchanges its file for another version. */
const exchangesIn = ({ media, draft }: Editor.Editing): boolean => media !== null && !Draft.equal(draft.values["$file"], draft.before["$file"])

/** What the bar says right after an act, until the next edit. */
const happened = (outcome: Editor.Outcome, page: Api.PageSummary | undefined, media: boolean): string => {
  const site = page?.id === Api.SITE
  switch (outcome.kind) {
    case "published":
      return outcome.draft.draft.values["$status"] === "draft"
        ? "Nicht mehr online. Besucher sehen die Seite nicht."
        : `Veröffentlicht. ${outcome.draft.media?.uses.length === 0 ? "Die Datei steht noch auf keiner Seite." : exchangesIn(outcome.draft) ? "Die neue Fassung ist online." : media ? "Die Datei ist so online." : site ? "Alle Seiten zeigen es so." : "Die Seite ist online."}`
    case "offline":
      return "Nicht mehr online. Besucher sehen die Seite nicht."
    case "reverted":
      if (outcome.again) return "Wieder veröffentlicht. So ist es jetzt online."
      if (outcome.earlier) return "Zurückgenommen. So ist es jetzt online."
      return `Zurückgenommen. ${media ? "Die Datei ist" : site ? "Alle Seiten sind" : "Die Seite ist"} wieder wie vorher.`
  }
}

/** What the bar says while a press waits for the server. */
const DOING: Readonly<Record<Editor.Doing, string>> = {
  publish: "Wird veröffentlicht …",
  plan: "Wird geplant …",
  revert: "Wird zurückgenommen …",
  again: "Wird wieder veröffentlicht …",
  offline: "Wird von der Website genommen …",
  online: "Wird wieder online gestellt …",
  discard: "Wird verworfen …",
}

export function Status({ controller, title, page, editing }: { readonly controller: Editor.Controller; readonly title: string | null; readonly page: Api.PageSummary | undefined; readonly editing: Editor.Editing }) {
  const count = useAtomValue(Editor.countAtom)
  const waiting = useAtomValue(Editor.waitingAtom)
  const outcome = useAtomValue(Editor.outcomeAtom)
  const moved = useAtomValue(Editor.movedAtom)
  const revert = useAtomValue(Editor.revertAtom)
  const days = useAtomValue(Editor.daysAtom)
  const saving = useAtomValue(Editor.statusAtom)
  const canUndo = useAtomValue(Editor.canUndoAtom)
  const doing = useAtomValue(Editor.doingAtom)
  const undescribed = useAtomValue(Editor.undescribedCountAtom)
  const undescribedAt = useAtomValue(Editor.undescribedPathAtom)
  const obstacle = useAtomValue(Editor.obstacleAtom)
  const wants = useAtomValue(Editor.valueAtom("$status"))
  const deletes = useAtomValue(Editor.pageChangeAtom) === "delete"
  const media = editing.media !== null
  const scheduled = useAtomValue(Schedule.onOpenAtom).length > 0
  const showWhyNot = useShowWhyNot()
  // A new version on its way. What the draft held before must not go online in its place.
  const arriving = useAtomValue(Uploads.exchangingAtom(editing.page))
  const stand = Online.of({ live: editing.live, wants, waiting, deletes, moved: moved.length > 0, scheduled, unused: editing.media?.uses.length === 0 })
  // A draft that waits is none of what taking the Page offline did, so that stays on offer beside it.
  const done = revert === null && (count === 0 || outcome?.kind === "offline") ? outcome : null
  const [mark, says] = doing !== null ? ["edit", DOING[doing]] : arriving && editing.media?.uses.length !== 0 ? ["edit", Online.STILL_THE_OLD] : revert !== null ? ["conf", `${revert.again ? "Veröffentlichen" : "Zurücknehmen"} wartet auf deine Entscheidung`] : done !== null ? ["pub", happened(done, page, media)] : [stand.mark, stand.says]
  const coming = useComing(useAtomValue(Editor.recordAtom))
  // What is saved and what visitors see are two things, so the count stands with what is saved.
  // A colleague's draft does not go along, which the person hears before they publish.
  const others = [...new Set(useAtomValue(Drafts.besideAtom).map((draft) => draft.by))]
  const saved = coming !== null && (saving === "saved" || saving === "saving") ? coming : SAVING[saving]
  const counts = coming === null && saving === "saved" && waiting > 0 && !editing.created
  const hasDraft = count > 0 || editing.created

  return (
    <>
      <div className="bar-says">
        <div className="bar-status" data-state={mark} role="status">
          <i className="dot" aria-hidden="true" />
          <span>{says}</span>
          {(count > 0 || coming !== null || undescribed > 0) && (
            <small>
              {(count > 0 || coming !== null) && saved}
              {/* A phone has no room for more than that it is saved. The line about the colleague stands right below. */}
              {counts && <span className="bar-more">{`: ${counted(waiting)}${others.length === 0 ? "" : `, ohne die von ${others.join(" und ")}`}`}</span>}
              {days !== null && days > 0 && count > 0 && ` · ${draftAge(days)}`}
              {undescribed > 0 && undescribedAt !== null && (
                <span className="bar-photos">
                  {(count > 0 || coming !== null) && <span aria-hidden="true">{" · "}</span>}
                  <button className="chipbtn" type="button" onClick={() => controller.describe(undescribedAt)}>
                    {undescribed === 1 ? "1 Foto ohne Beschreibung" : `${undescribed} Fotos ohne Beschreibung`}
                  </button>
                </span>
              )}
            </small>
          )}
          {hasDraft && obstacle !== null && (
            <button className="bar-why chipbtn" type="button" onClick={() => controller.goTo(obstacle.path)}>
              „{obstacleLabel(editing, obstacle.path)}“ {obstacle.missing ? "fehlt noch" : "stimmt noch nicht"}
            </button>
          )}
        </div>
        {/* On the line that says what is saved, once nothing waits: it is there before a Publish, and comes with none. */}
        {!media && editing.page !== Api.SITE && count === 0 && coming === null && <SeeOnline page={page} path={editing.path} live={editing.live} />}
      </div>
      <div className="bar-acts">
        {/* First of all, so that it comes and goes without moving the others. Before it is online, the draft is dropped
            here, and after that, what was put online is taken back. */}
        {done?.kind === "published" && !done.draft.created ? <RevertButton published={done} title={title} controller={controller} /> : hasDraft && done?.kind !== "published" ? <Discard editing={editing} controller={controller} /> : <span className="btn-sec bar-room" aria-hidden="true" />}
        {done?.kind === "published" && done.draft.created ? (
          // A new Page goes off the Website and stays in the list: nothing anyone wrote is at stake.
          <TakeOffline controller={controller} below={undefined} className="btn-sec" />
        ) : done?.kind === "offline" ? (
          <Press className="btn-sec" onPress={() => controller.revert()}>
            Wieder online stellen
          </Press>
        ) : (
          <button className="btn-sec" type="button" onClick={controller.undo} disabled={!canUndo}>
            Schritt zurück
          </button>
        )}
        <VerlaufButton editing={editing} />
        <PlanButton disabled={!stand.ready || arriving || moved.length > 0} isReady={() => !controller.showObstacles()} />
        <Press className="btn-pub" running={doing === "publish"} onPress={() => void controller.publish().then(showWhyNot)} disabled={!stand.ready || arriving}>
          {media && stand.act === "delete" ? "Datei löschen" : Online.LABELS[stand.act]}
        </Press>
      </div>
    </>
  )
}

const DISCARD = "Änderungen verwerfen"

/** Drops the draft, wherever one is and however old it is, with one question. */
function Discard({ editing, controller }: { readonly editing: Editor.Editing; readonly controller: Editor.Controller }) {
  const [asking, setAsking] = useState(false)
  const waiting = Math.max(1, useAtomValue(Editor.waitingAtom))
  // On a Page that is online, "Entwurf" sounded like the whole of it.
  const what = editing.created ? "Entwurf verwerfen" : waiting === 1 ? "Änderung verwerfen" : DISCARD
  return (
    <>
      <button className="btn-sec btn-names" type="button" aria-haspopup="dialog" onClick={() => setAsking(true)}>
        {editing.created ? (
          what
        ) : (
          <span className="wide" data-other={DISCARD}>
            {what}
          </span>
        )}
      </button>
      {asking && (
        <Modal title={`${what}?`} onClose={() => setAsking(false)}>
          <p className="rg-p">
            {editing.created
              ? "Was du hier geschrieben hast, kommt in den Papierkorb. Online war es noch nicht."
              : `${waiting === 1 ? "Deine Änderung kommt" : `Deine ${waiting} Änderungen kommen`} in den Papierkorb. Online bleibt alles so, wie es ist.`}
          </p>
          <div className="dlg-b">
            <button
              className="btn-pri"
              type="button"
              onClick={() => {
                setAsking(false)
                void controller.discard()
              }}
            >
              Verwerfen
            </button>
            <button className="btn-sm" type="button" onClick={() => setAsking(false)}>
              Abbrechen
            </button>
          </div>
        </Modal>
      )}
    </>
  )
}

/** "Von der Website nehmen": now, or at a time the person says next. */
export function TakeOffline(props: { readonly controller: Editor.Controller; readonly below: string | undefined; readonly className?: string }) {
  const { controller } = props
  const registry = useContext(RegistryContext)
  const waiting = useAtomValue(Editor.waitingAtom)
  const [asking, setAsking] = useState(false)
  const showWhyNot = useShowWhyNot()
  const later = () => {
    setAsking(false)
    controller.planOffline()
    registry.set(Schedule.planningAtom, true)
    requestAnimationFrame(() => document.querySelector(".gpl-card")?.scrollIntoView({ block: "nearest" }))
  }
  return (
    <>
      <button className={props.className ?? "btn-sm"} type="button" aria-haspopup="dialog" onClick={() => setAsking(true)}>
        Von der Website nehmen
      </button>
      {asking && (
        <Modal title="Von der Website nehmen?" onClose={() => setAsking(false)}>
          <p className="rg-p">Besucher sehen die Seite dann nicht mehr. Du kannst sie weiter bearbeiten und jederzeit wieder veröffentlichen.</p>
          {props.below !== undefined && <p className="rg-p">{props.below}</p>}
          {waiting > 0 && <p className="rg-p">Dein Entwurf bleibt liegen.</p>}
          <div className="dlg-b">
            <button
              className="btn-pri"
              type="button"
              onClick={() => {
                setAsking(false)
                void controller.takeOffline().then(showWhyNot)
              }}
            >
              Jetzt von der Website nehmen
            </button>
            <button className="btn-sm" type="button" onClick={later}>
              Später von der Website nehmen
            </button>
            <button className="btn-sm" type="button" onClick={() => setAsking(false)}>
              Abbrechen
            </button>
          </div>
        </Modal>
      )}
    </>
  )
}

const KEYS: Readonly<Record<string, string>> = { $path: "Adresse", $page: "Seite", $sort: "Reihenfolge", $slug: "Adresse", $status: Visibility.QUESTION, $file: "Fassung", $media: "Datei" }

const FILE_FIELDS: Readonly<Record<string, string>> = { alt: "Beschreibung des Bildes", focus: "Ausschnitt des Fotos" }

/** A Field's label in the Formular, with its language when it is a Translation. */
const labelOf = (editing: Editor.Editing, field: string, lang: string | undefined, page?: string, at = labelAt) =>
  page !== undefined ? (FILE_FIELDS[field] ?? "Datei") : `${KEYS[field] ?? choiceAt(editing, field)?.label ?? at(editing, field)}${lang === undefined ? "" : ` (${lang})`}`

/** What a conflict calls the place it is at. */
export const conflictAt = (editing: Editor.Editing, field: string, lang: string | undefined, page?: string) => labelOf(editing, field, lang, page, spokenAt)

/** The name of the place an obstacle is at, whose path carries its language. */
const obstacleLabel = (editing: Editor.Editing, path: string) => {
  const translation = FieldPath.translation(path)
  if (translation !== undefined) return `${labelAt(editing, path)} (${translation.lang})`
  const colon = path.indexOf(":")
  return colon === -1 ? labelOf(editing, path, undefined) : labelOf(editing, path.slice(colon + 1), path.slice(0, colon))
}
