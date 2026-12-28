import { RegistryContext, useAtomValue } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { type FormEvent, type ReactNode, useContext, useId, useState } from "react"
import { Api } from "./Api.ts"
import { Areas } from "./Areas.ts"
import { Beginning } from "./Beginning.ts"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { Here } from "./Here.ts"
import { PagePicker } from "./PagePicker.tsx"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import { Press } from "./Press.tsx"
import { Route } from "./Route.ts"
import { Typed } from "./Typed.ts"
import { Worded } from "./Worded.tsx"

/** Says a refusal that is about the address, which the panel makes itself and so tries another. */
const isTaken = (problem: Api.Problem) => problem.field === "$path" && problem.code !== "wrongPlace"

/**
 * A new Page: a title, and one is writing. It starts as an entry of its Area, or in the section the person started it from or was
 * in last, as the kind of Page there is there. That section is named and another one press away. Its address makes itself. Creating it starts the editor's editing Change set, and the Page goes live
 * with its first Publish.
 */
export function NewPage(props: { readonly session: Api.Session; readonly dump: Dump.Shape; readonly pages: ReadonlyArray<Api.PageSummary>; readonly area: Areas.Area | undefined; /** The path of the section the person starts it from, null when they said none. */ readonly under: string | null }) {
  const { dump, pages, area } = props
  const registry = useContext(RegistryContext)
  const id = useId()
  const here = useAtomValue(Here.placeAtom)
  const at = props.under ?? here
  const form = area?.name ?? `neue-seite ${props.under ?? ""}`
  /** Where the person wants it, once they chose: a path, or "/" for the top level. */
  const [chosen, setPlace] = Typed.useTyped(`${form} ort`, "")
  const place = chosen === "/" ? null : chosen
  const start = area !== undefined ? { template: area.name, under: Beginning.placeOf(dump, pages, area.name, null) } : chosen === "" ? Beginning.beside(dump, pages, at) : Beginning.moved(dump, pages, Beginning.beside(dump, pages, at), place)
  const templates = area === undefined ? Beginning.templates(dump, pages, start?.template) : []
  const [wanted, setTemplate] = Typed.useTyped(`${form} vorlage`, "")
  // An update may have removed the one chosen before the login.
  const template = templates.some(([name]) => name === wanted) ? wanted : (start?.template ?? "")
  const under = template === start?.template ? start.under : Beginning.placeOf(dump, pages, template, start?.under ?? null)
  const places = PageTree.places(pages, dump.templates[template]?.under)
  const [title, setTitle] = Typed.useTyped(`${form} titel`, "")
  const [problem, setProblem] = useState<{ readonly at: "title" | "form"; readonly text: string } | null>(null)
  const [busy, setBusy] = useState(false)
  const showing = Route.useShowing()
  const kind = dump.templates[template]
  const hasTitle = kind?.fields.some((field) => field.name === "title") ?? false

  const create = async (slug: string, tries: number): Promise<void> => {
    const result = await Effect.runPromise(
      Effect.result(Api.createPage({ csrf: props.session.csrf, template, path: PageTree.join(under, slug), fields: hasTitle ? { title: title.trim() } : {} })),
    )
    if (Result.isSuccess(result)) {
      await Panel.refreshPages(registry)
      if (!showing.current) return
      const first = Beginning.firstField(kind)
      if (first !== undefined) registry.set(Editor.focusAtom, first)
      window.location.hash = `#/seiten/${result.success}`
      return
    }
    switch (result.failure._tag) {
      case "Api.Unauthorized":
        return Panel.signedOut(registry, result.failure)
      case "Api.Invalid": {
        const { problems } = result.failure
        // A colleague's Page may have the address since the list was read.
        if (tries > 0 && problems.length > 0 && problems.every(isTaken)) return create(PageTree.nextSlug(slug), tries - 1)
        const text = problems.map((found) => Api.problemText(found)).join(" ")
        return setProblem({ at: problems.every((found) => found.field === "title") ? "title" : "form", text })
      }
      case "Api.Refused":
        return setProblem({ at: "form", text: result.failure.message })
      case "Api.Stale":
      case "Api.Conflicted":
      case "Api.Offline":
        return setProblem({ at: "form", text: "Das hat nicht geklappt. Versuch es gleich noch einmal." })
    }
  }
  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (hasTitle && title.trim() === "") return setProblem({ at: "title", text: "Schreib hier, wie sie heißen soll." })
    setProblem(null)
    setBusy(true)
    const made = PageTree.slugFor(hasTitle ? title : (kind?.label ?? ""))
    await create(PageTree.freeSlug(pages, under, made === "" ? "seite" : made), 50)
    setBusy(false)
  }

  return (
    <section className="card formular" aria-label={area?.start ?? "Neue Seite"}>
      <header className="card-h">
        <h1 className="card-t">{area?.start ?? "Neue Seite"}</h1>
      </header>
      <form onSubmit={(event) => void submit(event)} noValidate>
        {templates.length > 1 && (
          <fieldset className="vt" role="radiogroup" aria-labelledby={`${id}-template`}>
            <legend className="fld-l" id={`${id}-template`}>
              Was wird es?
            </legend>
            <div className={templates.some(([, entry]) => entry.description !== undefined) ? "vt-opts vis" : "vt-opts"}>
              {templates.map(([name, entry]) => (
                <label className="vt-opt" key={name}>
                  <input type="radio" name={`${id}-template`} checked={name === template} onChange={() => setTemplate(name)} aria-labelledby={`${id}-t-${name}`} aria-describedby={`${id}-d-${name}`} />
                  <span>
                    <span className="vt-name" id={`${id}-t-${name}`}>
                      {entry.label}
                    </span>
                    {entry.description !== undefined && <small id={`${id}-d-${name}`}>{entry.description}</small>}
                  </span>
                </label>
              ))}
            </div>
          </fieldset>
        )}
        {hasTitle && (
          <Choice id={`${id}-title`} label="Titel" problem={problem?.at === "title" ? problem.text : undefined}>
            <input id={`${id}-title`} className="in in-title" type="text" autoFocus value={title} onChange={(event) => setTitle(event.currentTarget.value)} aria-describedby={`${id}-title-about`} />
          </Choice>
        )}
        {area === undefined && places.length > 1 && (
          <Choice id={`${id}-under`} label="Liegt unter">
            <PagePicker id={`${id}-under`} places={places} value={under} onChange={(path) => setPlace(path ?? "/")} />
          </Choice>
        )}
        <p className="card-lead">
          {area === undefined && places.length === 1 && under !== null && `Liegt unter „${PageTree.nameAt(pages, under)}“. `}Das ist erst ein Entwurf. Online geht er, wenn du ihn veröffentlichst.
        </p>
        {problem?.at === "form" && (
          <p className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> <Worded text={problem.text} />
          </p>
        )}
        <div className="form-acts">
          <Press className="btn-pri" type="submit" running={busy}>
            Weiter
          </Press>
          <a className="btn-sec" href={area === undefined ? "#/seiten" : Areas.href(area)}>
            Abbrechen
          </a>
        </div>
      </form>
    </section>
  )
}

function Choice(props: { readonly id: string; readonly label: string; readonly problem?: string | undefined; readonly children: ReactNode }) {
  return (
    <div className="fld">
      <label className="fld-l" htmlFor={props.id}>
        {props.label}
      </label>
      {props.children}
      <div className="fld-about" id={`${props.id}-about`}>
        {props.problem !== undefined && (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> <Worded text={props.problem} />
          </span>
        )}
      </div>
    </div>
  )
}
