// The fields card beside the page scrolls in itself, below its tabs, and never moves the page.

import { covered } from "./Bar.tsx"

/** The card around an element, while it scrolls in itself. On a narrow screen it lies in the flow. */
export const around = (element: Element): HTMLElement | null => {
  const card = element.closest<HTMLElement>(".ws-card")
  return card !== null && getComputedStyle(card).position === "sticky" ? card : null
}

/** Scrolls the card so that what stands at `box` is in sight: its start when it is too tall for the card. */
export const show = (card: HTMLElement, box: { readonly top: number; readonly bottom: number }) => {
  const { top, bottom } = card.getBoundingClientRect()
  const from = Math.max(top, card.querySelector(".form-tabs")?.getBoundingClientRect().bottom ?? 0) + 12
  if (box.top >= from && box.bottom <= bottom - 12) return
  const room = bottom - 12 - from - (box.bottom - box.top)
  card.scrollTop += box.top - from - Math.max(0, room / 3)
}

/** Scrolls the panel to a Field where the card lies in the flow: to the start of the card when the Field shows with it, so nothing of the page above stands there instead. */
export const showInFlow = (field: Element) => {
  const card = field.closest(".seite-card")
  if (card === null || field.getBoundingClientRect().bottom - card.getBoundingClientRect().top > window.innerHeight - covered() - 8) return field.scrollIntoView({ block: "center" })
  const toStart = () => window.scrollBy({ top: card.getBoundingClientRect().top - covered() - 8, behavior: "instant" })
  toStart()
  // A part of the bar goes as the page scrolls.
  toStart()
}

export * as Card from "./Card.ts"
