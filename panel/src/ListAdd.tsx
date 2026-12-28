import { useAtomValue } from "@effect/atom-react"
import { useLayoutEffect, useState } from "react"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { isThere } from "./Follow.ts"
import { Lists } from "./Lists.ts"
import type { Origin } from "./Origin.ts"

// Adds an entry to a list where the person looks at it, on the page: under the entry or the group they
// clicked, so that nobody opens somebody else's entry to add their own.

/** The list the selected Field belongs to: the one inside its entry, such as the people of a group, or else the one the entry is in. */
const listAround = (open: Editor.Editing, path: string): { readonly path: string; readonly list: Dump.ListField; readonly around: string } | undefined => {
  const parts = path.split("/")
  for (let end = parts.length - 1; end > 0; end--) {
    if (parts[end]?.startsWith("it_") !== true) continue
    const item = parts.slice(0, end + 1).join("/")
    const at = parts.slice(0, end).join("/")
    const outer = Editor.fieldOf(open, at)
    if (outer?.type !== "list") continue
    const inner = outer.fields.find((field): field is Dump.ListField => field.type === "list")
    return inner === undefined ? { path: at, list: outer, around: at } : { path: `${item}/${inner.name}`, list: inner, around: item }
  }
  return undefined
}

/** The last entry's own part of the page, such as its tile: the largest element around what shows it that no other entry shares. */
const partOf = (own: ReadonlyArray<Element>, others: ReadonlyArray<Element>): Element | undefined => {
  let part: Element | null | undefined = own[0]
  while (part && !own.every((element) => part?.contains(element))) part = part.parentElement
  if (others.length > 0) while (part?.parentElement && !others.some((other) => part?.parentElement?.contains(other))) part = part.parentElement
  return part ?? undefined
}

export function ListAdd(props: { readonly document: Document; readonly origins: Origin.Origins; readonly frame: { readonly current: HTMLIFrameElement | null }; readonly controller: Editor.Controller }) {
  const { document, origins, frame, controller } = props
  const open = useAtomValue(Editor.openAtom)
  const lang = useAtomValue(Editor.languageAtom)
  const field = useAtomValue(Editor.selectedFieldAtom)
  const found = open.kind !== "editing" || lang !== null || field === null ? undefined : listAround(open, field)
  const around = found?.around
  const entries = FieldPath.items(useAtomValue(Editor.valueAtom(found?.path ?? "")))
    .map((item) => FieldPath.item(found?.path ?? "", item.id))
    .join(" ")
  const [place, setPlace] = useState<{ readonly top: number; readonly left: number } | null>(null)
  useLayoutEffect(() => {
    if (around === undefined) return setPlace(null)
    const measure = () => {
      // The new entry comes after the last one, so that is where its button stands.
      const shown = entries === "" ? [] : entries.split(" ").map((entry) => origins.shown(entry).filter(isThere)).filter((elements) => elements.length > 0)
      const part = partOf(shown.at(-1) ?? [], shown.slice(0, -1).flat())
      const boxes = (part === undefined ? origins.shown(around).filter(isThere) : [part]).map((element) => element.getBoundingClientRect())
      setPlace(boxes.length === 0 ? null : { top: (frame.current?.offsetTop ?? 0) + Math.max(...boxes.map((box) => box.bottom)) + 8, left: Math.max(8, Math.min(...boxes.map((box) => box.left))) })
    }
    measure()
    const resized = new ResizeObserver(measure)
    resized.observe(document.documentElement)
    const changed = new MutationObserver(measure)
    changed.observe(document, { childList: true, characterData: true, subtree: true })
    return () => {
      resized.disconnect()
      changed.disconnect()
    }
  }, [document, origins, frame, around, entries])
  if (found === undefined || place === null) return null
  return (
    <button className="btn-sm la" type="button" style={place} aria-label={`${Lists.plus(found.list)} zu „${found.list.label}“`} onClick={() => controller.addItem(found.path, found.list)}>
      {Lists.plus(found.list)}
    </button>
  )
}
