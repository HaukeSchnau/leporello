import { Fragment, type KeyboardEvent, useEffect, useId, useMemo, useRef, useState } from "react"
import { Icon, type IconName } from "./Icon.tsx"

// One list to choose from by searching: the cursor stands in the box, arrow keys move, Enter takes, Escape leaves.
// It knows nothing of links, so a Field that names Pages can use it with one tab of its own.

export interface Option {
  readonly id: string
  readonly title: string
  readonly detail?: string | undefined
  /** The words around what was found, where every second part is a match. */
  readonly excerpt?: ReadonlyArray<string> | undefined
  readonly picture?: string | undefined
  /** Stands where a picture would. */
  readonly icon?: IconName | undefined
  /** The heading it stands under, with those next to it of the same group. */
  readonly group?: string | undefined
}

export interface Tab<O extends Option = Option> {
  readonly key: string
  readonly label: string
  readonly options: (query: string) => ReadonlyArray<O>
  /** Where the person writes what they mean rather than looks for it: what the box shows as an example, and what is said below it by what they wrote so far. */
  readonly write?: { readonly example: string; readonly says: (query: string) => string }
}

/** How many a list shows. Whoever looks for one further down types a letter more. */
const SHOWN = 50

export function TargetSearch<O extends Option = Option>(props: {
  readonly tabs: ReadonlyArray<Tab<O>>
  readonly label: string
  readonly placeholder: string
  readonly start?: string
  readonly startTab?: string
  /** What the typed text is by itself, such as an address. It stands first. */
  readonly typed?: (text: string) => O | undefined
  readonly onChoose: (option: O) => void
  /** Takes what was typed as the person goes on to something else. The search closes once their press is over. */
  readonly onLeave?: (option: O) => void
  readonly onClose: () => void
  /** What Enter would take now, for a window whose own button takes it too. */
  readonly onMarked?: (option: O | undefined) => void
  readonly onQuery?: (query: string) => void
  /** What to say below the list in place of how many there are, such as that more is on its way. */
  readonly note?: string | undefined
  /** What the button that closes it says, or null in a window whose own button does. */
  readonly close?: string | null
}) {
  const id = useId()
  const box = useRef<HTMLDivElement>(null)
  const input = useRef<HTMLInputElement>(null)
  const [query, setQuery] = useState(props.start ?? "")
  const [at, setAt] = useState(0)
  const [moved, setMoved] = useState(false)
  const [chosen, setChosen] = useState(props.startTab)
  const tab = props.tabs.find(({ key }) => key === chosen) ?? props.tabs[0]
  const typed = props.typed?.(query)
  const all = useMemo(() => tab?.options(query) ?? [], [tab, query])
  const options = [...(typed === undefined ? [] : [typed]), ...all.slice(0, SHOWN)]
  // What is marked is what Enter and the window's button take, so nothing is before the person has said what they look for.
  const active = query.trim() === "" && !moved ? undefined : options[Math.min(at, options.length - 1)]
  const { onMarked } = props
  useEffect(() => onMarked?.(active), [onMarked, active?.id])
  useEffect(() => {
    document.getElementById(`${id}-${at}`)?.scrollIntoView({ block: "nearest" })
  }, [id, at])
  useEffect(() => {
    box.current?.scrollIntoView({ block: "nearest" })
  }, [])

  const onKeyDown = (event: KeyboardEvent) => {
    if (event.nativeEvent.isComposing) return
    if (event.key === "ArrowDown" || event.key === "ArrowUp") {
      setMoved(true)
      if (active !== undefined) setAt(event.key === "ArrowDown" ? Math.min(at + 1, options.length - 1) : Math.max(0, at - 1))
    }
    else if (event.key === "Enter") {
      if (active !== undefined) props.onChoose(active)
    } else if (event.key === "Escape" && props.close !== null) props.onClose()
    else return
    // Enter would send a form around it, and Escape close the dialog it is in.
    event.preventDefault()
    event.stopPropagation()
  }

  return (
    <div
      className="tg"
      ref={box}
      onBlur={(event) => {
        // Whoever typed an address and goes on meant it.
        if (typed !== undefined && !event.currentTarget.contains(event.relatedTarget)) props.onLeave?.(typed)
      }}
    >
      <div className="tg-top">
        <input
          ref={input}
          autoFocus
          // The address so far goes with the first letter typed, and stays for whoever only mends it.
          onFocus={(event) => event.currentTarget.select()}
          className="in"
          role="combobox"
          aria-label={props.label}
          placeholder={tab?.write?.example ?? props.placeholder}
          autoComplete="off"
          aria-expanded="true"
          aria-controls={id}
          aria-activedescendant={active === undefined ? undefined : `${id}-${options.indexOf(active)}`}
          value={query}
          onChange={(event) => {
            setQuery(event.currentTarget.value)
            props.onQuery?.(event.currentTarget.value)
            setAt(0)
          }}
          onKeyDown={onKeyDown}
        />
        {props.close !== null && (
          <button className="chipbtn" type="button" onClick={props.onClose}>
            {props.close ?? "Abbrechen"}
          </button>
        )}
      </div>
      {props.tabs.length > 1 && (
        <div className="lib-kinds" role="group" aria-label="Zeigen">
          {props.tabs.map(({ key, label }) => (
            <button
              className="btn-sm"
              type="button"
              key={key}
              aria-pressed={key === tab?.key}
              onClick={() => {
                setChosen(key)
                setAt(0)
                input.current?.focus()
              }}
            >
              {label}
            </button>
          ))}
        </div>
      )}
      <div id={id} role="listbox" aria-label={tab?.label ?? props.label}>
        {options.map((option, i) => (
          <Fragment key={option.id}>
          {option.group !== undefined && option.group !== options[i - 1]?.group && <div className="tg-g" role="presentation">{option.group}</div>}
          <button id={`${id}-${i}`} role="option" type="button" tabIndex={-1} aria-selected={option === active} onMouseDown={(event) => event.preventDefault()} onClick={() => props.onChoose(option)}>
            {option.picture !== undefined ? <img className="lk-pic" src={option.picture} alt="" loading="lazy" /> : option.icon !== undefined && <span className="lk-pic lk-ico"><Icon name={option.icon} /></span>}
            <span className="lk-t">
              <span>{option.title}</span>
              {option.detail !== undefined && <small>{option.detail}</small>}
              {option.excerpt !== undefined && <small className="tg-ex">{option.excerpt.map((part, at) => (at % 2 === 1 ? <mark key={at}>{part}</mark> : part))}</small>}
            </span>
          </button>
          </Fragment>
        ))}
      </div>
      <span className="hint" role="status">
        {props.note !== undefined ? props.note : tab?.write !== undefined ? (typed === undefined ? tab.write.says(query) : "") : options.length === 0 ? "Nichts passt dazu." : all.length > SHOWN ? `${SHOWN} von ${all.length.toLocaleString("de-DE")}. Tipp weiter, um sie einzugrenzen.` : ""}
      </span>
    </div>
  )
}
