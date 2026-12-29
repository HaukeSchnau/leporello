import type { Page } from "@playwright/test"

// Watches where everything one can press lies, on every frame between an act and the moment nothing is on its way any
// more. What was on the screen before a keystroke or a press has to lie where it lay: a hand is on its way there.

/** One thing that lay elsewhere: what it is, and how far it went at most. */
export interface Moved {
  readonly what: string
  readonly by: readonly [number, number]
}

interface Watch {
  readonly begin: () => void
  readonly end: () => ReadonlyArray<Moved & { readonly below: boolean }>
  readonly flying: () => number
  /** Whether something still glides to its place, such as the card of a Page that opens. What follows the scrolling, such as a shade, always runs. */
  readonly gliding: () => boolean
}

declare global {
  interface Window {
    stillness: Watch
  }
}

const install = () => {
  const PRESSED = "a[href], button:not([role=option]), summary, select, textarea, input:not([type=hidden], [type=file]), label:has(input[type=file]), [role=menuitem], [contenteditable=true]"
  let flying = 0
  const fetched = window.fetch
  window.fetch = async (...args) => {
    flying++
    try {
      return await fetched(...args)
    } finally {
      flying--
    }
  }
  const sent = XMLHttpRequest.prototype.send
  XMLHttpRequest.prototype.send = function (...args) {
    flying++
    this.addEventListener("loadend", () => void flying--)
    return sent.apply(this, args)
  }

  const nameOf = (element: Element) => (element.getAttribute("aria-label") ?? (element.textContent?.trim() || element.getAttribute("placeholder")) ?? "").replace(/\s+/g, " ").slice(0, 60) || (element instanceof HTMLElement ? (element.closest(".fld")?.querySelector(".fld-l")?.textContent ?? "") : "")
  const called = (element: Element) => `${element.localName}${element.getAttribute("role") === null ? "" : `[${element.getAttribute("role")}]`} „${nameOf(element)}“`
  /** Whether a press on its middle reaches it: it is on the screen, and nothing lies over it. */
  const isReachable = (element: Element, box: DOMRect) => {
    const [x, y] = [box.left + box.width / 2, box.top + box.height / 2]
    if (box.width < 2 || box.height < 2 || x < 0 || y < 0 || x >= innerWidth || y >= innerHeight) return false
    const hit = document.elementFromPoint(x, y)
    return hit !== null && (element.contains(hit) || hit.contains(element))
  }

  /** A box to write in is what its frame shows of it, which scrolls once it is full. */
  const boxOf = (element: Element) => (element.closest(".grow, .rt-body") ?? element).getBoundingClientRect()
  /** The hits of a search are its answer and change with it, and what stands on the page itself moves with what the page says. */
  const isAnswer = (element: Element) => element.closest(".img-lib, [role=listbox], .seite, .la") !== null
  const ancestors = (element: Element): ReadonlyArray<Element> => (element.parentElement === null ? [] : [element.parentElement, ...ancestors(element.parentElement)])

  interface Seen {
    readonly element: Element
    readonly what: string
    readonly around: ReadonlyArray<Element>
    readonly box: DOMRect
    by: [number, number]
  }
  let seen: Array<Seen> = []
  let hand = 0
  let frame = 0
  const look = () => {
    const window = [...document.querySelectorAll("dialog:modal")].at(-1)
    for (const one of seen) {
      // Nobody presses what lies behind a window.
      if (window !== undefined && !window.contains(one.element)) continue
      let element: Element | undefined = one.element
      if (!element.isConnected) {
        // A list that renders again may have put another element in its place. It is the same thing to a person.
        if (one.around.some((other) => other.localName === "dialog" && !other.isConnected)) continue
        const around = one.around.find((other) => other.isConnected) ?? document.body
        const same = around === document.body ? [] : [...around.querySelectorAll(element.localName)].filter((other) => called(other) === one.what)
        element = same.length === 1 ? same[0] : undefined
      }
      const box = element === undefined ? undefined : boxOf(element)
      if (box === undefined || box.width === 0) continue
      const [left, right, top] = [box.left - one.box.left, box.right - one.box.right, box.top - one.box.top]
      // One that grows to a side keeps the other, and one that lay there is still under the hand.
      const across = Math.abs(left) < Math.abs(right) ? left : right
      if (Math.abs(across) > Math.abs(one.by[0])) one.by[0] = across
      if (Math.abs(top) > Math.abs(one.by[1])) one.by[1] = top
    }
    frame = requestAnimationFrame(look)
  }
  window.addEventListener("pointerdown", (event) => void (hand = event.clientY), true)
  window.stillness = {
    begin: () => {
      cancelAnimationFrame(frame)
      seen = [...document.querySelectorAll(PRESSED)].flatMap((element) => {
        const box = boxOf(element)
        return isReachable(element, box) && !isAnswer(element) ? [{ element, what: called(element), around: ancestors(element), box, by: [0, 0] as [number, number] }] : []
      })
      hand = document.activeElement?.getBoundingClientRect().top ?? 0
      frame = requestAnimationFrame(look)
    },
    end: () => {
      cancelAnimationFrame(frame)
      look()
      cancelAnimationFrame(frame)
      return seen.filter(({ by }) => Math.max(Math.abs(by[0]), Math.abs(by[1])) >= 0.5).map(({ what, by, box }) => ({ what, by: [Math.round(by[0] * 10) / 10, Math.round(by[1] * 10) / 10], below: box.top > hand }))
    },
    flying: () => flying,
    gliding: () => document.getAnimations().some((it) => it.timeline === document.timeline && it.playState === "running" && it.effect?.getComputedTiming().endTime !== Number.POSITIVE_INFINITY),
  }
}

export const watch = (page: Page) => page.addInitScript(install)

/** Waits until nothing is on its way: no request, no font, nothing that glides, no save that is due, no press that isn't over. */
export const settle = (page: Page) =>
  page.waitForFunction(() => {
    const now = window as unknown as { quiet?: number }
    const isBusy = window.stillness.flying() > 0 || window.stillness.gliding() || document.fonts.status === "loading" || /Wird gespeichert|Wird veröffentlicht|wird geladen|werden geladen/.test(document.body.innerText) || document.querySelector("[aria-busy=true], [data-busy]") !== null
    if (isBusy) now.quiet = undefined
    // Long enough for what follows a press in a task of its own, such as the next frame's render.
    else now.quiet ??= performance.now()
    const isOver = now.quiet !== undefined && performance.now() - now.quiet > 120
    if (isOver) now.quiet = undefined
    return isOver
  })

/** Does something and tells what lay elsewhere at any moment until all was quiet again. */
export const movedBy = async (page: Page, act: () => Promise<unknown>) => {
  await page.evaluate(() => window.stillness.begin())
  await act()
  await settle(page)
  return page.evaluate(() => window.stillness.end())
}
