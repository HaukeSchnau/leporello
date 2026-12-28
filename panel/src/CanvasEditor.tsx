import { Editor as TipTap, type NodeViewRenderer } from "@tiptap/core"
import { DOMSerializer, type Node as DocNode } from "@tiptap/pm/model"
import { TextSelection } from "@tiptap/pm/state"
import { useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { type ReactNode, useLayoutEffect, useRef, useState } from "react"
import { Canvas } from "./Canvas.ts"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { FieldEditor } from "./Formular.tsx"
import { PlainText } from "./PlainText.ts"
import { RichText } from "./RichText.ts"
import { canShow, extensionsFor, holdsFor, type Hooks, RichTextTools, SYNC, sync, takenBy } from "./RichTextInput.tsx"

// The editor of the one text that is edited on the page canvas. It turns the element that shows the
// Field into an input, writes to the same atom as the card, and gives the element back when it closes.

/** The text being edited on the canvas, and where the person clicked to edit it. */
export interface Session {
  readonly path: string
  readonly element: HTMLElement
  readonly at: { readonly left: number; readonly top: number }
}

/** The Fields a person can type into on the page. A click on any other Field selects it in the card. */
export type TextField = Dump.TextField | Dump.PlainField | Dump.RichTextField
export const isText = (field: Dump.Field): field is TextField => field.type === "text" || field.type === "tel" || field.type === "email" || field.type === "richtext"

interface Props<F> {
  readonly session: Session
  readonly field: F
  readonly controller: Editor.Controller
  /** Tells the canvas which element it must leave alone, and null once that is over. */
  readonly onHost: (host: HTMLElement | null) => void
  readonly onDone: () => void
}

interface RichTextProps<F> extends Props<F> {
  /** The Embeds in the text as the Site rendered them last. */
  readonly embeds: ReadonlyMap<string, ReadonlyArray<Node>>
  /** Puts the toolbar over the text. */
  readonly place: (host: HTMLElement, tools: ReactNode) => ReactNode
}

/** The session's element. An editor that closed just now may have put a new one in its place. */
const hostOf = (session: Session): HTMLElement | undefined =>
  session.element.isConnected ? session.element : Canvas.fieldElements(session.element.ownerDocument, session.path)[0]

export function CanvasEditor(props: RichTextProps<TextField>) {
  const { field } = props
  return field.type === "richtext" ? <RichTextOnPage {...props} field={field} /> : <TextOnPage {...props} field={field} />
}

const useInvalid = (path: string, host: HTMLElement | null) => {
  const invalid = useAtomValue(Editor.problemAtom(path)) !== undefined
  useLayoutEffect(() => {
    if (host !== null) host.setAttribute("aria-invalid", String(invalid))
  }, [host, invalid])
}

function TextOnPage({ session, field, controller, onHost, onDone }: Props<Dump.TextField | Dump.PlainField>) {
  const [value, setValue] = useAtom(Editor.valueAtom(session.path))
  const text = Predicate.isString(value) ? value : ""
  const [host, setHost] = useState<HTMLElement | null>(null)
  const editor = useRef<PlainText.PlainText | null>(null)
  const latest = useRef({ text, setValue, onDone })
  latest.current = { text, setValue, onDone }

  useLayoutEffect(() => {
    const element = hostOf(session)
    if (element === undefined) return latest.current.onDone()
    onHost(element)
    setHost(element)
    editor.current = PlainText.edit(element, {
      text: latest.current.text,
      label: field.label,
      multiline: field.type === "text" && field.multiline === true,
      onText: (next) => {
        latest.current.setValue(next === "" ? null : next)
        controller.schedule()
      },
      onDone: () => latest.current.onDone(),
      onUndo: controller.undo,
      onRedo: controller.redo,
    })
    element.addEventListener("blur", controller.settle)
    return () => {
      element.removeEventListener("blur", controller.settle)
      editor.current?.close()
      editor.current = null
      onHost(null)
      controller.settle()
    }
  }, [session, field, controller, onHost])

  useLayoutEffect(() => editor.current?.set(text), [text])
  useInvalid(session.path, host)
  return null
}

/** Shows each Embed as the Site rendered it, and one the Site has not rendered yet as a labelled box. */
const embedView =
  (rendered: { readonly current: ReadonlyMap<string, ReadonlyArray<Node>> }, shown: Set<() => void>, embeds: Dump.Embeds): NodeViewRenderer =>
  ({ node, view }) => {
    let now: DocNode = node
    const page = view.dom.ownerDocument
    const dom = page.createElement("div")
    dom.contentEditable = "false"
    const show = () => {
      const id = String(now.attrs["id"])
      const nodes = rendered.current.get(id)
      if (nodes !== undefined) return dom.replaceChildren(...nodes.map((part) => page.importNode(part, true)))
      const box = page.createElement("div")
      box.className = "leporello-embed-new"
      box.textContent = embeds[String(now.attrs["type"])]?.label ?? String(now.attrs["type"])
      dom.replaceChildren(box)
    }
    show()
    shown.add(show)
    return {
      dom,
      update: (next) => {
        if (next.type !== now.type || next.attrs["id"] !== now.attrs["id"]) return false
        now = next
        return true
      },
      ignoreMutation: () => true,
      destroy: () => shown.delete(show),
    }
  }

/** The document as the Site would render it, with each Embed as it shows now, until the next render replaces it. */
const rendering = (editor: TipTap, page: Document): DocumentFragment => {
  const fragment = page.createDocumentFragment()
  fragment.append(DOMSerializer.fromSchema(editor.schema).serializeFragment(editor.state.doc.content, { document: page }))
  const blocks = [...fragment.childNodes]
  editor.state.doc.forEach((node, pos, index) => {
    if (node.type.name !== "embed") return
    const id = String(node.attrs["id"])
    const shown = editor.view.nodeDOM(pos)?.childNodes ?? []
    blocks[index]?.replaceWith(page.createComment(`leporello:${id}`), ...shown, page.createComment(`/leporello:${id}`))
  })
  return fragment
}

function RichTextOnPage(props: RichTextProps<Dump.RichTextField>) {
  const { session, field, controller, onHost } = props
  const embeds = useAtomValue(Editor.embedsAtom)
  const [value, setValue] = useAtom(Editor.valueAtom(session.path))
  const [open, setOpen] = useState<{ readonly editor: TipTap; readonly host: HTMLElement; readonly holds: RichText.Holds } | null>(null)
  const hooks = useRef<Hooks>({ openLink: () => {}, editEmbed: () => {} })
  const rendered = useRef(props.embeds)
  const shown = useRef(new Set<() => void>())
  const latest = useRef({ value, setValue, onDone: props.onDone })
  latest.current = { value, setValue, onDone: props.onDone }

  useLayoutEffect(() => {
    const host = hostOf(session)
    if (host === undefined) return latest.current.onDone()
    const page = host.ownerDocument
    const before = host.cloneNode(false) as HTMLElement
    const children = [...host.childNodes]
    const initial = latest.current.value
    const holds = holdsFor(field, embeds, initial)
    // The card says why such a text can't be edited.
    if (!canShow(holds, initial)) return latest.current.onDone()
    rendered.current = Canvas.embedsIn(host)
    onHost(host)
    host.replaceChildren()
    host.setAttribute(Canvas.EDITING, "")
    // A value beside other content shows in an element without a box of its own, which can't take the focus.
    if (host.style.display === "contents") host.style.display = "block"
    const editor = new TipTap({
      element: { mount: host },
      // The panel's stylesheets don't reach the frame; Canvas.ts holds what the editor needs there.
      injectCSS: false,
      extensions: extensionsFor(holds, takenBy(field, embeds), hooks, embedView(rendered, shown.current, embeds)),
      content: RichText.toEditor(initial),
      editorProps: {
        attributes: { role: "textbox", "aria-multiline": "true", "aria-label": field.label },
        handleKeyDown: (_view, event) => {
          if (event.key !== "Escape") return false
          latest.current.onDone()
          return true
        },
      },
      onUpdate: ({ editor, transaction }) => {
        if (transaction.getMeta(SYNC) === true) return
        latest.current.setValue(RichText.fromEditor(editor.getJSON()))
        controller.schedule()
      },
      onBlur: controller.settle,
    })
    const at = editor.view.posAtCoords(session.at)?.pos ?? editor.state.doc.content.size
    editor.view.dispatch(editor.state.tr.setSelection(TextSelection.near(editor.state.doc.resolve(at))))
    Canvas.focus(host)
    // The browser puts the caret at the start; this puts it where the click was, before the editor takes the start for the person's choice.
    editor.view.focus()
    setOpen({ editor, host, holds })
    return () => {
      const after = rendering(editor, page)
      const unchanged = latest.current.value === initial
      editor.destroy()
      Canvas.copyAttributes(host, before)
      host.replaceChildren(...(unchanged ? children : [after]))
      host.blur()
      setOpen(null)
      onHost(null)
      controller.settle()
    }
  }, [session, field, embeds, controller, onHost])

  useLayoutEffect(() => {
    if (open === null) return
    // Undo may bring back what this editor was not made for. The page shows it, and the next click opens an editor that is.
    if (!canShow(open.holds, value)) return latest.current.onDone()
    sync(open.editor, value)
  }, [open, value])
  // A new render brings an inserted or changed Embed as the Site shows it.
  useLayoutEffect(() => {
    if (props.embeds.size === 0) return
    rendered.current = props.embeds
    for (const show of shown.current) show()
  }, [props.embeds])
  useInvalid(session.path, open?.host ?? null)

  if (open === null) return null
  return props.place(
    open.host,
    <RichTextTools
      editor={open.editor}
      hooks={hooks}
      field={field}
      embeds={embeds}
      value={value}
      onSettle={controller.settle}
      onUndoTo={controller.undoTo}
      editsEmbeds
      embedFields={(embed, definition) =>
        definition?.fields.map((sub) => <FieldEditor key={sub.name} field={sub} path={FieldPath.join(session.path, embed, sub.name)} controller={controller} />)
      }
    />,
  )
}
