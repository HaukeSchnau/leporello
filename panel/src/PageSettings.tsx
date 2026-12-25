import { RegistryContext, useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { useContext, useEffect, useId, useRef } from "react"
import { Api } from "./Api.ts"
import { Draft } from "./Draft.ts"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { Language } from "./Language.ts"
import { Library } from "./Library.ts"
import { PagePicker } from "./PagePicker.tsx"
import { PageTree } from "./PageTree.ts"
import { useFocus } from "./Uebersetzung.tsx"
import { Choice } from "./VariantAndTone.tsx"
import { Visibility } from "./Visibility.ts"

/**
 * The open Page itself rather than its Fields: where it sits, its address in each language, who sees it,
 * and deleting it. Each is a change in the same editing Change set, so the count, Schritt zurück and
 * Publish cover it.
 */
export function PageSettings(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly pages: ReadonlyArray<Api.PageSummary>; readonly dump: Dump.Shape }) {
  const { editing, controller } = props
  const pageChange = useAtomValue(Editor.pageChangeAtom)
  // The start page is `/` in every language, so it has no address of its own, and it stays.
  // The Site Fields have no address either, and they stay too.
  if ((editing.path === "home" && !editing.created) || editing.page === Api.SITE) return null
  const children = PageTree.below(props.pages, editing.path)
  const hasChildren = children.length > 0
  const name = props.pages.find((page) => page.id === editing.page)?.template
  const template = name === undefined ? undefined : props.dump.templates[name]

  return (
    <section className="page-set" aria-label="Seite">
      <Place editing={editing} controller={controller} pages={props.pages} under={template?.under} />
      {editing.languages.map((lang) => (
        <ForeignSlug key={lang} lang={lang} controller={controller} />
      ))}
      <Sichtbarkeit controller={controller} below={children} template={template} />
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

/** Who sees the Page. Taking it offline leaves the Pages below it as they are, which the hint says. */
function Sichtbarkeit(props: { readonly controller: Editor.Controller; readonly below: ReadonlyArray<Api.PageSummary>; readonly template: Dump.Template | undefined }) {
  const status = useAtomValue(Editor.valueAtom("$status"))
  return (
    <Choice
      legend="Sichtbarkeit"
      path="$status"
      options={Visibility.CHOICES}
      gone={() => "Wähl eine der drei Möglichkeiten."}
      hint={[Visibility.says(status, props.template), status === "draft" ? Visibility.ofChildren(props.below) : undefined].filter(Predicate.isNotUndefined).join(" ")}
      controller={props.controller}
    />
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
  // Only a Page that visitors reach has an address to lead on from.
  const isOnline = !props.editing.created && props.editing.draft.before["$status"] !== "draft"
  return (
    <div className="fld" ref={box}>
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
          isOnline && <span className="hint">Die alte Adresse leitet nach dem Veröffentlichen auf die neue weiter.</span>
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
