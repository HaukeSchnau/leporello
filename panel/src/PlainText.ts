import { Canvas } from "./Canvas.ts"

// Plain text edited in the element that shows it. The browser edits, and after each input the text
// is read back. Line breaks go in as "\n" here, since browsers disagree on what Enter inserts.

/** The text an element holds. A `<br>` at the end only keeps an empty last line open. */
const read = (host: Node): string => {
  let text = ""
  const visit = (node: Node, last: boolean) => {
    if (node.nodeType === 3) text += node.nodeValue ?? ""
    else if (node.nodeName === "BR") text += last ? "" : "\n"
    else node.childNodes.forEach((child, at) => visit(child, last && at === node.childNodes.length - 1))
  }
  visit(host, true)
  return text
}

/** How many characters stand before a place in `host`. */
const offsetOf = (host: Node, node: Node, offset: number): number => {
  const range = (host.ownerDocument ?? document).createRange()
  range.setStart(host, 0)
  range.setEnd(node, offset)
  return range.toString().length + range.cloneContents().querySelectorAll("br").length
}

const selectionIn = (host: HTMLElement): readonly [number, number] | null => {
  const selection = host.ownerDocument.getSelection()
  if (selection === null || selection.rangeCount === 0) return null
  const range = selection.getRangeAt(0)
  if (!host.contains(range.startContainer) || !host.contains(range.endContainer)) return null
  return [offsetOf(host, range.startContainer, range.startOffset), offsetOf(host, range.endContainer, range.endOffset)]
}

const select = (host: HTMLElement, from: number, to: number) => {
  const text = host.firstChild
  const length = text?.nodeType === 3 ? (text.nodeValue ?? "").length : 0
  const node = length === 0 ? host : (text ?? host)
  host.ownerDocument.getSelection()?.setBaseAndExtent(node, Math.min(from, length), node, Math.min(to, length))
}

const write = (host: HTMLElement, text: string) => {
  host.replaceChildren(...(text === "" ? [] : [text]), ...(text.endsWith("\n") ? [host.ownerDocument.createElement("br")] : []))
}

/** The end of what differs between two texts, where the caret goes when an undo changes the text. */
const changeEnd = (before: string, after: string): number => {
  let same = 0
  while (same < Math.min(before.length, after.length) && before.at(-1 - same) === after.at(-1 - same)) same++
  return after.length - same
}

export interface PlainText {
  /** Shows a value that changed elsewhere, such as through undo. */
  readonly set: (text: string) => void
  /** Gives the element back as the Site rendered it, with the text it holds now. */
  readonly close: () => void
}

/** Makes `host` editable, with the caret where the person clicked. */
export const edit = (
  host: HTMLElement,
  options: {
    readonly text: string
    readonly label: string
    readonly multiline: boolean
    readonly onText: (text: string) => void
    /** Enter in a single line, or Escape. */
    readonly onDone: () => void
    readonly onUndo: () => void
    readonly onRedo: () => void
  },
): PlainText => {
  const page = host.ownerDocument
  const rendered = host.cloneNode(false) as HTMLElement
  const children = [...host.childNodes]
  // A click leaves the selection where it hit, also in text nobody can edit. The template's own
  // whitespace around the value is not part of it.
  const shown = read(host)
  const indent = shown.length - shown.trimStart().length
  const [from, to] = selectionIn(host) ?? [shown.length, shown.length]
  let current = options.text
  let composing = false

  const normal = (text: string) => (options.multiline ? text.replace(/\r\n?/g, "\n") : text.replace(/\s*[\r\n]+\s*/g, " "))
  const show = (text: string, caret: number) => {
    write(host, text)
    if (page.activeElement === host) select(host, caret, caret)
  }
  const take = () => {
    const raw = read(host)
    const text = normal(raw)
    if (!composing && (raw !== text || text === "")) show(text, Math.max(0, (selectionIn(host)?.[0] ?? text.length) - (raw.length - text.length)))
    if (text === current) return
    current = text
    options.onText(text)
  }
  const insert = (inserted: string) => {
    const [start, end] = selectionIn(host) ?? [current.length, current.length]
    const text = current.slice(0, start) + inserted + current.slice(end)
    current = text
    show(text, start + inserted.length)
    options.onText(text)
  }
  const onBeforeInput = (event: InputEvent) => {
    const handled: Readonly<Record<string, () => void>> = {
      insertParagraph: () => (options.multiline ? insert("\n") : options.onDone()),
      insertLineBreak: () => (options.multiline ? insert("\n") : options.onDone()),
      historyUndo: options.onUndo,
      historyRedo: options.onRedo,
    }
    const handle = handled[event.inputType]
    if (handle === undefined) return
    event.preventDefault()
    handle()
  }
  const onKeyDown = (event: KeyboardEvent) => {
    if (event.key === "Escape") options.onDone()
    // In a <summary> or a button the space key works the element instead of typing a space.
    if (event.key === " " && !event.ctrlKey && !event.metaKey && !event.isComposing && host.closest("summary, button") !== null) {
      event.preventDefault()
      insert(" ")
    }
  }
  const onStart = () => {
    composing = true
  }
  const onEnd = () => {
    composing = false
    take()
  }

  host.setAttribute(Canvas.EDITING, "")
  host.setAttribute("contenteditable", "plaintext-only")
  host.setAttribute("role", "textbox")
  host.setAttribute("aria-label", options.label)
  host.setAttribute("aria-multiline", String(options.multiline))
  write(host, options.text)
  host.addEventListener("beforeinput", onBeforeInput)
  host.addEventListener("input", take)
  host.addEventListener("keydown", onKeyDown)
  host.addEventListener("compositionstart", onStart)
  host.addEventListener("compositionend", onEnd)
  host.focus({ preventScroll: true })
  select(host, Math.max(0, from - indent), Math.max(0, to - indent))

  return {
    set: (text) => {
      if (text === current) return
      const caret = changeEnd(current, text)
      current = text
      show(text, caret)
    },
    close: () => {
      host.removeEventListener("beforeinput", onBeforeInput)
      host.removeEventListener("input", take)
      host.removeEventListener("keydown", onKeyDown)
      host.removeEventListener("compositionstart", onStart)
      host.removeEventListener("compositionend", onEnd)
      Canvas.copyAttributes(host, rendered)
      host.blur()
      if (current === options.text) host.replaceChildren(...children)
    },
  }
}

export * as PlainText from "./PlainText.ts"
