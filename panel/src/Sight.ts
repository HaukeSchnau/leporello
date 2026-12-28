// What one is about to write in is in sight, whole, with what belongs to it: a photo above its description, the label
// and the hint of a box. A press on the edge of a box that lies half below the column or the window brings the rest.

import { covered } from "./Bar.tsx"
import { Card } from "./Card.ts"
import { afterPress } from "./Scroll.ts"

/** Free around what was brought, and in the column below a new entry, whose next Fields and button come there. */
const EDGE = 12
export const ROOM = 96

const BOX = "input:not([type=file], [type=checkbox], [type=radio]), textarea, select"

/**
 * Scrolls what scrolls the element, a window, the card or the panel, no further than it takes to have it in sight with
 * `room` below it. Of what is too tall the start shows.
 */
export const bring = (element: Element, room = EDGE) => {
  const inWindow = element.closest<HTMLElement>(".dlg-scroll")
  const around = inWindow ?? Card.around(element)
  // A window has its buttons at its foot, outside of what scrolls.
  if (inWindow !== null) room = EDGE
  const { top, bottom } = around?.getBoundingClientRect() ?? { top: covered(), bottom: window.innerHeight }
  const from = Math.max(top, around?.querySelector(".form-tabs")?.getBoundingClientRect().bottom ?? 0) + EDGE
  const box = element.getBoundingClientRect()
  const over = box.bottom + room - bottom
  const by = box.top < from || box.bottom - box.top + room > bottom - from ? box.top - from : Math.min(Math.max(0, over), box.top - from)
  if (around === null) window.scrollBy({ top: by, behavior: "instant" })
  else around.scrollTop += by
}

/** Brings each box that takes the cursor, once the press that gave it is over. In the flow of a phone the browser does. */
export const watch = () =>
  document.addEventListener("focusin", ({ target }) => {
    if (!(target instanceof Element) || !target.matches(BOX)) return
    const scroller = target.closest<HTMLElement>(".dlg-scroll") ?? Card.around(target)
    if (scroller === null) return
    afterPress(() => {
      if (document.activeElement !== target) return
      const whole = target.closest(".tile, .fld, .cap") ?? target
      bring(whole.getBoundingClientRect().height + 2 * EDGE > scroller.clientHeight ? target : whole)
    })
  })

export * as Sight from "./Sight.ts"
