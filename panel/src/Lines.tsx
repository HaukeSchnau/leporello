import { RegistryContext, useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { type ClipboardEvent, type KeyboardEvent, type ReactNode, useContext, useEffect, useLayoutEffect, useRef, useState } from "react"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { FieldEditor } from "./Formular.tsx"
import { Lists } from "./Lists.ts"
import { afterPress } from "./Scroll.ts"
import { Handle, Sortable, useEntry } from "./Sortable.tsx"
import { Worded } from "./Worded.tsx"

// A list whose entries are one line of text each, typed like a list in a letter: Enter begins the next line,
// Backspace at its start goes back to the one before, and several lines pasted become as many entries.

/** A line nobody has written in yet. The draft never holds one, so no empty entry is ever saved. */
interface Blank {
  readonly item: FieldPath.Item
  /** The entry it stands below, or null at the top. */
  readonly after: string | null
}

type Items = ReadonlyArray<FieldPath.Item>

const below = (items: Items, after: string | null, more: Items): Items => items.toSpliced(items.findIndex(({ id }) => id === after) + 1, 0, ...more)

/** What a pasted line says, without the bullet a word processor puts before it. */
const unbulleted = (line: string) => line.replace(/^\s*[•·▪◦*-]\s+/, "").trim()

export function Lines(props: {
  readonly list: Dump.ListField
  readonly line: Dump.TextField
  readonly path: string
  readonly controller: Editor.Controller
  readonly onMove: (id: string, over: string) => void
  readonly onRemove: (item: FieldPath.Item) => void
  /** What stands in place of an entry just removed, and before which entry. */
  readonly gone: { readonly at: number; readonly line: ReactNode } | null
}) {
  const { list, line, path, controller, gone } = props
  const [value, setValue] = useAtom(Editor.valueAtom(path))
  const registry = useContext(RegistryContext)
  const items = FieldPath.items(value)
  const [blank, setBlank] = useState<Blank | null>(null)
  // An empty list has a line to write in from the start.
  const [first, setFirst] = useState(() => FieldPath.newItem(list))
  // Once written it is an entry like any other, and its ID is taken.
  if (items.some(({ id }) => id === first.id)) setFirst(FieldPath.newItem(list))
  const open = blank ?? (items.length === 0 ? { item: first, after: null } : null)
  const isBlank = (id: string) => open?.item.id === id && !items.some((item) => item.id === id)
  const rows = open === null || !isBlank(open.item.id) ? items : below(items, open.after, [open.item])
  const boxes = useRef(new Map<string, HTMLTextAreaElement>())
  const next = useRef<{ readonly id: string; readonly caret: number } | null>(null)
  useLayoutEffect(() => {
    const box = next.current === null ? undefined : boxes.current.get(next.current.id)
    if (next.current === null || box === undefined) return
    // By itself the browser puts a line below the screen's edge into its middle.
    box.focus({ preventScroll: true })
    box.scrollIntoView({ block: "nearest" })
    box.setSelectionRange(next.current.caret, next.current.caret)
    next.current = null
  })

  const textOf = (item: FieldPath.Item | undefined) => {
    const text = item?.fields[line.name]
    return Predicate.isString(text) ? text : ""
  }
  const saying = (item: FieldPath.Item, text: string): FieldPath.Item => ({ ...item, fields: { ...item.fields, [line.name]: text } })
  const change = (now: Items) => {
    setValue(now.length === 0 ? null : now)
    controller.schedule()
  }
  const before = (id: string) => rows[rows.findIndex((row) => row.id === id) - 1]?.id ?? null
  const begin = (after: string | null) => {
    const item = FieldPath.newItem(list)
    setBlank({ item, after })
    next.current = { id: item.id, caret: 0 }
  }
  const write = (item: FieldPath.Item, text: string) => {
    if (isBlank(item.id)) {
      if (text === "") return
      // A step back takes the text away again, not the line under the cursor.
      setBlank(open)
      return change(below(items, open?.after ?? null, [saying(item, text)]))
    }
    if (text !== "") return change(items.map((other) => (other.id === item.id ? saying(other, text) : other)))
    setBlank({ item: { ...item, fields: { ...item.fields, [line.name]: null } }, after: before(item.id) })
    change(items.filter((other) => other.id !== item.id))
  }
  /** Puts several lines in place of the one of `item`; the cursor goes to the last of them, before its last `rest` characters. */
  const lay = (item: FieldPath.Item, texts: ReadonlyArray<string>, rest: number) => {
    const [own = "", ...more] = texts
    const added = more.map((text) => saying(FieldPath.newItem(list), text))
    const all = [saying(item, own), ...added]
    change(isBlank(item.id) ? below(items, open?.after ?? null, all) : items.flatMap((other) => (other.id === item.id ? all : [other])))
    next.current = { id: all.at(-1)?.id ?? item.id, caret: (texts.at(-1)?.length ?? 0) - rest }
  }
  const isAsked = useAtomValue(Editor.addedAtom) === path
  useEffect(() => {
    if (!isAsked) return
    registry.set(Editor.addedAtom, null)
    begin(items.at(-1)?.id ?? null)
  })
  const enter = (item: FieldPath.Item, head: string, tail: string) => {
    const [own, rest] = [head.trimEnd(), tail.trimStart()]
    // Each line is an undo step of its own.
    controller.settle()
    if (own === "" && rest === "") return
    if (own === "") return begin(before(item.id))
    if (rest !== "") return lay(item, [own, rest], rest.length)
    if (own !== textOf(item)) write(item, own)
    begin(item.id)
  }
  const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>, item: FieldPath.Item) => {
    const box = event.currentTarget
    const [text, from, to] = [box.value, box.selectionStart, box.selectionEnd]
    const at = rows.findIndex((row) => row.id === item.id)
    const [above, under] = [rows[at - 1], rows[at + 1]]
    const go = (to: FieldPath.Item | undefined, caret: number) => {
      if (to === undefined) return
      event.preventDefault()
      boxes.current.get(to.id)?.focus()
      boxes.current.get(to.id)?.setSelectionRange(caret, caret)
    }
    if (event.key === "Enter" && !event.nativeEvent.isComposing) {
      event.preventDefault()
      enter(item, text.slice(0, from), text.slice(to))
    } else if (event.key === "Backspace" && from === 0 && to === 0) {
      if (isBlank(item.id)) {
        go(above ?? under, textOf(above).length)
      } else if (above !== undefined) {
        const joined = `${textOf(above)} ${text}`
        event.preventDefault()
        change(items.flatMap((other) => (other.id === item.id ? [] : [other.id === above.id ? saying(other, joined) : other])))
        next.current = { id: above.id, caret: joined.length - text.length }
      }
    } else if (event.key === "ArrowUp" && to === 0) go(above, textOf(above).length)
    else if (event.key === "ArrowDown" && from === text.length) go(under, 0)
  }
  const onPaste = (event: ClipboardEvent<HTMLTextAreaElement>, item: FieldPath.Item) => {
    const lines = event.clipboardData.getData("text/plain").split(/[\r\n]+/).map(unbulleted).filter((text) => text !== "")
    if (lines.length < 2) return
    event.preventDefault()
    controller.settle()
    const box = event.currentTarget
    const [head, tail] = [box.value.slice(0, box.selectionStart), box.value.slice(box.selectionEnd)]
    lay(item, lines.map((text, index) => `${index === 0 ? head : ""}${text}${index === lines.length - 1 ? tail : ""}`), tail.length)
  }

  return (
    <>
      <Sortable ids={rows.map(({ id }) => id)} isGrid={false} nth={(position) => Lists.nth(list, position)} onMove={props.onMove}>
        <ol className="lst-items lns">
          {rows.map((item, index) => {
            const label = Lists.nth(list, index + 1)
            return [
              gone?.at === index && gone.line,
              <Line key={item.id} id={item.id} label={label} blank={isBlank(item.id)} onRemove={() => props.onRemove(item)}>
                <FieldEditor field={line} path={FieldPath.join(path, item.id, line.name)} controller={controller}>
                  <LineBox
                    label={label}
                    text={textOf(item)}
                    path={FieldPath.join(path, item.id, line.name)}
                    blank={isBlank(item.id)}
                    boxRef={(box) => {
                      if (box !== null) boxes.current.set(item.id, box)
                      return () => void boxes.current.delete(item.id)
                    }}
                    onWrite={(text) => {
                      // Some on-screen keyboards send no key for Enter, only the text with its break.
                      const [head = "", ...more] = text.split(/\r?\n/)
                      if (more.length === 0) write(item, text)
                      else enter(item, head, more.join(" "))
                    }}
                    onKeyDown={(event) => onKeyDown(event, item)}
                    onPaste={(event) => onPaste(event, item)}
                    onBlur={(box) => {
                      controller.settle()
                      // Another window took the focus, and gives it back.
                      if (document.activeElement === box) return
                      afterPress(() => setBlank((now) => (now?.item.id === item.id ? null : now)))
                    }}
                  />
                </FieldEditor>
              </Line>,
            ]
          })}
          {gone !== null && gone.at >= rows.length && gone.line}
        </ol>
      </Sortable>
      <div className="lst-add">
        <button className="btn-sm" type="button" onClick={() => (items.length === 0 ? boxes.current.get(first.id)?.focus() : begin(items.at(-1)?.id ?? null))}>
          {Lists.adding(list)}
        </button>
      </div>
    </>
  )
}

function Line(props: { readonly id: string; readonly label: string; readonly blank: boolean; readonly onRemove: () => void; readonly children: ReactNode }) {
  const entry = useEntry(props.id)
  return (
    <li ref={entry.ref} className={`ln${entry.isDragging ? " dragging" : ""}`} style={entry.style} data-blank={props.blank ? "" : undefined}>
      <Handle label={props.label} drags={entry.drags} />
      {props.children}
      <button className="ln-x" type="button" aria-label={`${props.label} entfernen`} onClick={props.onRemove}>
        ×
      </button>
    </li>
  )
}

function LineBox(props: {
  readonly label: string
  readonly text: string
  readonly path: string
  readonly blank: boolean
  readonly boxRef: (box: HTMLTextAreaElement | null) => () => void
  readonly onWrite: (text: string) => void
  readonly onKeyDown: (event: KeyboardEvent<HTMLTextAreaElement>) => void
  readonly onPaste: (event: ClipboardEvent<HTMLTextAreaElement>) => void
  readonly onBlur: (box: HTMLTextAreaElement) => void
}) {
  const said = useAtomValue(Editor.problemAtom(props.path))
  const problem = props.blank ? undefined : said
  return (
    <>
      <span className="grow" data-text={props.text}>
        <textarea
          ref={props.boxRef}
          rows={1}
          className={problem === undefined ? "in" : "in bad"}
          aria-label={props.label}
          aria-invalid={problem !== undefined}
          value={props.text}
          onChange={(event) => props.onWrite(event.currentTarget.value)}
          onKeyDown={props.onKeyDown}
          onPaste={props.onPaste}
          onBlur={(event) => props.onBlur(event.currentTarget)}
        />
      </span>
      {problem !== undefined && (
        <span className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> <Worded text={problem} />
        </span>
      )}
    </>
  )
}
