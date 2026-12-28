import { useEffect, useId, useRef, useState } from "react"
import { useFitsWindow } from "./Menu.tsx"
import { PageTree } from "./PageTree.ts"

/**
 * Where a Page lies, found by typing a part of the folder's name. The arrow keys go through what fits, Enter takes it, leaving takes the only one that fits, and Escape keeps what was chosen. With one place to lie,
 * it only says which.
 */
export function PagePicker(props: {
  readonly id: string
  readonly places: ReadonlyArray<PageTree.Place>
  readonly value: string | null
  readonly onChange: (path: string | null) => void
  readonly describedBy?: string
  readonly invalid?: boolean
}) {
  const list = useId()
  /** What the person typed, or null while the list is closed. */
  const [typed, setTyped] = useState<string | null>(null)
  const [active, setActive] = useState(0)
  const chosen = props.places.find((place) => place.path === props.value)
  const found = typed === null ? props.places : props.places.filter((place) => PageTree.matches(typed, place.name))
  const open = (text = "") => {
    setTyped(text)
    setActive(text === "" ? Math.max(0, props.places.findIndex((place) => place.path === props.value)) : 0)
  }
  const choose = (place: PageTree.Place | undefined) => {
    setTyped(null)
    if (place !== undefined && place.path !== props.value) props.onChange(place.path)
  }
  const shared = { id: props.id, className: props.invalid === true ? "in bad" : "in", type: "text", "aria-invalid": props.invalid === true, "aria-describedby": props.describedBy } as const

  if (props.places.length === 1) return <input {...shared} readOnly value={chosen?.name ?? ""} />
  return (
    <span className="pk">
      <input
        {...shared}
        className={`${shared.className} pk-in`}
        role="combobox"
        autoComplete="off"
        aria-autocomplete="list"
        aria-expanded={typed !== null}
        aria-controls={list}
        aria-activedescendant={typed !== null && found.length > 0 ? `${list}-${active}` : undefined}
        placeholder={chosen?.name}
        value={typed ?? chosen?.name ?? ""}
        onFocus={() => open()}
        onClick={() => typed === null && open()}
        // The one place that fits what was typed is the one meant.
        onBlur={() => choose(typed !== null && typed.trim() !== "" && found.length === 1 ? found[0] : undefined)}
        onChange={(event) => open(event.currentTarget.value)}
        onKeyDown={(event) => {
          if (event.key === "ArrowDown" || event.key === "ArrowUp") {
            if (typed === null) open()
            else if (found.length > 0) setActive((active + (event.key === "ArrowDown" ? 1 : found.length - 1)) % found.length)
          } else if (event.key === "Enter" && typed !== null) choose(found[active])
          else if (event.key === "Escape" && typed !== null) setTyped(null)
          else return
          event.preventDefault()
        }}
      />
      {typed !== null && <Places id={list} places={found} active={active} chosen={props.value} onChoose={choose} />}
    </span>
  )
}

function Places(props: { readonly id: string; readonly places: ReadonlyArray<PageTree.Place>; readonly active: number; readonly chosen: string | null; readonly onChoose: (place: PageTree.Place) => void }) {
  const popover = useRef<HTMLDivElement>(null)
  useFitsWindow(popover)
  useEffect(() => {
    popover.current?.querySelector("[data-active]")?.scrollIntoView({ block: "nearest" })
  }, [props.active, props.places])
  return (
    <div ref={popover} id={props.id} className="menu" popover="manual" role="listbox" aria-label="Liegt unter">
      {props.places.map((place, index) => (
        <div
          key={place.path ?? ""}
          id={`${props.id}-${index}`}
          className="menu-i"
          role="option"
          aria-selected={place.path === props.chosen}
          data-active={index === props.active ? "" : undefined}
          // The input keeps the focus, whose loss closes the list.
          onMouseDown={(event) => event.preventDefault()}
          onClick={() => props.onChoose(place)}
        >
          {place.name}
          {place.trail !== "" && <small>{place.trail}</small>}
        </div>
      ))}
      {props.places.length === 0 && <p className="menu-i pk-none">Keine Seite heißt so.</p>}
    </div>
  )
}
