import { RegistryContext, useAtomValue } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import * as Result from "effect/Result"
import { type ReactNode, useCallback, useContext, useEffect, useLayoutEffect, useMemo, useRef, useState } from "react"
import { createPortal } from "react-dom"
import { Api } from "./Api.ts"
import { Arrival } from "./Arrival.ts"
import { covered, slotAtom } from "./Bar.tsx"
import { Canvas } from "./Canvas.ts"
import { CanvasEditor, isText, type Session } from "./CanvasEditor.tsx"
import { useNarrow } from "./Dock.tsx"
import { Draft } from "./Draft.ts"
import { echo } from "./Echo.ts"
import { Editor } from "./Editor.ts"
import { Shown } from "./Shown.ts"
import { FieldPath } from "./FieldPath.ts"
import { show, useFollow } from "./Follow.ts"
import { Keep } from "./Keep.ts"
import { useAboveKeyboard } from "./Keyboard.ts"
import { ListAdd } from "./ListAdd.tsx"
import { Origin } from "./Origin.ts"
import { afterPress } from "./Scroll.ts"
import { SectionControls } from "./SectionControls.tsx"
import { Jump, useDesk, ViewSwitch, viewAtom, WriteHint } from "./View.tsx"
import { type Whose, WhoseNote } from "./Whose.tsx"

// Auf der Seite: the page canvas, the Site's own render of the Page with the saved draft applied. A
// click selects the Section and the Field it hits, for the outline rail and the fields card too, and
// a text is edited right there. Canvas.ts reaches into the frame, CanvasEditor.tsx edits in it.

const NOWHERE: ReadonlyArray<string> = []
/** How long a page waits for its fonts, in milliseconds. After that they come as they come, and it keeps its place (Keep.ts). */
const FONTS = 600
const NO_EMBEDS: ReadonlyMap<string, ReadonlyArray<Node>> = new Map()

/** Where a focus or a press keeps the text on the page open: the canvas itself, its toolbar and dialogs, and the bar with "Schritt zurück". */
const KEEPS_EDITING = ".seite-frame, .canvas-tools, .bar"

/** Scrolls the panel so that `element` starts in the lower half of the screen, unless its start shows already. */
const bringIntoView = (element: Element) => {
  const { top } = element.getBoundingClientRect()
  if (top >= covered() && top <= window.innerHeight * 0.75) return
  window.scrollBy({ top: top - window.innerHeight * 0.55, behavior: "instant" })
}

/** The Fields whose value the page shows and only an input of the form can change: a click on one leads into it. */
const IN_FORM: ReadonlySet<string> = new Set(["date", "time", "number", "select", "toggle", "colour", "custom"])
/** Those a template mostly prints in words of its own, such as "Do 28 Jan", so its words stand for the value. */
const REWORDED: ReadonlySet<string> = new Set(["date", "time", "number"])

/** What a link to a place on the same page leads to. */
const placeOf = (page: Document, link: Element): Element | null => {
  const href = link.getAttribute("href") ?? ""
  return href.startsWith("#") && href.length > 1 ? page.getElementById(href.slice(1)) : null
}

const definitionAt = (registry: AtomRegistry.AtomRegistry, path: string) => {
  const open = registry.get(Editor.openAtom)
  return open.kind !== "editing" || Draft.deletes(open.draft) ? undefined : Editor.fieldOf(open, path)
}

export function Seite(props: {
  readonly page: string
  readonly pages: ReadonlyArray<Api.PageSummary>
  readonly controller: Editor.Controller
  /** Whether the fields card is docked beside the page, so the page may scroll to what is selected in it. */
  readonly docked: boolean
  /** The card to open in the flow under the selected Section, on a narrow screen or undocked. */
  readonly anchored?: ReactNode
  /** Hears of the frame's document once it is parsed, for the minimap. */
  readonly onShown: (shown: Document | null) => void
  /** What sits above the page, such as sharing it. */
  readonly header?: ReactNode
  /** What sits below the page, where one with Sections has the button for another. */
  readonly footer?: ReactNode
}) {
  const { controller, page, pages, docked, onShown } = props
  const registry = useContext(RegistryContext)
  const saves = useAtomValue(Editor.savesAtom)
  const saving = useAtomValue(Editor.savingAtom)
  const selected = useAtomValue(Editor.selectedAtom)
  const field = useAtomValue(Editor.selectedFieldAtom)
  const lang = useAtomValue(Editor.languageAtom)
  const record = useAtomValue(Editor.recordAtom)
  const frame = useRef<HTMLIFrameElement>(null)
  const card = useRef<HTMLDivElement>(null)
  // The frame's document once it is parsed. A click must select before images finish loading.
  const [document, setDocument] = useState<Document | null>(null)
  // Whether the frame has the height of a page. Until then the column keeps the room it has while loading.
  const [fitted, setFitted] = useState(false)
  const [anchor, setAnchor] = useState<number | null>(null)
  // Whether the card lies below the page, since its Section is not on it.
  const [isBelow, setIsBelow] = useState(false)
  const [session, setSession] = useState<Session | null>(null)
  // The render the canvas took over last, with the Embeds it shows in the edited text. Marks and measures are set again after each.
  const [render, setRender] = useState({ embeds: NO_EMBEDS })
  // Another language is another document. A save never changes this URL, so it never reloads the frame.
  const src = Api.previewUrl(page, lang)
  const host = useRef<HTMLElement | null>(null)
  // What a click on the page selected last: the person is looking at it, so nothing scrolls to it.
  const clicked = useRef<string | null | undefined>(undefined)
  const origins = useMemo(() => (document === null ? null : Origin.make(document, pages)), [document, pages])
  // The Field a click on the page chose last: the page is there already.
  const chosen = useRef<string | null>(null)
  // Says where a text is kept that is none of this Page's.
  const [whose, setWhose] = useState<Whose | null>(null)
  const closeWhose = useCallback(() => setWhose(null), [])
  // What was clicked and where it stood in the window, until the card has moved to its new place.
  const held = useRef<{ readonly element: Element; readonly top: number } | null>(null)
  // Counts the clicks on the page, so one on what is selected already brings its card into view again too.
  const [clicks, setClicks] = useState(0)
  const topOf = (element: Element) => element.getBoundingClientRect().top + (frame.current?.getBoundingClientRect().top ?? 0)

  // A frame fires no event when its document is parsed, so the panel looks each frame until it is.
  useEffect(() => {
    let next = 0
    const look = () => {
      const parsed = frame.current?.contentDocument
      if (parsed !== null && parsed !== undefined && parsed.readyState !== "loading" && parsed.URL.endsWith(src) && parsed.head !== null) {
        Canvas.dress(parsed)
        Shown.note(registry, page, parsed, registry.get(Editor.savesAtom))
        registry.set(Editor.renderedAtom, registry.get(Editor.savesAtom))
        setDocument(parsed)
      } else next = requestAnimationFrame(look)
    }
    look()
    return () => {
      cancelAnimationFrame(next)
      registry.set(Editor.renderedAtom, null)
    }
  }, [src, page, registry])

  useEffect(() => {
    onShown(document)
    return () => onShown(null)
  }, [document, onShown])

  // Takes over what the Site renders for the saved draft. Only the newest answer counts, and one that a
  // save is about to outdate waits for that save, so the page never steps back to an older text.
  const asked = useRef(0)
  const stale = useRef(false)
  const waited = useRef(false)
  const refresh = useCallback(async () => {
    if (document === null) return
    const ask = ++asked.current
    const at = registry.get(Editor.savesAtom)
    stale.current = false
    const result = await Effect.runPromise(Effect.result(Api.preview(page, lang)))
    if (ask !== asked.current || Result.isFailure(result) || result.success === null) return
    // Someone who types without a pause would never see a render, so only one in a row waits.
    if (registry.get(Editor.savingAtom) === "saving" && !waited.current) {
      waited.current = stale.current = true
      return
    }
    waited.current = false
    const active = host.current
    const rendered = Canvas.patch(document, result.success, active)
    if (rendered === null) return
    Shown.note(registry, page, document, at)
    registry.set(Editor.renderedAtom, at)
    const path = active?.getAttribute(Canvas.FIELD)
    const now = path === null || path === undefined ? undefined : Canvas.fieldElements(rendered, path)[0]
    setRender({ embeds: now === undefined ? NO_EMBEDS : Canvas.embedsIn(now) })
  }, [document, page, lang, registry])

  const seen = useRef(saves)
  useEffect(() => {
    if (saves === seen.current || document === null) return
    seen.current = saves
    void refresh()
  }, [saves, document, refresh])
  useEffect(() => {
    if (saving !== "saving" && stale.current) void refresh()
  }, [saving, refresh])

  // What is typed in the form shows at once where the page shows that value and nothing else.
  const typed = useAtomValue(Editor.valueAtom(field ?? ""))
  useEffect(() => {
    if (document === null || field === null || lang !== null || host.current !== null || typed === null) return
    const definition = definitionAt(registry, field)
    if (definition !== undefined && isText(definition)) echo(document, field, typed)
  }, [document, field, lang, typed, render, registry])

  // So does what an undo or a discarded draft brought back, wherever it is.
  const broughtBack = useAtomValue(Editor.broughtBackAtom)
  useLayoutEffect(() => {
    if (document === null || broughtBack === null || lang !== null) return
    for (const element of document.querySelectorAll(`[${Canvas.FIELD}]`)) {
      const path = element.getAttribute(Canvas.FIELD) ?? ""
      const definition = element === host.current ? undefined : definitionAt(registry, path)
      if (definition !== undefined && isText(definition)) echo(document, path, registry.get(Editor.valueAtom(path)))
    }
  }, [document, broughtBack, lang, registry])

  const onHost = useCallback(
    (element: HTMLElement | null) => {
      host.current = element
      // The page skipped what the edited element shows, and has the Site's own render again after the save.
      if (element === null) void controller.flush().then(refresh)
    },
    [controller, refresh],
  )
  const done = useCallback(() => setSession(null), [])
  // Leaving the text on the page is leaving its Field.
  const edited = session?.path
  useEffect(() => (edited === undefined ? undefined : () => controller.leaveField(edited)), [edited, controller])
  // A render still on its way is of the language the person just left.
  useEffect(() => {
    asked.current++
    setSession(null)
  }, [lang])

  // Fits the frame to the page, so the panel scrolls one page. A longer page gives the card beside it another
  // place, and a shorter one moves what the window shows.
  const fit = useCallback(
    () =>
      afterPress(() => {
        if (frame.current === null || document === null) return
        Canvas.fit(frame.current)
        // The page shows once its styles are there, and never as bare text. Its fonts would break every line anew, so it waits for them a moment.
        if (document.readyState !== "complete" && [...document.styleSheets].length < document.querySelectorAll("link[rel=stylesheet]").length) return
        void Promise.race([document.fonts.ready, new Promise((done) => setTimeout(done, FONTS))]).then(() => {
          if (frame.current?.contentDocument === document) setFitted(true)
        })
      }),
    [afterPress, document],
  )
  useEffect(() => {
    if (document === null) return
    fit()
    document.defaultView?.addEventListener("load", fit)
    const observer = new ResizeObserver(fit)
    for (const element of Canvas.measured(document)) observer.observe(element)
    window.addEventListener("resize", fit)
    return () => {
      observer.disconnect()
      document.defaultView?.removeEventListener("load", fit)
      window.removeEventListener("resize", fit)
    }
  }, [document, render, fit])

  // On a phone the card lies in the page, and takes the page along itself while someone writes in it.
  useEffect(() => (document === null || !fitted || frame.current === null ? undefined : Keep.keep(document, frame.current, () => card.current?.contains(window.document.activeElement) === true || registry.get(viewAtom) === "desk")), [document, fitted, registry])

  const view = useAtomValue(viewAtom)
  useDesk(view, frame, document, fit)
  useEffect(() => {
    if (view === "desk") setSession(null)
  }, [view])

  // Marks what a click leads from, while the pointer is over it, so a word of the template never looks like it did.
  useEffect(() => {
    if (document === null || origins === null) return
    let next = 0
    const clear = () => {
      for (const marked of document.querySelectorAll(`[${Canvas.HIT}]`)) marked.removeAttribute(Canvas.HIT)
    }
    const onMove = (event: PointerEvent) => {
      if (event.pointerType !== "mouse") return
      cancelAnimationFrame(next)
      next = requestAnimationFrame(() => {
        const target = Canvas.elementOf(event.target)
        const isTagged = target === null || Canvas.fieldAt(target) !== null
        const link = target?.closest("a[href]") ?? null
        const found = isTagged ? null : origins.at(target, event.clientX, event.clientY)
        const over = found?.element ?? (isTagged || link === null || (placeOf(document, link) === null && [null, page].includes(origins.linked(link))) ? null : link)
        if (over?.hasAttribute(Canvas.HIT) === true) return
        clear()
        over?.setAttribute(Canvas.HIT, "")
      })
    }
    document.addEventListener("pointermove", onMove)
    document.documentElement.addEventListener("pointerleave", clear)
    return () => {
      cancelAnimationFrame(next)
      clear()
      document.removeEventListener("pointermove", onMove)
      document.documentElement.removeEventListener("pointerleave", clear)
    }
  }, [document, origins, page])

  // Takes clicks and the undo keys.
  useEffect(() => {
    if (document === null || origins === null) return
    const onClick = (event: MouseEvent) => {
      // Links and forms stay inert: the preview is not the live Site. A key press in a link or a
      // <summary> that is being edited arrives as a click too, one without a count.
      event.preventDefault()
      const target = Canvas.elementOf(event.target)
      if (event.detail === 0 || target === null) return
      setWhose(null)
      const found = origins.at(target, event.clientX, event.clientY)
      const tag = Canvas.fieldAt(target)?.path
      const isHere = found !== null && Origin.recordOf(found.path) === null
      const link = target.closest("a[href]")
      // As on a computer the page is only looked at. The click takes the person back to where they can edit what they hit.
      if (registry.get(viewAtom) === "desk") {
        registry.set(viewAtom, "work")
        if (isHere) {
          controller.selectField(tag ?? found.path)
          return
        }
      }
      const place = link === null ? null : placeOf(document, link)
      if (place !== null && (tag === undefined || definitionAt(registry, tag)?.type !== "richtext")) {
        // As on the website, a link to a place on this page goes there. What it says has its Field all the same.
        setSession(null)
        if (isHere) {
          chosen.current = found.path
          controller.selectField(found.path)
        }
        if (frame.current !== null) show(frame.current, [place])
        return
      }
      // A click on the empty sheet of a new Page is one to write there.
      const started = registry.get(Editor.openAtom)
      const isEmptySpot = link === null && tag === undefined && found?.element !== target && Canvas.sectionAt(target) === null
      const beginning = isEmptySpot && lang === null && started.kind === "editing" ? Editor.beginningOf(started) : undefined
      if (beginning !== undefined) {
        setSession(null)
        controller.goTo(beginning)
        return
      }
      if (found !== null && !isHere) {
        const record = Origin.recordOf(found.path) ?? ""
        setSession(null)
        setWhose({ kind: "from", record, field: found.path.slice(record.length + 1) || null, element: found.element, words: found.words })
        return
      }
      const leads = found === null && link !== null ? origins.linked(link) : null
      if (link !== null && leads !== null && leads !== page) {
        setSession(null)
        setWhose({ kind: "to", record: leads, element: link })
        return
      }
      setClicks((count) => count + 1)
      const summary = Canvas.elementOf(event.target)?.closest("summary")
      summary?.parentElement?.setAttribute("open", "")
      const open = registry.get(Editor.openAtom)
      const definitionOf = (path: string) => definitionAt(registry, path)
      if (lang !== null) {
        // In another language the page shows Translations, and German where there is none. Its texts are
        // edited in the card alone, so a click never edits the German by mistake.
        const states = open.kind === "editing" ? (open.translations[lang] ?? {}) : {}
        // An entry of a list the language has of its own shows a Field inside one Translation.
        const translationOf = (path: string) => Object.keys(states).find((state) => path === state || (path.startsWith(`${state}/it_`) && definitionOf(state)?.type === "list"))
        let shown = Canvas.fieldAt(event.target) ?? (found === null ? null : { element: found.element, path: found.path })
        while (shown !== null && translationOf(shown.path) === undefined) shown = Canvas.fieldAt(shown.element.parentElement)
        const translation = shown === null ? undefined : translationOf(shown.path)
        const section = Canvas.sectionAt(event.target)
        clicked.current = section
        chosen.current = shown?.path ?? null
        if (shown === null || translation === undefined) controller.select(section)
        else {
          const key = Draft.key(translation, lang)
          const isOwn = registry.get(Editor.valueAtom(key)) !== null
          controller.goTo(isOwn ? FieldPath.inside(key, translation, shown.path) : key, tag === undefined ? (found?.words ?? "beside") : null)
        }
        return
      }
      let hit = Canvas.fieldAt(event.target)
      let definition = hit === null ? undefined : definitionOf(hit.path)
      // What an Embed shows besides texts, such as an image, belongs to the rich text around it.
      while (hit !== null && (definition === undefined || !isText(definition))) {
        const around = Canvas.fieldAt(hit.element.parentElement)
        if (around === null) break
        hit = around
        definition = definitionOf(hit.path)
      }
      if (hit !== null && hit.element === host.current) return
      const kept = hit?.element ?? target
      held.current = { element: kept, top: topOf(kept) }
      const at = found?.path.split("/em_", 1)[0]
      if (hit === null && at !== undefined && definitionOf(at) !== undefined) {
        // The page shows it altered, so it is edited in the form, with the cursor at the same words.
        clicked.current = Canvas.sectionAt(event.target)
        setSession(null)
        // What a button opens is on the page all along, since none of the Site's scripts runs here, so the page goes there.
        const opened = document.getElementById(target.closest("[aria-controls]")?.getAttribute("aria-controls") ?? "")
        opened?.removeAttribute("hidden")
        chosen.current = opened === null ? at : null
        controller.goTo(at, found?.words ?? (REWORDED.has(definitionOf(at)?.type ?? "") ? null : "beside"))
        return
      }
      if (hit === null || definition === undefined) {
        const section = Canvas.sectionAt(event.target)
        clicked.current = section
        setSession(null)
        controller.select(section)
        return
      }
      clicked.current = Canvas.sectionAt(event.target)
      chosen.current = hit.path
      if (IN_FORM.has(definition.type)) controller.goTo(hit.path, found?.words ?? null)
      else controller.selectField(hit.path)
      setSession(isText(definition) ? { path: hit.path, element: hit.element, at: { left: event.clientX, top: event.clientY } } : null)
    }
    document.addEventListener("click", onClick, { capture: true })
    document.addEventListener("keydown", controller.onHistoryKey, { capture: true })
    return () => {
      document.removeEventListener("click", onClick, { capture: true })
      document.removeEventListener("keydown", controller.onHistoryKey, { capture: true })
    }
  }, [document, controller, registry, lang, page, origins, afterPress])

  useAboveKeyboard(frame, session !== null, afterPress)

  // The record is read again and takes no edits meanwhile.
  const reopening = useAtomValue(Editor.reopeningAtom)
  useEffect(() => {
    if (reopening) setSession(null)
  }, [reopening])

  // The text on the page closes when the person goes on elsewhere in the panel, or selects something else.
  useEffect(() => {
    if (session === null) return
    // Closing takes the toolbar away, which moves the outline rail on a phone. A swipe ends in no release, and
    // the text stays open.
    const onElsewhere = (event: Event) => {
      if (event.target instanceof Element && event.target.closest(KEEPS_EDITING) === null) afterPress(() => setSession((now) => (now === session ? null : now)))
    }
    window.document.addEventListener("focusin", onElsewhere)
    window.document.addEventListener("pointerup", onElsewhere)
    return () => {
      window.document.removeEventListener("focusin", onElsewhere)
      window.document.removeEventListener("pointerup", onElsewhere)
    }
  }, [session, afterPress])
  useEffect(() => {
    // An Embed's Fields, in the dialog over the page, lie inside the text that holds the Embed.
    if (session !== null && field !== session.path && field?.startsWith(`${session.path}/`) !== true) setSession(null)
  }, [session, field])

  // Marks the selected Section and Field.
  useLayoutEffect(() => {
    if (document === null) return
    for (const name of [Canvas.SELECTED, Canvas.CURRENT]) for (const marked of document.querySelectorAll(`[${name}]`)) marked.removeAttribute(name)
    if (selected !== null) Canvas.sectionElement(document, selected)?.setAttribute(Canvas.SELECTED, "")
    if (field !== null) Canvas.markCurrent(document, field)
  }, [selected, field, document, render])

  // What stands above the page changes with the draft, which must not move the page the person looks at.
  // Safari claims to see to that and doesn't, so on a narrow screen the browser's own way is off (styles.css).
  // It never waits for a press to end: it is what keeps a button from moving away under the finger.
  const header = useRef<HTMLDivElement>(null)
  const narrow = useNarrow()
  useEffect(() => {
    const above = header.current
    if (above === null || !narrow) return
    let height = above.offsetHeight
    const observer = new ResizeObserver(() => {
      const grown = above.offsetHeight - height
      height += grown
      if (above.getBoundingClientRect().bottom < covered()) window.scrollBy({ top: grown, behavior: "instant" })
    })
    observer.observe(above)
    return () => observer.disconnect()
  }, [narrow])

  // Keeps what is selected elsewhere in view.
  useLayoutEffect(() => {
    if (document === null || selected === null || !fitted) return
    const here = clicked.current === selected
    clicked.current = undefined
    if (!here) afterPress(() => Canvas.sectionElement(document, selected)?.scrollIntoView({ block: "nearest" }))
  }, [selected, document, fitted, afterPress])
  // From "Seite bearbeiten" on the website the person comes to what they looked at there.
  useLayoutEffect(() => {
    if (document === null || !fitted) return
    const arrive = () => {
      const arrival = Arrival.at(page, document)
      if (arrival === undefined) return
      const section = docked ? Canvas.sectionAt(arrival.element) : null
      if (section !== null) {
        clicked.current = section
        controller.select(section)
      }
      window.scrollBy({ top: topOf(arrival.element) - Math.max(arrival.top, covered() + 40), behavior: "instant" })
    }
    arrive()
    return Arrival.onAgain(arrive)
  }, [document, fitted, page, docked, controller])

  // The Site Fields show on the start page, and most of them at its end.
  const opening = useMemo(() => {
    const open = registry.get(Editor.openAtom)
    return record === Api.SITE && open.kind === "editing" ? open.fields.map(({ name }) => name) : NOWHERE
  }, [record, registry])
  const valueOf = useCallback((path: string) => registry.get(Editor.valueAtom(path)), [registry])
  useFollow({ origins, frame, field, beside: docked, render, chosen, fitted, opening, typed, valueOf, afterPress })

  // In the flow the card sits under its Section, and the Section makes room for it.
  const anchored = props.anchored !== undefined && selected !== null
  useLayoutEffect(() => {
    if (!anchored || document === null || card.current === null) {
      setAnchor(null)
      fit()
      return
    }
    const element = Canvas.sectionElement(document, selected)
    setIsBelow(element === null)
    // A hidden Section, or one whose Variant breaks the render, is not on the page: its card goes below the page.
    if (element === null) {
      setAnchor(document.documentElement.getBoundingClientRect().bottom + (frame.current?.offsetTop ?? 0))
      return
    }
    const place = () => {
      Canvas.keepRoom(document, { section: selected, height: card.current?.getBoundingClientRect().height ?? 0 })
      // On a page whose root is as tall as the screen, the room changes the size of nothing.
      fit()
      // The frame is as tall as its page and never scrolls, so its viewport is the page; the header sits above it.
      setAnchor(element.getBoundingClientRect().bottom + (frame.current?.offsetTop ?? 0))
    }
    place()
    const observer = new ResizeObserver(place)
    observer.observe(card.current)
    observer.observe(element)
    return () => {
      observer.disconnect()
      Canvas.keepRoom(document, null)
    }
  }, [anchored, selected, document, render, fit])

  // A Section that comes onto the page or grows takes its card along, and what someone writes in it stays before them.
  const stood = useRef<{ readonly section: string | null; readonly anchor: number | null }>({ section: null, anchor: null })
  useLayoutEffect(() => {
    const before = stood.current
    stood.current = { section: selected, anchor }
    if (before.section === selected && before.anchor !== null && anchor !== null && card.current?.contains(window.document.activeElement)) window.scrollBy({ top: anchor - before.anchor, behavior: "instant" })
  }, [selected, anchor])

  // The card leaves one Section and opens under another, which moves the page: what was clicked stays under the finger.
  useLayoutEffect(() => {
    const now = held.current
    held.current = null
    if (now === null || document === null || frame.current === null || !now.element.isConnected) return
    Canvas.fit(frame.current)
    const around = frame.current.parentElement
    around?.style.removeProperty("margin-top")
    window.scrollBy({ top: topOf(now.element) - now.top, behavior: "instant" })
    // Near the top of the panel there is less to scroll than the card took away, so the rest stays as room above the page.
    const short = now.top - topOf(now.element)
    if (short > 1) around?.style.setProperty("margin-top", `${short}px`)
  }, [document, selected, anchored, session])

  // What is edited in the card and not on the page needs its card on the screen, which a tall Section keeps below it.
  useEffect(() => {
    if (!anchored) return
    // The card shows once its place is measured.
    const next = requestAnimationFrame(() =>
      afterPress(() => {
        if (host.current === null && card.current?.contains(window.document.activeElement) === false) bringIntoView(card.current.querySelector(".fe[data-selected]") ?? card.current)
      }),
    )
    return () => cancelAnimationFrame(next)
  }, [anchored, selected, field, clicks, afterPress])

  const open = registry.get(Editor.openAtom)
  const slot = useAtomValue(slotAtom)
  const editable = session === null || open.kind !== "editing" ? undefined : Editor.fieldOf(open, session.path)

  return (
    <div className="seite" data-loading={fitted ? undefined : ""} data-view={view}>
      <div ref={header} className="seite-h">
        {props.header}
        <ViewSwitch />
        {view !== "desk" && <WriteHint writes={session !== null} />}
      </div>
      <Jump frame={frame} />
      <iframe ref={frame} className="seite-frame" title="Vorschau der Seite" src={src} sandbox={Canvas.sandbox()} />
      {props.footer}
      {document !== null && view !== "desk" && <SectionControls document={document} frame={frame} controller={controller} />}
      {document !== null && origins !== null && view !== "desk" && <ListAdd document={document} origins={origins} frame={frame} controller={controller} />}
      {whose !== null && <WhoseNote whose={whose} frame={frame} controller={controller} onClose={closeWhose} />}
      {session !== null && editable !== undefined && isText(editable) && (
        <CanvasEditor
          key={session.path}
          session={session}
          field={editable}
          controller={controller}
          embeds={render.embeds}
          onHost={onHost}
          onDone={done}
          place={(element, tools) =>
            slot === null ? (
              <Tools host={element} frame={frame}>
                {tools}
              </Tools>
            ) : (
              createPortal(tools, slot)
            )
          }
        />
      )}
      {anchored && (
        <div ref={card} className="seite-card" data-below={isBelow ? "" : undefined} style={{ top: anchor ?? 0, visibility: anchor === null ? "hidden" : undefined }}>
          {props.anchored}
        </div>
      )}
    </div>
  )
}

/**
 * The toolbar over the text it formats, on a wide screen; a narrow one has it under the bar. It stays in view while a long
 * text scrolls under it, and goes to the text's other end while the line someone writes in is where it would lie.
 */
function Tools(props: { readonly host: HTMLElement; readonly frame: { readonly current: HTMLIFrameElement | null }; readonly children: ReactNode }) {
  const { host, frame } = props
  const bar = useRef<HTMLDivElement>(null)
  const [box, setBox] = useState<{ readonly top: number; readonly left: number; readonly height: number; readonly below: boolean } | null>(null)
  useLayoutEffect(() => {
    const page = host.ownerDocument
    // What stands around the text, which the toolbar must not hide: someone may be on the way there.
    let words: ReadonlyArray<DOMRect> = []
    const read = () => {
      words = textsAround(host)
      place()
    }
    const place = () => {
      const text = host.getBoundingClientRect()
      const height = (bar.current?.offsetHeight ?? 0) + 8
      const room = (frame.current?.clientWidth ?? 0) - (bar.current?.offsetWidth ?? 0) - 8
      const top = frame.current?.getBoundingClientRect().top ?? 0
      const line = lineOf(host)
      // It lies above the text, or under the bar once the text's start is out of sight.
      const above = Math.max(top + text.top - height, covered() + 12)
      const isUnder = line !== null && top + line.bottom > above && top + line.top < above + height
      const width = bar.current?.offsetWidth ?? 0
      const [start, end] = [Math.max(8, Math.min(text.left, room)), Math.max(8, Math.min(text.right - width, room))]
      const isFree = (left: number, at: number) => !words.some((box) => box.left < left + width && box.right > left && box.top < at + height - 8 && box.bottom > at)
      const spots = [
        { below: false, left: start },
        { below: false, left: end },
        { below: true, left: start },
        { below: true, left: end },
      ].filter((spot) => !isUnder || spot.below)
      const { below, left } = spots.find((spot) => isFree(spot.left, spot.below ? text.bottom + 8 : text.top - height)) ?? { below: isUnder, left: start }
      const next = { top: (frame.current?.offsetTop ?? 0) + text.top - (below ? 0 : height), left, height: height + text.height, below }
      setBox((now) => (now !== null && now.top === next.top && now.left === next.left && now.height === next.height && now.below === next.below ? now : next))
    }
    read()
    const observer = new ResizeObserver(read)
    observer.observe(host)
    observer.observe(page.documentElement)
    if (bar.current !== null) observer.observe(bar.current)
    page.addEventListener("selectionchange", place)
    window.addEventListener("scroll", place, { passive: true })
    return () => {
      observer.disconnect()
      page.removeEventListener("selectionchange", place)
      window.removeEventListener("scroll", place)
    }
  }, [host, frame])
  return (
    <div className="canvas-tools" data-below={box?.below ? "" : undefined} style={box === null ? { visibility: "hidden" } : { top: box.top, height: box.height }}>
      <div ref={bar} className="canvas-bar" style={{ marginLeft: box?.left }}>
        {props.children}
      </div>
    </div>
  )
}

/** Where the words lie that stand near a text and are not its own. */
const textsAround = (host: HTMLElement): ReadonlyArray<DOMRect> => {
  const page = host.ownerDocument
  const { top, bottom } = host.getBoundingClientRect()
  const walk = page.createTreeWalker(page.body, NodeFilter.SHOW_TEXT, (node) => (host.contains(node) || node.nodeValue?.trim() === "" ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT))
  const range = page.createRange()
  const found: Array<DOMRect> = []
  while (walk.nextNode()) {
    range.selectNodeContents(walk.currentNode)
    const box = range.getBoundingClientRect()
    if (box.width > 0 && box.bottom > top - 60 && box.top < bottom + 60) found.push(...range.getClientRects())
  }
  return found
}

/** The line of a text the cursor is in, or what is marked of it. */
const lineOf = (host: HTMLElement): { readonly top: number; readonly bottom: number } | null => {
  const selection = host.ownerDocument.getSelection()
  if (selection === null || selection.rangeCount === 0 || !host.contains(selection.anchorNode)) return null
  const range = selection.getRangeAt(0)
  const box = range.getBoundingClientRect()
  if (box.height > 0) return box
  // An empty line has no text to measure.
  return Canvas.elementOf(range.startContainer.childNodes[range.startOffset] ?? range.startContainer)?.getBoundingClientRect() ?? null
}
