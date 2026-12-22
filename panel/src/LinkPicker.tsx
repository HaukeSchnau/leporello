import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { useContext, useEffect, useId, useState } from "react"
import type { Api } from "./Api.ts"
import { Library } from "./Library.ts"
import { Link } from "./Link.ts"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"

// Where a link leads, picked or typed in a person's words. The link Fields in the card and the rich
// text's link dialog share it.

const KINDS: ReadonlyArray<readonly [Link.Kind, string]> = [
  ["page", "Seite dieser Website"],
  ["file", "Datei, zum Beispiel eine PDF"],
  ["email", "E-Mail-Adresse"],
  ["tel", "Telefonnummer"],
  ["web", "Andere Website"],
]

const NO_PAGES: ReadonlyArray<Api.PageSummary> = []

/** The Pages and files a link can lead to; `files` is null until the library is read. */
export const useTargets = () => {
  const registry = useContext(RegistryContext)
  const auth = useAtomValue(Panel.authAtom)
  const library = useAtomValue(Library.libraryAtom)
  useEffect(() => Library.load(registry), [registry])
  return { pages: auth.kind === "in" ? auth.pages : NO_PAGES, files: library.kind === "loaded" ? library.files : null }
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
  const { pages, files } = useTargets()
  const [kind, setKind] = useState<Link.Kind | null>(value === null ? null : Link.kindOf(value))
  const [text, setText] = useState(value === null ? "" : Link.textOf(value))
  const [shown, setShown] = useState(value)
  // An undo changes the target from outside; what was typed stays while it is still what the target says.
  if (shown !== value) {
    setShown(value)
    setKind(value === null ? null : Link.kindOf(value))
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
  const gone =
    target === null
      ? undefined
      : kind === "page" && page === undefined
        ? "Die Seite, zu der dieser Link führte, gibt es nicht mehr. Wähl eine andere."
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
        {KINDS.map(([name, label]) => (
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
          {gone !== undefined && (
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
          <Files label="PDF" files={(files ?? []).filter((entry) => !entry.type.startsWith("image/"))} />
          <Files label="Bilder" files={(files ?? []).filter((entry) => entry.type.startsWith("image/"))} />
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
