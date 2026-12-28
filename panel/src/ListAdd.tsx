import { useAtomValue } from "@effect/atom-react"
import { useLayoutEffect, useState } from "react"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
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

export function ListAdd(props: { readonly document: Document; readonly origins: Origin.Origins; readonly frame: { readonly current: HTMLIFrameElement | null }; readonly controller: Editor.Controller }) {
  const { document, origins, frame, controller } = props
  const open = useAtomValue(Editor.openAtom)
  const lang = useAtomValue(Editor.languageAtom)
  const field = useAtomValue(Editor.selectedFieldAtom)
  const found = open.kind !== "editing" || lang !== null || field === null ? undefined : listAround(open, field)
  const around = found?.around
  const [place, setPlace] = useState<{ readonly top: number; readonly left: number } | null>(null)
  useLayoutEffect(() => {
    if (around === undefined) return setPlace(null)
    const measure = () => {
      const boxes = origins.shown(around).map((element) => element.getBoundingClientRect())
      const shown = boxes.filter((box) => box.width > 0 && box.height > 0)
      setPlace(shown.length === 0 ? null : { top: (frame.current?.offsetTop ?? 0) + Math.max(...shown.map((box) => box.bottom)) + 8, left: Math.max(8, Math.min(...shown.map((box) => box.left))) })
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
  }, [document, origins, frame, around])
  if (found === undefined || place === null) return null
  return (
    <button className="btn-sm la" type="button" style={place} aria-label={`${Lists.plus(found.list)} zu „${found.list.label}“`} onClick={() => controller.addItem(found.path, found.list)}>
      {Lists.plus(found.list)}
    </button>
  )
}
