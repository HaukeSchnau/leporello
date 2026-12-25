import { type ReactNode, useEffect, useLayoutEffect, useRef } from "react"

// The panel's one menu: the Kit's Section types, and what a rich text can insert. It opens with the
// focus on its first item, the arrow keys go round, Escape closes it, and it always fits the window.

/**
 * Opens a popover beside the button before it, below or above, wherever the window has more room, and
 * keeps it inside the window while the page scrolls. What does not fit scrolls in it.
 */
export const useFitsWindow = (ref: { readonly current: HTMLElement | null }) => {
  useLayoutEffect(() => {
    const popover = ref.current
    const button = popover?.parentElement?.querySelector<HTMLElement>("[aria-expanded]")
    if (popover === null || popover === undefined || button === null || button === undefined) return
    const place = () => {
      const [edge, gap] = [8, 6]
      const [width, height] = [document.documentElement.clientWidth, window.innerHeight]
      const at = button.getBoundingClientRect()
      const below = height - at.bottom - gap - edge
      const above = at.top - gap - edge
      const up = below < Math.min(popover.scrollHeight, 320) && above > below
      const room = Math.min(Math.max(up ? above : below, 120), height - 2 * edge)
      popover.style.maxHeight = `${room}px`
      const size = Math.min(popover.scrollHeight, room)
      popover.style.top = `${Math.max(edge, Math.min(up ? at.top - gap - size : at.bottom + gap, height - edge - size))}px`
      popover.style.left = `${Math.max(edge, Math.min(at.left, width - edge - popover.offsetWidth))}px`
    }
    popover.showPopover()
    place()
    window.addEventListener("scroll", place, { capture: true, passive: true })
    window.addEventListener("resize", place)
    return () => {
      window.removeEventListener("scroll", place, { capture: true })
      window.removeEventListener("resize", place)
    }
  }, [ref])
}

/** The menu of the button that stands before it in the same element. */
export function Menu(props: { readonly id: string; readonly label: string; readonly onClose: () => void; readonly children: ReactNode }) {
  const menu = useRef<HTMLDivElement>(null)
  useFitsWindow(menu)
  useEffect(() => {
    menu.current?.querySelector<HTMLButtonElement>("[role=menuitem]")?.focus()
  }, [])
  return (
    <div
      ref={menu}
      id={props.id}
      className="menu"
      popover="manual"
      role="menu"
      aria-label={props.label}
      onKeyDown={(event) => {
        const items = [...(menu.current?.querySelectorAll<HTMLButtonElement>("[role=menuitem]") ?? [])]
        const at = items.findIndex((item) => item === document.activeElement)
        if (event.key === "Escape") props.onClose()
        else if (event.key === "ArrowDown") items[(at + 1) % items.length]?.focus()
        else if (event.key === "ArrowUp") items[(at - 1 + items.length) % items.length]?.focus()
        else return
        event.preventDefault()
      }}
    >
      {props.children}
    </div>
  )
}

export function MenuItem(props: { readonly onChoose: () => void; readonly children: ReactNode }) {
  return (
    <button className="menu-i" type="button" role="menuitem" onClick={props.onChoose}>
      {props.children}
    </button>
  )
}
