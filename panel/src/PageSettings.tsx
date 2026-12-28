import { RegistryContext, useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { type ReactNode, useContext, useEffect, useId, useRef } from "react"
import { Api } from "./Api.ts"
import { Draft } from "./Draft.ts"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { Language } from "./Language.ts"
import { Library } from "./Library.ts"
import { Online } from "./Online.ts"
import { PagePicker } from "./PagePicker.tsx"
import { PageTree } from "./PageTree.ts"
import { useFocus } from "./Uebersetzung.tsx"
import { TakeOffline } from "./Stand.tsx"
import { Visibility } from "./Visibility.ts"

/**
 * What is about the open Page rather than on it: its address in each language, where it lies, who sees it, the
 * Fields the Schema sends here (`children`), and taking it away. Each but the last is a change in the same editing
 * Change set, so the bar covers it.
 */
export function PageSettings(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly pages: ReadonlyArray<Api.PageSummary>; readonly template: Dump.Template | undefined; readonly children: ReactNode }) {
  const { editing, controller, template } = props
  if (!hasSettings(editing)) return props.children
  const children = PageTree.below(props.pages, editing.path)
  const hasChildren = children.length > 0
  return (
    <>
      <section className="page-set" aria-label="Seite">
        <Place editing={editing} controller={controller} pages={props.pages} under={template?.under} />
        {editing.languages.map((lang) => (
          <ForeignSlug key={lang} lang={lang} controller={controller} />
        ))}
        <Visible editing={editing} controller={controller} template={template} />
      </section>
      {props.children}
      {!editing.created && (
        <div className="page-del">
          {editing.live !== "draft" && <TakeOffline controller={controller} below={Online.ofChildren(children)} />}
          <button className="btn-sm" type="button" onClick={controller.deletePage} disabled={hasChildren} aria-describedby={hasChildren ? "page-del-why" : undefined}>
            Seite löschen
          </button>
          {hasChildren && (
            <span className="hint" id="page-del-why">
              Unter dieser Seite liegen Unterseiten. Verschieb oder lösch sie zuerst.
            </span>
          )}
        </div>
      )}
    </>
  )
}

/**
 * The start page is `/` in every language, so it has no address of its own, everybody sees it, and it stays. So do the
 * Site Fields, and the Page for wrong addresses, which has its place by its address and answers at every other.
 */
export const hasSettings = (editing: Editor.Editing) => !(((editing.path === "home" || editing.path === PageTree.MISSING) && !editing.created) || editing.page === Api.SITE)

/**
 * What the Formular shows instead of the Fields while the Page is to be deleted, with the files only
 * this Page uses, which can go along in the same Change set.
 */
export function Deleting(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller }) {
  const registry = useContext(RegistryContext)
  const library = useAtomValue(Library.libraryAtom)
  useEffect(() => Library.load(registry), [registry])
  const page = props.editing.page
  const only = library.kind === "loaded" ? library.files.filter((file) => file.readOnly !== true && file.uses?.length === 1 && file.uses[0]?.page === page) : []
  return (
    <section className="page-set" aria-label="Seite">
      <p className="deleting" role="status">
        Diese Seite wird gelöscht, sobald du oben auf „Seite löschen“ drückst. Danach liegt sie im Papierkorb.
      </p>
      {only.length > 0 && (
        <fieldset className="del-files">
          <legend className="fld-l">Diese Dateien verwendet nur diese Seite. Sollen sie mit gelöscht werden?</legend>
          {only.map((file) => (
            <label className="del-file" key={file.id}>
              <input
                type="checkbox"
                checked={Draft.valueAt(props.editing.draft, "$media", undefined, file.id) === null}
                onChange={(event) => props.controller.deleteWithPage(file, event.currentTarget.checked)}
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

/** Where visitors find the Page, as one question, which takes in the Site's own switch for its menu. Each answer says what a visitor meets. */
function Visible(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly template: Dump.Template | undefined }) {
  const { editing, controller, template } = props
  const id = useId()
  const status = useAtomValue(Editor.valueAtom("$status"))
  const menu = template?.menuField
  const toggle = useAtomValue(Editor.valueAtom(menu?.field ?? ""))
  const problem = useAtomValue(Editor.problemAtom("$status"))
  // A Page that is offline comes back as it was, unless the person says otherwise.
  const now = Online.published(editing.live, status, editing.cameFrom)
  const isInMenu = (toggle === true) !== (menu?.hides === true)
  const choices = Visibility.choices(template).map(({ status, inMenu, ...words }) => ({
    ...words,
    isChosen: status === now && (inMenu === undefined || inMenu === isInMenu),
    values: { $status: status, ...(menu === undefined || inMenu === undefined ? {} : { [menu.field]: inMenu !== (menu.hides === true) }) },
  }))
  return (
    <fieldset className="vt" role="radiogroup" aria-labelledby={`${id}-l`} aria-describedby={`${id}-about`}>
      <legend className="fld-l" id={`${id}-l`}>
        {Visibility.QUESTION}
      </legend>
      <div className="vt-opts vis">
        {choices.map((choice) => (
          <label className="vt-opt" key={choice.label}>
            <input type="radio" name={id} checked={choice.isChosen} onChange={() => controller.setAll(choice.values)} />
            <span>
              <span className="vt-name">{choice.label}</span>
              <small>{choice.says}</small>
            </span>
          </label>
        ))}
      </div>
      <div className="fld-about" id={`${id}-about`}>
        {problem === undefined ? (
          editing.live === "draft" && <span className="hint">Gilt, sobald die Seite wieder online ist.</span>
        ) : (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {problem}
          </span>
        )}
      </div>
    </fieldset>
  )
}

/** The Page's parent and its German slug, which together are its `$path`. */
function Place(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly pages: ReadonlyArray<Api.PageSummary>; readonly under: ReadonlyArray<string> | undefined }) {
  const id = useId()
  const box = useRef<HTMLDivElement>(null)
  useFocus("$path", box, `#${CSS.escape(`${id}-slug`)}`)
  const [value, setValue] = useAtom(Editor.valueAtom("$path"))
  const problem = useAtomValue(Editor.problemAtom("$path"))
  const path = Predicate.isString(value) ? value : ""
  const under = PageTree.parent(path)
  const slug = PageTree.slug(path)
  const about = `${id}-about`
  // Only a Page that visitors reach has an address to lead on from, once it gets another one.
  const leadsOn = !props.editing.created && props.editing.live !== "draft" && path !== props.editing.draft.before["$path"]
  return (
    <div className="fld" ref={box}>
      <label className="fld-l" htmlFor={`${id}-slug`}>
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
          onBlur={() => {
            props.controller.leaveField("$path")
            props.controller.settle()
          }}
          onChange={(event) => {
            setValue(PageTree.join(under, event.currentTarget.value))
            props.controller.schedule()
          }}
        />
      </span>
      <div className="fld-about" id={about}>
        {problem === undefined ? (
          props.editing.created ? (
            <span className="hint">Folgt dem Titel, bis du sie selbst änderst.</span>
          ) : (
            leadsOn && <span className="hint">Die alte Adresse leitet nach dem Veröffentlichen auf die neue weiter.</span>
          )
        ) : (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {problem}
          </span>
        )}
      </div>
      <label className="fld-l" htmlFor={`${id}-under`}>
        Liegt unter
      </label>
      <PagePicker
        id={`${id}-under`}
        places={PageTree.places(props.pages, props.under, under).filter((place) => props.editing.created || place.path !== props.editing.path)}
        value={under}
        describedBy={about}
        invalid={problem !== undefined}
        onChange={(next) => {
          // Each choice is its own undo step.
          setValue(PageTree.join(next, slug))
          props.controller.settle()
        }}
      />
    </div>
  )
}

/** The Page's slug in a language the Site translates into. Empty, the URL takes the German slug. */
export function ForeignSlug(props: { readonly lang: string; readonly controller: Editor.Controller }) {
  const id = useId()
  const key = Draft.key("$slug", props.lang)
  const [value, setValue] = useAtom(Editor.valueAtom(key))
  const [path] = useAtom(Editor.valueAtom("$path"))
  const problem = useAtomValue(Editor.problemAtom(key))
  const text = Predicate.hasProperty(value, "value") && Predicate.isString(value.value) ? value.value : ""
  const box = useRef<HTMLDivElement>(null)
  useFocus(key, box)
  return (
    <div className="fld" ref={box}>
      <label className="fld-l" htmlFor={id}>
        Adresse auf {Language.name(props.lang)}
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
          onBlur={() => {
            props.controller.leaveField(key)
            props.controller.settle()
          }}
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
