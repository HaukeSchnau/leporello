import { RegistryContext, useAtomValue } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import { useContext, useEffect, useRef, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { Editor } from "./Editor.ts"
import { Panel } from "./Panel.ts"
import { Press } from "./Press.tsx"
import { Problem } from "./Problem.tsx"
import { Showing } from "./Showing.ts"

/** How many of the team a sentence names before it counts the rest. */
const NAMED = 5

const AND = new Intl.ListFormat("de")

const named = (team: ReadonlyArray<string>) => AND.format(team.length > NAMED + 1 ? [...team.slice(0, NAMED), `${team.length - NAMED} weitere aus deinem Team`] : team)

/** Lets someone read the editor's draft of the open Page before it is online. */
export function Teilen(props: { readonly page: string; readonly csrf: string }) {
  // Only a draft the server holds can be shared; the first autosave may still be on its way.
  const hasDraft = useAtomValue(Editor.heldAtom)
  if (!hasDraft) return null
  return <PreviewLinks record={props.page} csrf={props.csrf} what="den Entwurf" />
}

type Said =
  | { readonly kind: "link"; readonly link: Api.PreviewLink; readonly isCopied: boolean; readonly team: ReadonlyArray<string> }
  | { readonly kind: "ended" }

/**
 * One press makes the preview link of an unpublished Change set, a Page's draft or a Proposal, copies it, and says who
 * can read it now and until when: whoever has it, without logging in, and who of the team finds it without one. The next
 * press hands out the same link, as long as it lives.
 */
export function PreviewLinks(props: {
  /** The Page whose draft it is, or the Proposal. */
  readonly record: string
  readonly csrf: string
  /** What the link lets someone read, as the sentence says it. */
  readonly what: string
}) {
  const { record: page, csrf } = props
  const registry = useContext(RegistryContext)
  const [said, setSaid] = useState<Said | null>(null)
  const [problem, setProblem] = useState<string | null>(null)

  /** What the server answers, or null once the person has been told why it doesn't. */
  const ask = async <A,>(effect: Effect.Effect<A, Attempt.Failure>): Promise<A | null> => {
    let answer: A | null = null
    await Attempt.run(
      effect,
      (value) => {
        answer = value
      },
      (failure) => (typeof failure === "string" ? setProblem(failure) : Panel.signedOut(registry, failure)),
    )
    return answer
  }

  const show = async () => {
    setProblem(null)
    const asked = ask(
      Effect.gen(function* () {
        const { links, team } = yield* Api.previewLinks(page)
        return { link: Showing.reusable(links, Date.now()) ?? (yield* Api.createPreviewLink({ csrf, page })), team: team ?? [] }
      }),
    )
    const isCopied = await Showing.copy(asked.then((now) => now?.link.url ?? Promise.reject(new Error("There is no link."))))
    const now = await asked
    if (now !== null) setSaid({ kind: "link", ...now, isCopied })
  }

  const end = async () => {
    setProblem(null)
    // Every one there is, since the person can't tell them apart.
    const ended = await ask(Api.previewLinks(page).pipe(Effect.flatMap(({ links }) => Effect.forEach(links, ({ id }) => Api.revokePreviewLink({ csrf, page, id })))))
    if (ended !== null) setSaid({ kind: "ended" })
  }

  return (
    <section className="teilen" aria-label="Jemandem zeigen">
      <div className="teilen-row">
        <Press className="btn-sm" onPress={show}>
          Jemandem zeigen
        </Press>
      </div>
      {(said !== null || problem !== null) && (
        <div className="teilen-new">
          <Problem problem={problem} />
          {said?.kind === "ended" && <p role="status">Der Link gilt nicht mehr.</p>}
          {said?.kind === "link" && !said.isCopied && <ByHand url={said.link.url ?? ""} />}
          {said?.kind === "link" && (
            <p role="status">
              {said.isCopied && "Kopiert. "}Wer den Link hat, liest {props.what} ohne Anmeldung, immer so, wie er gerade ist, bis {Showing.lastDay(said.link)}.
              {said.team.length > 0 && ` ${named(said.team)} ${said.team.length === 1 ? "sieht" : "sehen"} ihn auch ohne Link, auf der Startseite.`}{" "}
              <Press className="chipbtn" onPress={end}>
                Link beenden
              </Press>
            </p>
          )}
        </div>
      )}
    </section>
  )
}

/** The link where the browser keeps the clipboard to itself, marked, so that one key copies it. */
function ByHand({ url }: { readonly url: string }) {
  const box = useRef<HTMLInputElement>(null)
  useEffect(() => box.current?.select(), [url])
  return (
    <label className="fld">
      <span className="fld-l">Der Browser lässt das Kopieren nicht zu. Kopier den Link von hier:</span>
      <input ref={box} className="in" readOnly value={url} onFocus={(event) => event.currentTarget.select()} />
    </label>
  )
}
