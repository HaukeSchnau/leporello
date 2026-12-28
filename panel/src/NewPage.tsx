import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { type FormEvent, type ReactNode, useContext, useId, useState } from "react"
import { Api } from "./Api.ts"
import { Areas } from "./Areas.ts"
import type { Dump } from "./Dump.ts"
import { PagePicker } from "./PagePicker.tsx"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import { Route } from "./Route.ts"
import { Typed } from "./Typed.ts"
import { Worded } from "./Worded.tsx"

/** Where a problem shows: at the Template, the title, the address, or above the buttons. */
type Place = "template" | "title" | "path" | "form"

const placeOf = (problem: Api.Problem): Place => (problem.field === "template" ? "template" : problem.field === "title" ? "title" : problem.field === "$path" ? "path" : "form")

/**
 * A new Page from a Template: its title, where it sits and its address. Creating it starts the
 * editor's editing Change set, and the Page goes live with its first Publish. One of an Area asks for its title
 * alone, since the Area says the rest.
 */
export function NewPage(props: {
  readonly session: Api.Session
  readonly dump: Dump.Shape
  readonly pages: ReadonlyArray<Api.PageSummary>
  readonly area: Areas.Area | undefined
  /** The folder the person starts it from. */
  readonly under: string | null
}) {
  const { area } = props
  const registry = useContext(RegistryContext)
  const id = useId()
  const templates = Object.entries(props.dump.templates).filter(([name, entry]) => (area === undefined ? entry.area === undefined && (entry.once !== true || !props.pages.some((page) => page.template === name)) : name === area.name))
  const form = area?.name ?? "neue-seite"
  const [wanted, setTemplate] = Typed.useTyped(`${form} vorlage`, "")
  // An update may have removed the one chosen before the login.
  const template = templates.some(([name]) => name === wanted) ? wanted : (templates[0]?.[0] ?? "")
  const [title, setTitle] = Typed.useTyped(`${form} titel`, "")
  const [chosen, setChosen] = Typed.useTyped<string | null>(`${form} ort`, props.under)
  const places = PageTree.places(props.pages, props.dump.templates[template]?.under)
  // A place another Template doesn't have gives way to its first.
  const under = places.some((place) => place.path === chosen) ? chosen : (places[0]?.path ?? null)
  const [typed, setTyped] = Typed.useTyped<string | null>(`${form} adresse`, null)
  const [problems, setProblems] = useState<ReadonlyArray<Api.Problem>>([])
  const [busy, setBusy] = useState(false)
  const showing = Route.useShowing()
  // The address follows the title until the person types one of their own.
  const slug = typed ?? (area === undefined ? PageTree.slugFor(title) : PageTree.freeSlug(props.pages, under, PageTree.slugFor(title)))
  const hasTitle = props.dump.templates[template]?.fields.some((field) => field.name === "title") ?? false

  const problemAt = (place: Place) => {
    const found = problems.filter((problem) => placeOf(problem) === place)
    return found.length === 0 ? undefined : found.map((problem) => Api.problemText(problem)).join(" ")
  }

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    const own: Array<Api.Problem> = []
    if (hasTitle && title.trim() === "") own.push({ field: "title", code: "title", message: "Bitte gib der Seite einen Titel." })
    if (!PageTree.isSlug(slug)) own.push({ field: "$path", code: "slug", message: PageTree.NOT_A_SLUG })
    setProblems(own)
    if (own.length > 0) return
    setBusy(true)
    const result = await Effect.runPromise(
      Effect.result(Api.createPage({ csrf: props.session.csrf, template, path: PageTree.join(under, slug), fields: hasTitle ? { title: title.trim() } : {} })),
    )
    setBusy(false)
    if (Result.isSuccess(result)) {
      await Panel.refreshPages(registry)
      if (showing.current) window.location.hash = `#/seiten/${result.success}`
      return
    }
    switch (result.failure._tag) {
      case "Api.Unauthorized":
        return Panel.signedOut(registry, result.failure)
      case "Api.Invalid":
        return setProblems(result.failure.problems)
      case "Api.Refused":
        return setProblems([{ field: "form", code: "refused", message: result.failure.message }])
      case "Api.Stale":
      case "Api.Conflicted":
      case "Api.Offline":
        return setProblems([{ field: "form", code: "offline", message: "Das Anlegen hat nicht geklappt. Versuch es gleich noch einmal." }])
    }
  }

  return (
    <section className="card formular" aria-label={area?.start ?? "Neue Seite"}>
      <header className="card-h">
        <h1 className="card-t">{area?.start ?? "Neue Seite"}</h1>
      </header>
      <p className="card-lead">{area === undefined ? "Die Seite geht online, sobald du sie veröffentlichst." : "Das ist erst ein Entwurf. Online geht er, wenn du ihn veröffentlichst."}</p>
      <form onSubmit={(event) => void submit(event)} noValidate>
        {area === undefined && <Choice id={`${id}-template`} label="Vorlage" problem={problemAt("template")}>
          <select id={`${id}-template`} className="in" value={template} onChange={(event) => setTemplate(event.currentTarget.value)} aria-describedby={`${id}-template-about`}>
            {templates.map(([name, entry]) => (
              <option key={name} value={name}>
                {entry.label}
              </option>
            ))}
          </select>
        </Choice>}
        {hasTitle && (
          <Choice id={`${id}-title`} label="Titel" problem={problemAt("title")}>
            <input id={`${id}-title`} className="in" type="text" autoFocus={area !== undefined} value={title} onChange={(event) => setTitle(event.currentTarget.value)} aria-describedby={`${id}-title-about`} />
          </Choice>
        )}
        {(area === undefined || places.length > 1) && <Choice id={`${id}-under`} label="Liegt unter">
          <PagePicker id={`${id}-under`} places={places} value={under} onChange={setChosen} />
        </Choice>}
        {(area === undefined || typed !== null || problemAt("path") !== undefined) && <Choice id={`${id}-slug`} label="Adresse" problem={problemAt("path")}>
          <span className="addr">
            <span className="addr-pre">/{under === null ? "" : `${under}/`}</span>
            <input id={`${id}-slug`} className="in" type="text" value={slug} onChange={(event) => setTyped(event.currentTarget.value)} aria-describedby={`${id}-slug-about`} />
          </span>
        </Choice>}
        {problemAt("form") !== undefined && (
          <p className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> <Worded text={problemAt("form") ?? ""} />
          </p>
        )}
        <div className="form-acts">
          <button className="btn-pri" type="submit" disabled={busy}>
            {area === undefined ? "Anlegen" : "Weiter"}
          </button>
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
