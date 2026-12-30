import { RegistryContext, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { type RefObject, useContext, useEffect, useMemo, useRef } from "react"
import { Ahead } from "./Ahead.ts"
import { Api } from "./Api.ts"
import { Card } from "./Card.ts"
import { Caret } from "./Caret.ts"
import { Draft } from "./Draft.ts"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { FieldEditor } from "./Formular.tsx"
import { Language } from "./Language.ts"
import { Library } from "./Library.ts"
import { ItemName } from "./List.tsx"
import { Lists } from "./Lists.ts"
import { Names } from "./Names.ts"
import { ForeignSlug } from "./PageSettings.tsx"
import { RichText } from "./RichText.ts"
import { Sections } from "./Sections.ts"

// Translating a Page. The language switch above the workspace turns every Surface to another
// language: the preview renders the Page in it, the rail counts what is left in each Section, and the
// fields card edits the Translations, each with its state and the German it is made from. What the
// Page is built of stays the German side's: a stack has the same Sections in every language, and a list the
// same entries, unless the Schema gives each language a list of its own. That one is edited like the German.

/** What each state is called, with a marker of its own shape, so no state is told by colour alone. */
const STATES: Readonly<Record<Api.TranslationState, string>> = { current: "Aktuell", stale: "Veraltet", missing: "Fehlt" }

function State({ state }: { readonly state: Api.TranslationState }) {
  return (
    <span className="ue-state" data-state={state}>
      <i className="ue-mk" aria-hidden="true" /> {STATES[state]}
    </span>
  )
}

type Counts = Readonly<Record<Api.TranslationState, number>>

const countsOf = (states: ReadonlyArray<Api.TranslationState>): Counts => ({
  current: states.filter((state) => state === "current").length,
  stale: states.filter((state) => state === "stale").length,
  missing: states.filter((state) => state === "missing").length,
})

/** What is left to translate, such as "1 veraltet, 3 nicht übersetzt", or null when nothing is. */
const openText = ({ stale, missing }: Counts): string | null => {
  const parts = [...(stale === 0 ? [] : [`${stale} veraltet`]), ...(missing === 0 ? [] : [`${missing} nicht übersetzt`])]
  return parts.length === 0 ? null : parts.join(", ")
}

function Open({ counts }: { readonly counts: Counts }) {
  const text = openText(counts)
  return text === null ? null : (
    <small className="ue-open">
      <i className="ue-mk" data-state={counts.stale > 0 ? "stale" : "missing"} aria-hidden="true" /> {text}
    </small>
  )
}

/** What is left to translate on a Page, below it in the list of Pages. The open Page's follows its draft. */
export function PageOpen({ page }: { readonly page: Api.PageSummary }) {
  const open = useAtomValue(Editor.openAtom)
  const now = open.kind === "editing" && open.page === page.id ? Object.entries(open.translations).map(([lang, states]) => [lang, countsOf(Object.values(states))] as const) : Object.entries(page.translations)
  return now.map(([lang, counts]) =>
    openText(counts) === null ? null : (
      <span className="ue-page" key={lang}>
        {Language.name(lang)}: <Open counts={counts} />
      </span>
    ),
  )
}

/** Whether anything is left to translate on a Page. */
export const needsTranslation = (page: Api.PageSummary): boolean => Object.values(page.translations).some((counts) => openText(counts) !== null)

/** One line for all Pages, however many lie folded away. Pressing it shows those that are not finished. */
export function OpenPages(props: { readonly pages: ReadonlyArray<Api.PageSummary>; readonly shown: boolean; readonly onToggle: () => void }) {
  const open = new Map<string, number>()
  for (const page of props.pages) for (const [lang, counts] of Object.entries(page.translations)) if (openText(counts) !== null) open.set(lang, (open.get(lang) ?? 0) + 1)
  if (open.size === 0) return null
  return (
    <button className="ue-pages" type="button" aria-expanded={props.shown} onClick={props.onToggle}>
      {[...open].map(([lang, count]) => `${Language.name(lang)}: ${count} ${count === 1 ? "Seite" : "Seiten"} nicht fertig übersetzt`).join(", ")} <span className="ue-more">{props.shown ? "Ausblenden" : "Zeigen"}</span>
    </button>
  )
}

/** What is left to translate in one Section, in the outline rail. */
export function SectionOpen(props: { readonly editing: Editor.Editing; readonly lang: string; readonly path: string }) {
  const states = Object.entries(props.editing.translations[props.lang] ?? {}).filter(([path]) => path.startsWith(`${props.path}/`))
  return <Open counts={countsOf(states.map(([, state]) => state))} />
}

/** The language every Surface shows, with what is left to translate, and what the preview shows meanwhile. */
export function LanguageSwitch({ editing }: { readonly editing: Editor.Editing }) {
  const registry = useContext(RegistryContext)
  const lang = useAtomValue(Editor.languageAtom)
  if (editing.languages.length === 0) return null
  return (
    <section className="ue-bar" aria-label="Sprache">
      <div className="ue-langs" role="group" aria-label="Sprache der Seite">
        <button type="button" aria-pressed={lang === null} onClick={() => registry.set(Editor.languageAtom, null)}>
          Deutsch
        </button>
        {editing.languages.map((other) => (
          <button type="button" key={other} aria-pressed={lang === other} onClick={() => registry.set(Editor.languageAtom, other)}>
            {Language.name(other)} <Open counts={countsOf(Object.values(editing.translations[other] ?? {}))} />
          </button>
        ))}
      </div>
      {lang !== null && <PreviewNote editing={editing} lang={lang} />}
    </section>
  )
}

function PreviewNote({ editing, lang }: { readonly editing: Editor.Editing; readonly lang: string }) {
  const exists = editing.page === Api.SITE || Object.entries(editing.draft.values).some(([key, value]) => key.startsWith(`${lang}:`) && value !== null)
  const incomplete = Object.values(editing.translations[lang] ?? {}).includes("missing")
  const language = Language.name(lang)
  return exists ? (
    incomplete && <p className="hint">Wo eine Übersetzung fehlt, zeigt die Seite den deutschen Text.</p>
  ) : (
    <p className="hint">Auf {language} gibt es diese Seite noch nicht: Wer sie aufruft, landet auf der deutschen. Das ändert sich, sobald du den ersten Text übersetzt und veröffentlichst.</p>
  )
}

/** Where a Field path sits, in the words of the Formular: the Section, and in it the Field. */
interface Place {
  /** The Section's path and name, or null for the Page's own Fields. */
  readonly section: { readonly path: string; readonly label: string; /** What stands in it, or else its type. */ readonly says: string } | null
  readonly label: string
}

const labelIn = (fields: ReadonlyArray<Dump.Field>, path: string, value: unknown, embeds: Dump.Embeds): string => {
  const [name = path, id, ...rest] = path.split("/")
  const field = fields.find((candidate) => candidate.name === name)
  if (field?.type === "richtext" && id !== undefined) {
    // People look for the picture in the text, not for the text. "Bild: Bild" would say it twice.
    const node = FieldPath.embeds(value).find(({ attrs }) => attrs.id === id)
    const embed = embeds[node?.attrs.type ?? ""]
    if (node === undefined || embed === undefined) return field.label
    const inner = labelIn(embed.fields, rest.join("/"), node.attrs.fields[rest[0] ?? ""], embeds)
    return inner === embed.label || rest.length === 0 ? embed.label : `${embed.label}: ${inner}`
  }
  if (field?.type !== "list" || id === undefined) return field?.label ?? name
  const items = FieldPath.items(value)
  const at = items.findIndex((item) => item.id === id)
  return `${field.label}, ${Lists.nth(field, at + 1)}: ${labelIn(field.fields, rest.join("/"), items[at]?.fields[rest[0] ?? ""], embeds)}`
}

const placeOf = (editing: Editor.Editing, path: string): Place => {
  const [stack = path, id, ...rest] = path.split("/")
  const value = editing.draft.values[stack]
  if (editing.fields.find((field) => field.name === stack)?.type !== "sections" || id === undefined) return { section: null, label: labelIn(editing.fields, path, value, editing.embeds) }
  const sections = Sections.of(value)
  const at = sections.findIndex((section) => section.id === id)
  const section = sections[at]
  const type = section === undefined ? undefined : editing.kit[section.type]
  return {
    section: { path: `${stack}/${id}`, label: `Abschnitt ${at + 1}: ${type?.label ?? section?.type ?? ""}`, says: (section === undefined ? undefined : Names.ofSection(type?.fields ?? [], section.fields)) ?? type?.label ?? "" },
    label: labelIn(type?.fields ?? [], rest.join("/"), section?.fields[rest[0] ?? ""], editing.embeds),
  }
}

const labelledAt = (editing: Editor.Editing, path: string): Place => {
  const translation = FieldPath.translation(path)
  const place = placeOf(editing, translation?.field ?? path)
  const field = translation === undefined ? undefined : Editor.fieldOf(editing, translation.key)
  return translation === undefined || field === undefined ? place : { ...place, label: labelIn([{ ...field, name: FieldPath.VALUE }], translation.inner, Draft.translatedValue(editing.draft.values[translation.key]), editing.embeds) }
}

/** A Field path in words, such as "Abschnitt 2: Öffnungszeiten, Überschrift". In another language it may lie in a list of its own, whose entries count. */
export const labelAt = (editing: Editor.Editing, path: string): string => {
  const { section, label } = labelledAt(editing, path)
  return section === null ? label : `${section.label}, ${label}`
}

/** The same by what stands there, as the history says it: "Text im Abschnitt „Unser Brot“". */
export const spokenAt = (editing: Editor.Editing, path: string): string => {
  const { section, label } = labelledAt(editing, path)
  return section === null ? label : `${label} im Abschnitt „${section.says}“`
}

/** Every stale and missing Translation of the Page by Section, each a way to its Field. */
function ToTranslate(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly lang: string }) {
  const { editing, controller, lang } = props
  const open = Object.entries(editing.translations[lang] ?? {}).flatMap(([path, state]) => (state === "current" ? [] : [{ path, state, place: placeOf(editing, path) }]))
  const groups = new Map<string, typeof open>()
  for (const entry of open) {
    const heading = entry.place.section?.label ?? "Seite"
    groups.set(heading, [...(groups.get(heading) ?? []), entry])
  }
  return (
    <section className="ue-list" aria-label="Zu übersetzen">
      <h2 className="card-t">Zu übersetzen</h2>
      {open.length === 0 ? (
        <p className="hint">Hier ist alles übersetzt und aktuell.</p>
      ) : (
        [...groups].map(([heading, entries]) => (
          <div key={heading}>
            <h3 className="fld-l">{heading}</h3>
            <ul>
              {entries.map(({ path, state, place }) => (
                <li key={path}>
                  <button type="button" onClick={() => controller.goTo(Draft.key(path, lang))}>
                    <span>{place.label}</span> <State state={state} />
                  </button>
                </li>
              ))}
            </ul>
          </div>
        ))
      )}
    </section>
  )
}

/** The fields card in another language: the selected Section's Translations, or the Page's own with what is left to translate. */
export function TranslationCard(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly lang: string; readonly title: string | null }) {
  const { editing, controller, lang } = props
  const selected = useAtomValue(Editor.selectedAtom)
  const place = selected === null ? null : placeOf(editing, selected).section
  const section = selected === null ? undefined : Sections.of(editing.draft.values[FieldPath.field(selected)]).find((candidate) => selected.endsWith(`/${candidate.id}`))
  const fields = (section === undefined ? editing.fields : (editing.kit[section.type]?.fields ?? [])).filter(isTranslated)
  return (
    <section className="card formular" aria-label="Formular">
      <header className="card-h">
        <h1 className="card-t">{place?.label ?? props.title ?? editing.path}</h1>
        <span className="card-sub">{Language.name(lang)}. Alles andere gilt in jeder Sprache.</span>
      </header>
      {/* The start page is `/en/`, so it has no address of its own, and the Site Fields have none at all. */}
      {section === undefined && editing.page !== Api.SITE && (editing.path !== "home" || editing.created) && <ForeignSlug lang={lang} controller={controller} />}
      {fields.map((field) => (
        <TranslatedField key={field.name} field={field} path={selected === null ? field.name : `${selected}/${field.name}`} lang={lang} controller={controller} />
      ))}
      {fields.length === 0 && section !== undefined && <p className="hint">In diesem Abschnitt gibt es nichts zu übersetzen.</p>}
      {section === undefined && <ToTranslate editing={editing} controller={controller} lang={lang} />}
    </section>
  )
}

/** Whether a Field, or one inside a list, has Translations. A stack's Sections have their own cards. */
const isTranslated = (field: Dump.Field): boolean => {
  switch (field.type) {
    case "text":
    case "richtext":
    case "custom":
    case "other":
      return field.translatable === true
    case "list":
      return field.translatable === true || field.fields.some(isTranslated)
    default:
      return false
  }
}

interface TranslatedProps<F extends Dump.Field> {
  readonly field: F
  /** The path of the German Field. */
  readonly path: string
  readonly lang: string
  readonly controller: Editor.Controller
}

function TranslatedField(props: TranslatedProps<Dump.Field>) {
  if (useAtomValue(Editor.hiddenAtom(props.path))) return null
  if (props.field.type === "list" && props.field.translatable === true) return <OwnList {...props} field={props.field} />
  return props.field.type === "list" ? <TranslatedList {...props} field={props.field} /> : <TranslatedValue {...props} />
}

/** A list each language has of its own: first a copy of the German one, then edited like it, with other entries in another order. */
function OwnList({ field, path, lang, controller }: TranslatedProps<Dump.ListField>) {
  const registry = useContext(RegistryContext)
  const at = Draft.key(path, lang)
  const state = useAtomValue(Editor.translationStateAtom(at))
  const german = FieldPath.items(useAtomValue(Editor.valueAtom(path)))
  const own = FieldPath.items(useAtomValue(Editor.valueAtom(at)))
  const box = useRef<HTMLDivElement>(null)
  useFocus(at, box)
  // An entry is named by the title of its picture when it has no text.
  useEffect(() => Library.load(registry), [registry])
  const language = Language.name(lang)
  if (german.length === 0 && own.length === 0)
    return (
      <div className="fld">
        <span className="fld-l">{field.label}</span>
        <p className="hint">Auf Deutsch steht hier nichts.</p>
      </div>
    )
  const absent = german.flatMap((item, index) => (own.some(({ id }) => id === item.id) ? [] : [{ item, position: index + 1 }]))
  return (
    <div className="ue-f" role="group" aria-label={field.label} ref={box}>
      {state !== undefined && <State state={state} />}
      {own.length === 0 ? (
        <>
          <span className="fld-l">{field.label}</span>
          <p className="hint">Auf {language} zeigt die Seite die deutsche Liste. Eine eigene beginnt als Kopie davon und kann andere Einträge in anderer Reihenfolge haben.</p>
          <button className="btn-sm" type="button" onClick={() => controller.startList(at)}>
            Eigene Liste anlegen
          </button>
        </>
      ) : (
        <>
          <TranslationInput field={field} lang={lang} path={path} controller={controller} />
          {state === "stale" && (
            <p className="ue-stale">
              {german.length === 0 ? "Die deutsche Liste ist leer." : "Die deutsche Liste hat sich geändert."}{" "}
              {german.length > 0 && (
                <button className="chipbtn" type="button" onClick={() => controller.confirmTranslation(at)}>
                  Liste passt noch
                </button>
              )}
            </p>
          )}
          {absent.length > 0 && (
            <div className="ue-absent">
              <span className="fld-l">Nur in der deutschen Liste</span>
              <ul>
                {absent.map(({ item, position }) => (
                  <li key={item.id}>
                    <span>
                      <ItemName list={field} item={item} position={position} />
                    </span>
                    <button className="chipbtn" type="button" onClick={() => controller.changeItems(at, (now) => [...now, item])}>
                      Hinzufügen
                    </button>
                  </li>
                ))}
              </ul>
            </div>
          )}
          <button className="chipbtn" type="button" onClick={() => controller.dropList(at)}>
            Wieder die deutsche Liste zeigen
          </button>
        </>
      )}
    </div>
  )
}

function TranslatedList({ field, path, lang, controller }: TranslatedProps<Dump.ListField>) {
  const items = FieldPath.items(useAtomValue(Editor.valueAtom(path)))
  return (
    <fieldset className="fld lst">
      <legend className="fld-l">{field.label}</legend>
      {items.length === 0 && <p className="hint">Auf Deutsch steht hier nichts.</p>}
      <ol className="lst-items">
        {items.map((item, index) => (
          <li className="li" key={item.id} role="group" aria-label={Lists.nth(field, index + 1)}>
            <div className="li-h">
              <span className="li-n">{Lists.nth(field, index + 1)}</span>
            </div>
            <div className="li-fs">
              {field.fields.filter(isTranslated).map((sub) => (
                <TranslatedField key={sub.name} field={sub} path={FieldPath.join(path, item.id, sub.name)} lang={lang} controller={controller} />
              ))}
            </div>
          </li>
        ))}
      </ol>
    </fieldset>
  )
}

function TranslatedValue({ field, path, lang, controller }: TranslatedProps<Dump.Field>) {
  const at = Draft.key(path, lang)
  const state = useAtomValue(Editor.translationStateAtom(at))
  const german = useAtomValue(Editor.valueAtom(path))
  const value = useAtomValue(Editor.valueAtom(at))
  const box = useRef<HTMLDivElement>(null)
  useFocus(at, box)
  if (german === null && value === null)
    return (
      <div className="fld">
        <span className="fld-l">{field.label}</span>
        <p className="hint">Auf Deutsch steht hier nichts.</p>
      </div>
    )
  return (
    <div className="ue-f" role="group" aria-label={field.label} ref={box}>
      {state !== undefined && <State state={state} />}
      {field.type === "text" || field.type === "richtext" ? (
        <TranslationInput field={field} lang={lang} path={path} controller={controller} />
      ) : (
        <p className="hint">{field.label}: Dieses Feld übersetzt du hier noch nicht.</p>
      )}
      {state === "stale" && (
        <p className="ue-stale">
          {german === null ? "Der deutsche Text ist leer." : "Der deutsche Text hat sich geändert."}{" "}
          {german !== null && (
            <button className="chipbtn" type="button" onClick={() => controller.confirmTranslation(at)}>
              Übersetzung passt noch
            </button>
          )}
        </p>
      )}
      {german !== null && (
        <p className="ue-de" lang="de">
          <span className="fld-l">Deutsch</span> {Predicate.isString(german) ? german : RichText.plain(german)}
        </p>
      )}
    </div>
  )
}

/** The input for a Field's Translation: the Field's own editor, which may stay empty even where the German is required. */
export function TranslationInput({ field, path, lang, controller }: TranslatedProps<Dump.Field>) {
  const translation = useMemo(() => {
    const { required: _, ...rest } = field
    return { ...rest, label: `${field.label} (${Language.name(lang)})` }
  }, [field, lang])
  return <FieldEditor field={translation} path={Draft.key(path, lang)} controller={controller} />
}

/** Puts the cursor in the Field once, when it is the one the person asked for. */
export const useFocus = (path: string | null, box: RefObject<HTMLDivElement | null>, input = "input:not([type=file]), textarea, [contenteditable=true]") => {
  const registry = useContext(RegistryContext)
  const wanted = useAtomValue(Editor.focusAtom) === path && path !== null
  useEffect(() => {
    if (!wanted) return
    let frame = 0
    const put = () => {
      // On a narrow screen the card shows only once it is placed under its Section, which waits for the page.
      if (box.current?.checkVisibility({ visibilityProperty: true }) === false) {
        frame = requestAnimationFrame(put)
        return
      }
      registry.set(Editor.focusAtom, null)
      const card = box.current === null ? null : Card.around(box.current)
      if (card !== null && box.current !== null) Card.show(card, box.current.getBoundingClientRect())
      else if (box.current !== null) Card.showInFlow(box.current)
      const clicked = registry.get(Editor.clickedAtom)
      // A rich text's tools stand before its text, and an empty list or picture has only the button that fills it.
      const first = [input, "select", "button"].map((selector) => box.current?.querySelector<HTMLElement>(selector)).find((element) => element != null)
      const target = first instanceof HTMLInputElement && first.type === "checkbox" && box.current !== null ? (Caret.tick(box.current, clicked === null || clicked === "beside" ? null : clicked.shown) ?? first) : first
      registry.set(Editor.clickedAtom, null)
      if (clicked === "beside") return
      target?.focus({ preventScroll: true })
      Ahead.land(target)
      if (clicked === null || target === undefined) return
      Caret.put(target, clicked)
      // In a long text the words that were clicked may lie far below its start.
      const caret = target?.isContentEditable === true ? document.getSelection()?.getRangeAt(0).getBoundingClientRect() : undefined
      if (card !== null && caret !== undefined && caret.height > 0) Card.show(card, caret)
    }
    frame = requestAnimationFrame(put)
    return () => cancelAnimationFrame(frame)
  }, [wanted, registry, box, input])
}
