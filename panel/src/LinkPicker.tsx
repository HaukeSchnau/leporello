import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { useCallback, useContext, useEffect, useId, useMemo, useRef, useState } from "react"
import type { Api } from "./Api.ts"
import type { Editor } from "./Editor.ts"
import { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"
import { Link } from "./Link.ts"
import { NewVersion, WHAT_IT_DOES } from "./NewVersion.tsx"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import { SectionLinks } from "./SectionLinks.ts"
import { type Option, type Tab, TargetSearch } from "./TargetSearch.tsx"
import { Targets } from "./Targets.ts"

// Where a link leads. The person searches for it and picks it, or types an address: the search takes a website,
// an email address and a phone number too. The link Fields in the card and the rich text's link dialog share it.

const NO_PAGES: ReadonlyArray<Api.PageSummary> = []

/** The Pages, their Sections and the files a link can lead to; `files` is null until the library is read. */
export const useTargets = () => {
  const registry = useContext(RegistryContext)
  const auth = useAtomValue(Panel.authAtom)
  const library = useAtomValue(Library.libraryAtom)
  useEffect(() => Library.load(registry), [registry])
  const open = useAtomValue(SectionLinks.openAtom)
  const pages = auth.kind === "in" ? auth.pages : NO_PAGES
  /** The Sections of a Page: the open one's as its draft has them, another's as they are online. */
  const sectionsOf = (id: string | null) => {
    const page = pages.find((candidate) => candidate.id === id)
    if (open !== null && open.page === id) return open.sections
    return page === undefined || auth.kind !== "in" ? [] : SectionLinks.ofPage(page, auth.dump.sectionTypes)
  }
  /** The Section a link leads to, unless it leads to none or to one that is gone. */
  const sectionAt = (href: string) => sectionsOf(Link.reference(href)).find((section) => section.id === Link.fragment(href))
  return { pages, files: library.kind === "loaded" ? library.files : null, open, sectionsOf, sectionAt }
}

/** Where an address is written. It takes what the search takes everywhere, and says so before anyone tries. */
const WEBSITE: Tab = {
  key: "website",
  label: "Andere Website",
  options: () => [],
  write: { example: "www.beispiel.de", says: (query) => (query.trim() === "" ? "Auch eine E-Mail-Adresse oder Telefonnummer." : Link.NOT_A_TARGET[query.includes("@") ? "email" : "web"]) },
}

/** Runs something once the press that is under way is over, or at once when there is none. */
const usePressing = () => {
  const isDown = useRef(false)
  useEffect(() => {
    const stop = new AbortController()
    window.addEventListener("pointerdown", () => void (isDown.current = true), { capture: true, signal: stop.signal })
    window.addEventListener("pointerup", () => void (isDown.current = false), { capture: true, signal: stop.signal })
    return () => stop.abort()
  }, [])
  return (then: () => void) => {
    if (!isDown.current) return then()
    // The click comes right after the pointer goes up, before a timeout does.
    window.addEventListener("pointerup", () => setTimeout(then), { once: true })
  }
}

export function LinkPicker(props: {
  /** The stored target, or null for none. */
  readonly value: string | null
  readonly onChange: (href: string | null) => void
  /** The person finished: a choice is made. */
  readonly onSettle?: () => void
  /** What an empty link means here, or undefined when one has to be set. */
  readonly none?: string | undefined
  /** A problem or hint from outside, shown when the picker has none of its own. */
  readonly problem?: string | undefined
  readonly help?: string | undefined
  /** Whether an address is what is most likely wanted, as where the other entries of the list all lead to other websites. */
  readonly toWebsite?: boolean
  /** What the search has marked, which the window's own button takes. */
  readonly onMarked?: (href: string | undefined) => void
  /** In a window that asks for nothing else: the search is open with the cursor in it, and the window's own button closes it. */
  readonly autoFocus?: boolean
  /** Exchanges the document the link leads to. The window for a link in a text gives none, since it would go with what is chosen there. */
  readonly controller?: Editor.Controller
}) {
  const { value } = props
  const id = useId()
  const change = useRef<HTMLButtonElement>(null)
  const pressing = usePressing()
  const { pages, files, open, sectionsOf, sectionAt } = useTargets()
  const auth = useAtomValue(Panel.authAtom)
  const templates = auth.kind === "in" ? auth.dump.templates : undefined
  const [searching, setSearching] = useState(props.autoFocus === true && value === null)
  // A choice is an undo step of its own.
  const pick = (next: string | null) => {
    props.onSettle?.()
    if (next !== value) props.onChange(next)
    props.onSettle?.()
  }
  const { onMarked } = props
  const mark = useCallback((option: Option | undefined) => onMarked?.(option?.id), [onMarked])
  const close = () => {
    setSearching(false)
    onMarked?.(undefined)
    // In a dialog that asks for nothing else, the next key finishes it.
    requestAnimationFrame(() => (props.autoFocus === true ? change.current?.closest("form")?.querySelector<HTMLElement>("[type=submit]") : change.current)?.focus())
  }
  const tabs = useMemo((): ReadonlyArray<Tab> => {
    const here = open?.sections ?? []
    return [
      { key: "pages", label: "Seiten", options: (query) => Targets.pages(pages, query).map((page) => Targets.pageOption(page, templates)) },
      { key: "documents", label: "Dokumente", options: Targets.files(files ?? [], (kind) => kind !== "image") },
      { key: "photos", label: "Fotos", options: Targets.files(files ?? [], (kind) => kind === "image") },
      WEBSITE,
      ...(open === null || here.length === 0
        ? []
        : [{ key: "sections", label: "Auf dieser Seite", options: (query: string) => here.filter((section) => PageTree.matches(query, section.label)).map((section): Option => ({ id: `${open.page}#${section.id}`, title: section.label })) }]),
    ]
  }, [pages, files, open, templates])

  const kind = value === null ? null : Link.kindOf(value)
  const target = value === null ? null : Link.reference(value)
  const page = pages.find((candidate) => candidate.id === target)
  const file = files?.find((candidate) => candidate.id === target)
  // Where on the Page it leads: a Section, or an anchor of the Site's own that no person picks here.
  const place = value === null ? null : Link.fragment(value)
  const sections = page === undefined ? [] : sectionsOf(page.id)
  const section = value === null ? undefined : sectionAt(value)
  const sectionGone = Link.isSection(place) && section === undefined
  const gone =
    kind === "page" && page === undefined
      ? "Die Seite, zu der dieser Link führte, gibt es nicht mehr. Wähl eine andere."
      : kind === "page" && sectionGone
        ? "Den Abschnitt, zu dem dieser Link führte, gibt es auf der Seite nicht mehr. Wähl einen anderen."
        : kind === "file" && files !== null && file === undefined
          ? "Die Datei, zu der dieser Link führte, gibt es nicht mehr. Wähl eine andere."
          : undefined
  const problem = gone ?? (kind !== null && kind !== "page" && kind !== "file" && value !== null && !Link.isHref(value) ? Link.NOT_A_TARGET[kind] : props.problem)
  const document = props.controller !== undefined && file !== undefined && file.readOnly !== true && Kind.of(file.type) !== "image" ? file : undefined
  // Until the library is read, what a document brings with it has its room already.
  const isComing = kind === "file" && files === null
  const hint = kind === "page" && page !== undefined && Object.keys(page.urls).length === 0 ? "Diese Seite ist noch nicht online. Der Link führt erst dorthin, wenn du sie veröffentlichst." : document === undefined && !(isComing && props.controller !== undefined) ? props.help : [props.help, WHAT_IT_DOES].filter(Boolean).join(" ")
  const shown = value === null ? null : page !== undefined ? Targets.pageOption(page, templates) : file !== undefined ? Targets.fileOption(file) : isComing ? { id: value, title: "\u00a0", detail: "\u00a0" } : { id: value, title: gone === undefined ? Link.textOf(value) : "Nicht mehr da", detail: undefined }

  return (
    <div className="lk">
      {shown !== null && !searching && (
        <div className="lk-now" aria-describedby={`${id}-about`} role="group" aria-label="Führt zu">
          {file?.thumbnail != null && <img className="lk-pic" src={file.thumbnail} alt="" />}
          <span className="lk-t">
            <b>{shown.title}</b>
            {shown.detail !== undefined && <small>{shown.detail}</small>}
          </span>
        </div>
      )}
      {searching ? (
        <TargetSearch
          tabs={tabs}
          label="Wohin soll der Link führen?"
          placeholder="Suchen"
          start={kind !== null && kind !== "page" && kind !== "file" && value !== null ? Link.textOf(value) : ""}
          startTab={kind === "file" ? (file !== undefined && Kind.of(file.type) === "image" ? "photos" : "documents") : kind === "web" || (value === null && props.toWebsite === true) ? WEBSITE.key : "pages"}
          {...(props.autoFocus === true ? { close: null } : {})}
          typed={(text) => Targets.typed(text, value)}
          onChoose={(option) => {
            pick(option.id)
            close()
          }}
          onLeave={(option) => {
            pick(option.id)
            // Closing now would move what the person is pressing.
            pressing(() => setSearching(false))
          }}
          onClose={close}
          onMarked={mark}
        />
      ) : (
        <div className="img-acts">
          <button ref={change} className="btn-sm" type="button" autoFocus={props.autoFocus === true && value !== null} onClick={() => setSearching(true)}>
            {value === null ? "Ziel wählen" : "Anderes Ziel wählen"}
          </button>
          {value !== null && props.none !== undefined && (
            <button className="btn-sm" type="button" onClick={() => pick(null)}>
              Entfernen
            </button>
          )}
          {document !== undefined && props.controller !== undefined && <NewVersion file={document.id} type={document.type} name={Link.fileName(document)} controller={props.controller} />}
          {isComing && props.controller !== undefined && <span className="btn-sm dk-new lk-room" aria-hidden="true">Neue Fassung</span>}
        </div>
      )}
      {!searching && page !== undefined && page.id !== open?.page && (sections.length > 0 || sectionGone) && (
        <>
          <label className="fld-l" htmlFor={`${id}-place`}>
            Stelle auf der Seite
          </label>
          <select
            id={`${id}-place`}
            className={problem === undefined ? "in" : "in bad"}
            aria-invalid={problem !== undefined}
            aria-describedby={`${id}-about`}
            value={sectionGone ? "gone" : (place ?? "")}
            onChange={(event) => pick(event.currentTarget.value === "" ? page.id : `${page.id}#${event.currentTarget.value}`)}
          >
            <option value="">Anfang der Seite</option>
            {sectionGone && (
              <option value="gone" disabled>
                Abschnitt nicht mehr da
              </option>
            )}
            {place !== null && !Link.isSection(place) && <option value={place}>Stelle „{place}“</option>}
            {sections.map(({ id: at, label }) => (
              <option key={at} value={at}>
                {label}
              </option>
            ))}
          </select>
        </>
      )}
      {!searching && page !== undefined && page.id === open?.page && section !== undefined && <span className="hint">Abschnitt auf dieser Seite: {section.label}</span>}
      <div className="fld-about" id={`${id}-about`}>
        {problem === undefined ? (
          hint !== undefined && <span className="hint">{hint}</span>
        ) : (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {problem}
          </span>
        )}
      </div>
    </div>
  )
}
