import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { useContext, useEffect, useId, useState } from "react"
import type { Api } from "./Api.ts"
import { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"
import { Link } from "./Link.ts"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import { SectionLinks } from "./SectionLinks.ts"

// Where a link leads, picked or typed in a person's words. The link Fields in the card and the rich
// text's link dialog share it.

/** A Section of the open Page is a kind of its own: the person looks for it by the name in the outline, not by the Page it is on. */
type Target = Link.Kind | "section"

const KINDS: ReadonlyArray<readonly [Target, string]> = [
  ["page", "Seite dieser Website"],
  ["section", "Abschnitt auf dieser Seite"],
  ["file", "Datei, zum Beispiel eine PDF"],
  ["email", "E-Mail-Adresse"],
  ["tel", "Telefonnummer"],
  ["web", "Andere Website"],
]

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

export function LinkPicker(props: {
  /** The stored target, or null for none. */
  readonly value: string | null
  readonly onChange: (href: string | null) => void
  /** The person finished: a choice is made, or the text input is left. */
  readonly onSettle?: () => void
  /** What an empty link means here, or undefined when one has to be set. */
  readonly none?: string | undefined
  /** A problem or hint from outside, shown when the picker has none of its own. */
  readonly problem?: string | undefined
  readonly help?: string | undefined
  readonly autoFocus?: boolean
}) {
  const { value, onChange } = props
  const id = useId()
  const { pages, files, open, sectionsOf, sectionAt } = useTargets()
  const kindOf = (href: string | null): Target | null =>
    href === null ? null : open !== null && Link.reference(href) === open.page && Link.isSection(Link.fragment(href)) ? "section" : Link.kindOf(href)
  const [kind, setKind] = useState<Target | null>(kindOf(value))
  const [text, setText] = useState(value === null ? "" : Link.textOf(value))
  const [shown, setShown] = useState(value)
  // An undo changes the target from outside; what was typed stays while it is still what the target says.
  if (shown !== value) {
    setShown(value)
    setKind(kindOf(value))
    setText(value === null ? "" : Link.textOf(value))
  }
  const change = (next: string | null) => {
    setShown(next)
    if (next !== value) onChange(next)
  }
  // A choice is an undo step of its own, also right after typing.
  const pick = (next: string | null) => {
    props.onSettle?.()
    change(next)
    props.onSettle?.()
  }

  const target = value === null ? null : Link.reference(value)
  const page = pages.find((candidate) => candidate.id === target)
  const file = files?.find((candidate) => candidate.id === target)
  const typed = kind === "email" || kind === "tel" || kind === "web" ? kind : null
  // Where on the Page it leads: a Section, or an anchor of the Site's own that no person picks here.
  const place = value === null ? null : Link.fragment(value)
  const on = kind === "section" ? open?.page : page?.id
  const sections = kind === "section" ? (open?.sections ?? []) : page === undefined || page.id === open?.page ? [] : sectionsOf(page.id)
  const sectionGone = value !== null && Link.isSection(place) && sectionAt(value) === undefined
  const gone =
    target === null
      ? undefined
      : kind === "page" && page === undefined
        ? "Die Seite, zu der dieser Link führte, gibt es nicht mehr. Wähl eine andere."
        : (kind === "page" || kind === "section") && sectionGone
          ? "Den Abschnitt, zu dem dieser Link führte, gibt es auf der Seite nicht mehr. Wähl einen anderen."
        : kind === "file" && files !== null && file === undefined
          ? "Die Datei, zu der dieser Link führte, gibt es nicht mehr. Wähl eine andere."
          : undefined
  const problem = gone ?? (typed !== null && value !== null && !Link.isHref(value) ? Link.NOT_A_TARGET[typed] : props.problem)
  const hint = kind === "page" && page !== undefined && Object.keys(page.urls).length === 0 ? "Diese Seite ist noch nicht online. Der Link führt erst dorthin, wenn du sie veröffentlichst." : props.help
  const described = { "aria-invalid": problem !== undefined, "aria-describedby": `${id}-about` }
  const className = problem === undefined ? "in" : "in bad"

  return (
    <div className="lk">
      <select
        className="in"
        aria-label="Der Link führt zu"
        autoFocus={props.autoFocus}
        value={kind ?? ""}
        onChange={(event) => {
          const next = KINDS.find(([name]) => name === event.currentTarget.value)?.[0] ?? null
          setKind(next)
          setText("")
          // The old target is of another kind, so it goes; the next one is picked or typed below.
          pick(null)
        }}
      >
        <option value="" disabled={props.none === undefined}>
          {props.none ?? "Bitte wählen …"}
        </option>
        {KINDS.filter(([name]) => name !== "section" || kind === "section" || (open !== null && open.sections.length > 0)).map(([name, label]) => (
          <option key={name} value={name}>
            {label}
          </option>
        ))}
      </select>
      {kind === "page" && (
        <select className={className} aria-label="Seite" {...described} value={value === null ? "" : page === undefined ? "gone" : page.id} onChange={(event) => pick(event.currentTarget.value)}>
          <option value="" disabled>
            Seite auswählen …
          </option>
          {value !== null && page === undefined && (
            <option value="gone" disabled>
              Seite nicht mehr da
            </option>
          )}
          {PageTree.entries(pages).map(({ page: entry, depth }) => (
            <option key={entry.id} value={entry.id}>
              {"\u2003".repeat(depth)}
              {entry.title ?? PageTree.url(entry.path)}
              {Object.keys(entry.urls).length === 0 ? " (noch nicht online)" : ""}
            </option>
          ))}
        </select>
      )}
      {(kind === "section" || (kind === "page" && (sections.length > 0 || sectionGone))) && (
        <select
          className={className}
          aria-label={kind === "section" ? "Abschnitt" : "Stelle auf der Seite"}
          {...described}
          value={sectionGone ? "gone" : (place ?? "")}
          onChange={(event) => on !== undefined && pick(event.currentTarget.value === "" ? on : `${on}#${event.currentTarget.value}`)}
        >
          <option value="" disabled={kind === "section"}>
            {kind === "section" ? "Abschnitt auswählen …" : "Anfang der Seite"}
          </option>
          {sectionGone && (
            <option value="gone" disabled>
              Abschnitt nicht mehr da
            </option>
          )}
          {place !== null && !Link.isSection(place) && <option value={place}>Stelle „{place}“</option>}
          {sections.map((section) => (
            <option key={section.id} value={section.id}>
              {section.label}
            </option>
          ))}
        </select>
      )}
      {kind === "file" && (
        <select className={className} aria-label="Datei" {...described} value={value === null ? "" : gone === undefined ? (target ?? "") : "gone"} onChange={(event) => pick(event.currentTarget.value)}>
          <option value="" disabled>
            {files?.length === 0 ? "In der Mediathek ist noch keine Datei" : "Datei auswählen …"}
          </option>
          {gone !== undefined && (
            <option value="gone" disabled>
              Datei nicht mehr da
            </option>
          )}
          {(["pdf", "audio", "video", "image"] as const).map((kind) => (
            <Files key={kind} label={Kind.PLURAL[kind]} files={(files ?? []).filter((entry) => Kind.of(entry.type) === kind)} />
          ))}
        </select>
      )}
      {typed !== null && (
        <input
          key={typed}
          className={className}
          type={typed === "web" ? "text" : typed}
          inputMode={typed === "web" ? "url" : undefined}
          aria-label={KINDS.find(([name]) => name === typed)?.[1]}
          placeholder={typed === "email" ? "name@beispiel.de" : typed === "tel" ? "04651 12345" : "www.beispiel.de"}
          {...described}
          value={text}
          onChange={(event) => {
            setText(event.currentTarget.value)
            change(Link.hrefFor(typed, event.currentTarget.value, value))
          }}
          onBlur={props.onSettle}
        />
      )}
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

function Files(props: { readonly label: string; readonly files: ReadonlyArray<Api.MediaFile> }) {
  return props.files.length === 0 ? null : (
    <optgroup label={props.label}>
      {props.files.map((file) => (
        <option key={file.id} value={file.id}>
          {Link.fileName(file)}
        </option>
      ))}
    </optgroup>
  )
}
