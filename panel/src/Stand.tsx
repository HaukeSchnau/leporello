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
import { Modal } from "./RichTextInput.tsx"
import { RevertButton } from "./Rueckgaengig.tsx"
import { Schedule } from "./Schedule.ts"
import { useShowWhyNot } from "./Scroll.ts"
import { labelAt, spokenAt } from "./Uebersetzung.tsx"
import { useComing } from "./UploadList.tsx"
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
        : `Veröffentlicht. ${exchangesIn(outcome.draft) ? "Die neue Fassung ist online." : media ? "Die Datei ist so online." : site ? "Alle Seiten zeigen es so." : "Die Seite ist online."}`
    case "offline":
      return "Nicht mehr online. Besucher sehen die Seite nicht."
    case "reverted":
      if (outcome.earlier) return "Rückgängig gemacht. So ist es jetzt online."
      return `Rückgängig gemacht. ${media ? "Die Datei ist" : site ? "Alle Seiten sind" : "Die Seite ist"} wieder wie vorher.`
  }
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
  const obstacle = useAtomValue(Editor.obstacleAtom)
  const wants = useAtomValue(Editor.valueAtom("$status"))
  const deletes = useAtomValue(Editor.pageChangeAtom) === "delete"
  const media = editing.media !== null
  const scheduled = useAtomValue(Schedule.onOpenAtom).length > 0
  const showWhyNot = useShowWhyNot()
  const stand = Online.of({ live: editing.live, wants, waiting, deletes, moved: moved.length > 0, exchanges: exchangesIn(editing), scheduled })
  // Undo before Publish steps back through the draft; after it, "Rückgängig" takes the Publish back.
  // A draft that waits is none of what taking the Page offline did, so that stays on offer beside it.
  const done = revert === null && (count === 0 || (outcome?.kind === "offline" && !canUndo)) ? outcome : null
  const [mark, says] = revert !== null ? ["conf", "Rückgängig wartet auf deine Entscheidung"] : done !== null ? ["pub", happened(done, page, media)] : [stand.mark, stand.says]
  const coming = useComing(useAtomValue(Editor.recordAtom))
  // What is saved and what visitors see are two things, so the count stands with what is saved.
  // A colleague's draft does not go along, which the person hears before they publish.
  const others = [...new Set(useAtomValue(Drafts.besideAtom).map((draft) => draft.by))]
  const saved = coming !== null && (saving === "saved" || saving === "saving") ? coming : SAVING[saving]
  const counts = coming === null && saving === "saved" && waiting > 0 && !editing.created
  const hasDraft = count > 0 || editing.created

  return (
    <>
      <div className="bar-status" data-state={mark} role="status">
        <i className="dot" aria-hidden="true" />
        <span>{says}</span>
        {done?.kind === "published" && !media && <SeeOnline page={page} />}
        {(count > 0 || coming !== null) && (
          <small>
            {saved}
            {/* A phone has no room for more than that it is saved. The line about the colleague stands right below. */}
            {counts && <span className="bar-more">{`: ${counted(waiting)}${others.length === 0 ? "" : `, ohne die von ${others.join(" und ")}`}`}</span>}
            {days !== null && days > 0 && count > 0 && ` · ${draftAge(days)}`}
          </small>
        )}
        {hasDraft && obstacle !== null && (
          <button className="bar-why chipbtn" type="button" onClick={() => controller.goTo(obstacle.path)}>
            „{obstacleLabel(editing, obstacle.path)}“ {obstacle.missing ? "fehlt noch" : "stimmt noch nicht"}
          </button>
        )}
      </div>
      <div className="bar-acts">
        {done?.kind === "published" && done.draft.created ? (
          // A new Page goes off the Website and stays in the list: nothing anyone wrote is at stake.
          <TakeOffline controller={controller} below={undefined} className="btn-sec" />
        ) : done?.kind === "published" ? (
          <RevertButton published={done} title={title} controller={controller} />
        ) : done?.kind === "offline" ? (
          <button className="btn-sec" type="button" onClick={() => void controller.revert()}>
            Rückgängig machen
          </button>
        ) : (
          <button className="btn-sec" type="button" onClick={controller.undo} disabled={!canUndo}>
            Schritt zurück
          </button>
        )}
        {hasDraft && <Discard editing={editing} controller={controller} />}
        <VerlaufButton editing={editing} />
        <PlanButton disabled={!stand.ready || moved.length > 0} isReady={() => !controller.showObstacles()} />
        <button className="btn-pub" type="button" onClick={() => void controller.publish().then(showWhyNot)} disabled={!stand.ready}>
          {media && stand.act === "delete" ? "Datei löschen" : Online.LABELS[stand.act]}
        </button>
      </div>
    </>
  )
}

/** Drops the draft, wherever one is and however old it is, with one question. */
function Discard({ editing, controller }: { readonly editing: Editor.Editing; readonly controller: Editor.Controller }) {
  const [asking, setAsking] = useState(false)
  const waiting = useAtomValue(Editor.countAtom)
  // On a Page that is online, "Entwurf" sounded like the whole of it.
  const what = editing.created ? "Entwurf verwerfen" : waiting === 1 ? "Änderung verwerfen" : "Änderungen verwerfen"
  return (
    <>
      <button className="btn-sec btn-names" type="button" aria-haspopup="dialog" onClick={() => setAsking(true)}>
        {what}
      </button>
      {asking && (
        <Modal title={`${what}?`} onClose={() => setAsking(false)}>
          <p className="rg-p">
            {editing.created
              ? "Was du hier geschrieben hast, verschwindet. Online war es noch nicht."
              : `${waiting === 1 ? "Deine Änderung verschwindet" : `Deine ${waiting} Änderungen verschwinden`}. Online bleibt alles so, wie es ist.`}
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
              Später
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

/** A Field's label in the Formular, with its language when it is a Translation. */
const labelOf = (editing: Editor.Editing, field: string, lang: string | undefined, page?: string, at = labelAt) =>
  page !== undefined ? (field === "alt" ? "Beschreibung des Bildes" : "Datei") : `${KEYS[field] ?? choiceAt(editing, field)?.label ?? at(editing, field)}${lang === undefined ? "" : ` (${lang})`}`

/** What a conflict calls the place it is at. */
export const conflictAt = (editing: Editor.Editing, field: string, lang: string | undefined, page?: string) => labelOf(editing, field, lang, page, spokenAt)

/** The name of the place an obstacle is at, whose path carries its language. */
const obstacleLabel = (editing: Editor.Editing, path: string) => {
  const translation = FieldPath.translation(path)
  if (translation !== undefined) return `${labelAt(editing, path)} (${translation.lang})`
  const colon = path.indexOf(":")
  return colon === -1 ? labelOf(editing, path, undefined) : labelOf(editing, path.slice(colon + 1), path.slice(0, colon))
}
