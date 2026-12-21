import { RegistryContext, useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { useContext, useEffect, useId } from "react"
import type { Api } from "./Api.ts"
import { Draft } from "./Draft.ts"
import { Editor } from "./Editor.ts"
import { Library } from "./Library.ts"
import { ParentSelect } from "./NewPage.tsx"
import { PageTree } from "./PageTree.ts"

const LANGUAGES: Readonly<Record<string, string>> = { en: "Englisch", fr: "Französisch", nl: "Niederländisch", da: "Dänisch", pl: "Polnisch" }

/**
 * The open Page itself rather than its Fields: where it sits, its address in each language, and
 * deleting it. Each is a change in the same editing Change set, so the count, Schritt zurück and
 * Publish cover it.
 */
export function PageSettings(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly pages: ReadonlyArray<Api.PageSummary> }) {
  const { editing, controller } = props
  const pageChange = useAtomValue(Editor.pageChangeAtom)
  // The start page is `/` in every language, so it has no address of its own, and it stays.
  if (editing.path === "home" && !editing.created) return null
  const hasChildren = props.pages.some((page) => page.path.startsWith(`${editing.path}/`))

  return (
    <section className="page-set" aria-label="Seite">
      <Place editing={editing} controller={controller} pages={props.pages} />
      {editing.languages.map((lang) => (
        <ForeignSlug key={lang} lang={lang} controller={controller} />
      ))}
      <div className="page-del">
        {pageChange === "create" ? (
          <button className="btn-sm" type="button" onClick={() => void controller.discard()}>
            Neue Seite verwerfen
          </button>
        ) : (
          <>
            <button className="btn-sm" type="button" onClick={controller.deletePage} disabled={hasChildren} aria-describedby={hasChildren ? "page-del-why" : undefined}>
              Seite löschen
            </button>
            {hasChildren && (
              <span className="hint" id="page-del-why">
                Unter dieser Seite liegen Unterseiten. Verschieb oder lösch sie zuerst.
              </span>
            )}
          </>
        )}
      </div>
    </section>
  )
}

/**
 * What the Formular shows instead of the Fields while the Page is to be deleted, with the files only
 * this Page uses, which can go along in the same Change set.
 */
export function Deleting(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller }) {
  const registry = useContext(RegistryContext)
  const library = useAtomValue(Library.libraryAtom)
  useEffect(() => Library.load(registry), [registry])
  const page = props.editing.page
  const only = library.kind === "loaded" ? library.files.filter((file) => file.uses?.length === 1 && file.uses[0]?.page === page) : []
  return (
    <section className="page-set" aria-label="Seite">
      <p className="deleting" role="status">
        Diese Seite wird gelöscht, sobald du veröffentlichst. Ihre Adressen antworten danach mit „Gibt es nicht mehr“.
      </p>
      {only.length > 0 && (
        <fieldset className="del-files">
          <legend className="fld-l">Diese Dateien verwendet nur diese Seite. Sollen sie mit gelöscht werden?</legend>
          {only.map((file) => (
            <label className="del-file" key={file.id}>
              <input
                type="checkbox"
                checked={Draft.valueAt(props.editing.draft, "$media", undefined, file.id) === null}
                onChange={(event) => props.controller.deleteWithPage(file.id, event.currentTarget.checked)}
              />
              {file.thumbnail !== null && file.type.startsWith("image/") && <img className="img-thumb" src={file.thumbnail} alt="" />}
              <span>{file.title ?? file.alt ?? "Datei ohne Titel"}</span>
            </label>
          ))}
        </fieldset>
      )}
      <button className="btn-sm" type="button" onClick={props.controller.keepPage}>
        Seite behalten
      </button>
    </section>
  )
}

/** The Page's parent and its German slug, which together are its `$path`. */
function Place(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly pages: ReadonlyArray<Api.PageSummary> }) {
  const id = useId()
  const [value, setValue] = useAtom(Editor.valueAtom("$path"))
  const problem = useAtomValue(Editor.problemAtom("$path"))
  const path = Predicate.isString(value) ? value : ""
  const under = PageTree.parent(path)
  const slug = PageTree.slug(path)
  const about = `${id}-about`
  return (
    <div className="fld">
      <label className="fld-l" htmlFor={`${id}-under`}>
        Liegt unter
      </label>
      <ParentSelect
        id={`${id}-under`}
        pages={props.pages}
        value={under}
        moving={props.editing.created ? undefined : props.editing.path}
        describedBy={about}
        invalid={problem !== undefined}
        onChange={(next) => {
          // Each choice is its own undo step.
          setValue(PageTree.join(next, slug))
          props.controller.settle()
        }}
      />
      <label className="fld-l fld-l-next" htmlFor={`${id}-slug`}>
        Adresse
      </label>
      <span className="addr">
        <span className="addr-pre">/{under === null ? "" : `${under}/`}</span>
        <input
          id={`${id}-slug`}
          className={problem === undefined ? "in" : "in bad"}
          type="text"
          value={slug}
          aria-invalid={problem !== undefined}
          aria-describedby={about}
          onBlur={props.controller.settle}
          onChange={(event) => {
            setValue(PageTree.join(under, event.currentTarget.value))
            props.controller.schedule()
          }}
        />
      </span>
      <div className="fld-about" id={about}>
        {problem === undefined ? (
          <span className="hint">Die alte Adresse leitet nach dem Veröffentlichen auf die neue weiter.</span>
        ) : (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {problem}
          </span>
        )}
      </div>
    </div>
  )
}

/** The Page's slug in a language the Site translates into. Empty, the URL takes the German slug. */
function ForeignSlug(props: { readonly lang: string; readonly controller: Editor.Controller }) {
  const id = useId()
  const key = Draft.key("$slug", props.lang)
  const [value, setValue] = useAtom(Editor.valueAtom(key))
  const [path] = useAtom(Editor.valueAtom("$path"))
  const problem = useAtomValue(Editor.problemAtom(key))
  const text = Predicate.hasProperty(value, "value") && Predicate.isString(value.value) ? value.value : ""
  const language = LANGUAGES[props.lang] ?? props.lang
  return (
    <div className="fld">
      <label className="fld-l" htmlFor={id}>
        Adresse auf {language}
      </label>
      <span className="addr">
        <span className="addr-pre">/{props.lang}/…/</span>
        <input
          id={id}
          className={problem === undefined ? "in" : "in bad"}
          type="text"
          value={text}
          placeholder={Predicate.isString(path) ? PageTree.slug(path) : ""}
          aria-invalid={problem !== undefined}
          aria-describedby={`${id}-about`}
          onBlur={props.controller.settle}
          onChange={(event) => {
            const next = event.currentTarget.value
            // A slug keeps the source it has; the server gives a new one its own.
            setValue(next === "" ? null : { ...(Predicate.isObject(value) ? value : {}), value: next })
            props.controller.schedule()
          }}
        />
      </span>
      <div className="fld-about" id={`${id}-about`}>
        {problem === undefined ? (
          <span className="hint">Leer nimmt die Seite die deutsche Adresse.</span>
        ) : (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {problem}
          </span>
        )}
      </div>
    </div>
  )
}
