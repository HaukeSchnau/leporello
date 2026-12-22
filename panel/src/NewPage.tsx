import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { type FormEvent, type ReactNode, useContext, useId, useState } from "react"
import { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import { Route } from "./Route.ts"

/** Where a problem shows: at the Template, the title, the address, or above the buttons. */
type Place = "template" | "title" | "path" | "form"

const placeOf = (problem: Api.Problem): Place => (problem.field === "template" ? "template" : problem.field === "title" ? "title" : problem.field === "$path" ? "path" : "form")

/**
 * A new Page from a Template: its title, where it sits and its address. Creating it starts the
 * editor's editing Change set, and the Page goes live with its first Publish.
 */
export function NewPage(props: { readonly session: Api.Session; readonly dump: Dump.Shape; readonly pages: ReadonlyArray<Api.PageSummary> }) {
  const registry = useContext(RegistryContext)
  const id = useId()
  const templates = Object.entries(props.dump.templates)
  const [template, setTemplate] = useState(templates[0]?.[0] ?? "")
  const [title, setTitle] = useState("")
  const [under, setUnder] = useState<string | null>(null)
  const [typed, setTyped] = useState<string | null>(null)
  const [problems, setProblems] = useState<ReadonlyArray<Api.Problem>>([])
  const [busy, setBusy] = useState(false)
  const showing = Route.useShowing()
  // The address follows the title until the person types one of their own.
  const slug = typed ?? PageTree.slugFor(title)
  const hasTitle = props.dump.templates[template]?.fields.some((field) => field.name === "title") ?? false

  const problemAt = (place: Place) => {
    const found = problems.filter((problem) => placeOf(problem) === place)
    return found.length === 0 ? undefined : found.map(Api.problemText).join(" ")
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
        return Panel.signedOut(registry)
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
    <section className="card formular" aria-label="Neue Seite">
      <header className="card-h">
        <h1 className="card-t">Neue Seite</h1>
      </header>
      <p className="card-lead">Die Seite geht online, sobald du sie veröffentlichst.</p>
      <form onSubmit={(event) => void submit(event)} noValidate>
        <Choice id={`${id}-template`} label="Vorlage" problem={problemAt("template")}>
          <select id={`${id}-template`} className="in" value={template} onChange={(event) => setTemplate(event.currentTarget.value)} aria-describedby={`${id}-template-about`}>
            {templates.map(([name, entry]) => (
              <option key={name} value={name}>
                {entry.label}
              </option>
            ))}
          </select>
        </Choice>
        {hasTitle && (
          <Choice id={`${id}-title`} label="Titel" problem={problemAt("title")}>
            <input id={`${id}-title`} className="in" type="text" value={title} onChange={(event) => setTitle(event.currentTarget.value)} aria-describedby={`${id}-title-about`} />
          </Choice>
        )}
        <Choice id={`${id}-under`} label="Liegt unter">
          <ParentSelect id={`${id}-under`} pages={props.pages} value={under} onChange={setUnder} />
        </Choice>
        <Choice id={`${id}-slug`} label="Adresse" problem={problemAt("path")}>
          <span className="addr">
            <span className="addr-pre">/{under === null ? "" : `${under}/`}</span>
            <input id={`${id}-slug`} className="in" type="text" value={slug} onChange={(event) => setTyped(event.currentTarget.value)} aria-describedby={`${id}-slug-about`} />
          </span>
        </Choice>
        {problemAt("form") !== undefined && (
          <p className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {problemAt("form")}
          </p>
        )}
        <div className="form-acts">
          <button className="btn-pri" type="submit" disabled={busy}>
            Anlegen
          </button>
          <a className="btn-sec" href="#/">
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
            <span className="problem-mk" aria-hidden="true">!</span> {props.problem}
          </span>
        )}
      </div>
    </div>
  )
}

/** The Page another sits under: the top level, or any live Page but the start page. */
export function ParentSelect(props: {
  readonly id: string
  readonly pages: ReadonlyArray<Api.PageSummary>
  readonly value: string | null
  readonly onChange: (under: string | null) => void
  /** The path of the Page that moves, which cannot sit under itself. */
  readonly moving?: string
  readonly describedBy?: string
  readonly invalid?: boolean
}) {
  return (
    <select
      id={props.id}
      className={props.invalid === true ? "in bad" : "in"}
      aria-invalid={props.invalid === true}
      aria-describedby={props.describedBy}
      value={props.value ?? ""}
      onChange={(event) => props.onChange(event.currentTarget.value === "" ? null : event.currentTarget.value)}
    >
      <option value="">Oberste Ebene</option>
      {PageTree.parents(props.pages)
        .filter((entry) => entry.page.path !== props.moving)
        .map((entry) => (
          <option key={entry.page.id} value={entry.page.path}>
            {"\u2003".repeat(entry.depth)}
            {entry.page.title ?? entry.page.path}
          </option>
        ))}
    </select>
  )
}
