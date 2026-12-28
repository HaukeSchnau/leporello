import { RegistryContext, useAtom, useAtomValue } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Atom from "effect/reactivity/Atom"
import * as Result from "effect/Result"
import * as Schema from "effect/Schema"
import { useContext, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { Editor } from "./Editor.ts"
import { Texts } from "./Texts.ts"

// Where a value that was just replaced still stands (src/Search/Leftovers.php): a deadline that moved in one place, with
// the others one press away. It says so once, and a person who meant only this place closes it.

const Answer = Schema.Struct({ left: Schema.Array(Schema.Struct({ said: Schema.String, places: Schema.Array(Texts.TextHit) })) })
type Left = (typeof Answer.Type)["left"]

/** The Publish it is about, kept while the person goes to one of the places and comes back. */
const aboutAtom = Atom.make<{ readonly page: string; readonly set: string } | null>(null).pipe(Atom.keepAlive)

/** How many places stand there before the person asks for the rest. */
const SHOWN = 4

export function Leftovers(props: { readonly page: string; readonly pages: ReadonlyArray<Api.PageSummary>; readonly site: Api.PageSummary | null; readonly controller: Editor.Controller }) {
  const { page, pages, site, controller } = props
  const registry = useContext(RegistryContext)
  const outcome = useAtomValue(Editor.outcomeAtom)
  const [about, setAbout] = useAtom(aboutAtom)
  const [left, setLeft] = useState<Left>([])
  useEffect(() => {
    if (outcome !== null) setAbout(outcome.kind === "published" ? { page, set: outcome.id } : null)
  }, [outcome, page, setAbout])
  const set = about?.page === page ? about.set : null
  useEffect(() => {
    setLeft([])
    if (set === null) return
    let here = true
    void Effect.runPromise(Effect.result(Api.send("GET", `pages/${page}/leftovers?set=${set}`).pipe(Effect.flatMap(Api.decode(Answer))))).then((result) => {
      if (here && Result.isSuccess(result)) setLeft(result.success.left)
    })
    return () => {
      here = false
    }
  }, [page, set])
  const called = (id: string) => (id === page ? "Auf dieser Seite" : ((id === Api.SITE ? site : pages.find((candidate) => candidate.id === id))?.title ?? "Ohne Titel"))
  return (
    <div className="lo-at" role="status">
      {left.length > 0 && (
        <section className="lo" aria-label="Steht noch woanders">
          {left.map((one) => (
            <Value key={one.said} said={one.said} places={one.places} called={called} onOpen={(place) => controller.openAt(place.page, place.field, Texts.aim(place.text), place.lang ?? null)} />
          ))}
          <button className="chipbtn lo-x" type="button" aria-label="Hinweis schließen" onClick={() => registry.set(aboutAtom, null)}>
            ×
          </button>
        </section>
      )}
    </div>
  )
}

function Value(props: Left[number] & { readonly called: (page: string) => string; readonly onOpen: (place: Texts.TextHit) => void }) {
  const { places } = props
  const [all, setAll] = useState(false)
  const rest = places.length - SHOWN
  return (
    <>
      <h2 className="lo-h">
        „{props.said}“ steht noch an {places.length === 1 ? "einer Stelle" : `${places.length} Stellen`}
      </h2>
      <ul>
        {(all ? places : places.slice(0, SHOWN)).map((place) => (
          <li key={`${place.page} ${place.field} ${place.lang ?? ""}`}>
            <button className="lo-a" type="button" onClick={() => props.onOpen(place)}>
              <span className="lo-n">{props.called(place.page)}</span>
              <span className="lo-t tg-ex">
                {place.text.map((part, i) => (i % 2 === 1 ? <mark key={i}>{part}</mark> : part))}
              </span>
              <span className="lo-go">Ändern</span>
            </button>
          </li>
        ))}
      </ul>
      {!all && rest > 0 && (
        <button className="more" type="button" onClick={() => setAll(true)}>
          {rest === 1 ? "1 weitere zeigen" : `${rest} weitere zeigen`}
        </button>
      )}
    </>
  )
}
