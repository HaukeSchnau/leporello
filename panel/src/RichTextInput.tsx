import { RegistryContext } from "@effect/atom-react"
import { Extension, getSchema, Node, type NodeViewRenderer } from "@tiptap/core"
import Bold from "@tiptap/extension-bold"
import Document from "@tiptap/extension-document"
import Heading, { type Level } from "@tiptap/extension-heading"
import Italic from "@tiptap/extension-italic"
import LinkMark from "@tiptap/extension-link"
import { BulletList, ListItem, ListKeymap, OrderedList } from "@tiptap/extension-list"
import Paragraph from "@tiptap/extension-paragraph"
import Text from "@tiptap/extension-text"
import { dropCursor } from "@tiptap/pm/dropcursor"
import { GapCursor, gapCursor } from "@tiptap/pm/gapcursor"
import { Plugin, type Selection, TextSelection } from "@tiptap/pm/state"
import { type Editor as TipTap, EditorContent, NodeViewWrapper, type ReactNodeViewProps, ReactNodeViewRenderer, useEditor, useEditorState } from "@tiptap/react"
import { useAtomValue } from "@effect/atom-react"
import { type FormEvent, type ReactNode, useCallback, useContext, useEffect, useId, useMemo, useRef, useState } from "react"
import { Draft } from "./Draft.ts"
import { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { EmbedLine } from "./EmbedLine.tsx"
import { FieldPath } from "./FieldPath.ts"
import { Link } from "./Link.ts"
import { LinkPicker, useTargets } from "./LinkPicker.tsx"
import { Menu, MenuItem } from "./Menu.tsx"
import { RichText } from "./RichText.ts"
import { showModal } from "./Scroll.ts"

// One TipTap editor per rich text Field. Its schema holds only the nodes, marks and heading levels
// the Field allows, so nothing else can be typed or pasted. The panel keeps one undo history, the
// Draft's, so TipTap's own history stays out; the panel's own Ctrl+Z and redo keys (App.tsx) reach
// the Draft before ProseMirror sees them.

/** Marks a transaction that brings the editor up to the Draft, so it isn't written back. */
export const SYNC = "leporello.sync"

export interface Hooks {
  readonly openLink: () => void
  readonly editEmbed: (id: string) => void
}

/**
 * What a heading is called: the first level the Field allows is the one a text is divided with, and the others go
 * below it. One an update took from the Field has no place among them.
 */
const headingName = (level: number, allowed: ReadonlyArray<number>): string => {
  const at = allowed.toSorted((a, b) => a - b).indexOf(level)
  return at === -1 ? "Frühere Überschrift" : (["Zwischenüberschrift", "Kleinere Zwischenüberschrift", "Noch kleinere Zwischenüberschrift"][at] ?? `Zwischenüberschrift, Größe ${at + 1}`)
}

const isLevel = (level: number): level is Level => Number.isInteger(level) && level >= 1 && level <= 6

function EmbedCard(props: { readonly view: ReactNodeViewProps; readonly embeds: Dump.Embeds; readonly hooks: { readonly current: Hooks } }) {
  const node = props.view.node.toJSON()
  if (!FieldPath.isEmbedNode(node)) return null
  const { id, type, fields } = node.attrs
  const embed = props.embeds[type]
  const incomplete = Dump.shown(embed?.fields ?? [], fields).some((sub) =>
    Dump.isEditable(sub) ? Dump.problem(Dump.valueSchema(sub, props.embeds), fields[sub.name] ?? null) !== undefined : sub.required === true && (fields[sub.name] ?? null) === null,
  )
  return (
    <NodeViewWrapper className={props.view.selected ? "embed sel" : "embed"} role="group" aria-label={embed?.label ?? type} data-drag-handle="">
      <span className="embed-l">{embed?.label ?? type}</span>
      <EmbedLine embed={embed} values={fields} />
      {incomplete && (
        <span className="problem">
          <span className="problem-mk" aria-hidden="true">!</span> Bitte ergänzen
        </span>
      )}
      <button className="btn-sm" type="button" onClick={() => props.hooks.current.editEmbed(id)}>
        Bearbeiten
      </button>
    </NodeViewWrapper>
  )
}

/** Shift+Enter: a new line in the same paragraph, which keeps the marks the text has there. */
const LineBreak = Node.create({
  name: "hardBreak",
  inline: true,
  group: "inline",
  selectable: false,
  linebreakReplacement: true,
  parseHTML: () => [{ tag: "br" }],
  renderHTML: () => ["br"],
  renderText: () => "\n",
  addKeyboardShortcuts() {
    return {
      "Shift-Enter": ({ editor }) =>
        editor.commands.command(({ state, tr }) => {
          const marks = state.storedMarks ?? state.selection.$from.marks()
          tr.replaceSelectionWith(this.type.create(null, null, marks), false).ensureMarks(marks)
          return true
        }),
    }
  },
})

export const takenBy = (field: Dump.RichTextField, embeds: Dump.Embeds): RichText.Holds => ({
  nodes: field.nodes,
  marks: field.marks ?? [],
  levels: field.nodes.includes("heading") ? (field.headingLevels ?? []) : [],
  embeds: Dump.allowedEmbeds(field, embeds).length > 0,
})

/** What the editor of a Field holds for `value`: what the Field takes, and what the text has besides. */
export const holdsFor = (field: Dump.RichTextField, embeds: Dump.Embeds, value: unknown): RichText.Holds => RichText.holdingAlso(takenBy(field, embeds), value)

/** An extension for what only the text still has: no paste, no shortcut and no typed sign brings more of it. */
const heldOnly = { parseHTML: () => [], addInputRules: () => [], addPasteRules: () => [], addKeyboardShortcuts: () => ({}) }

/** Whether an editor that holds `holds` can show `value` at all. A hand edit or an import may leave a node no editor knows. */
export const canShow = (holds: RichText.Holds, value: unknown): boolean => {
  try {
    getSchema(extensionsFor(holds, holds, { current: { openLink: () => {}, editEmbed: () => {} } }, () => ({ dom: document.createElement("div") }))).nodeFromJSON(RichText.toEditor(value))
    return true
  } catch {
    return false
  }
}

/**
 * The editor's extensions for what it holds, nodes, marks, heading levels and Embeds, and the
 * panel's keys. Only what the Field `takes` can be typed or pasted. `embedView` shows an Embed between the text.
 */
export const extensionsFor = (holds: RichText.Holds, takes: RichText.Holds, hooks: { current: Hooks }, embedView: NodeViewRenderer) => {
  const nodes = new Set(holds.nodes)
  const marks = new Set(holds.marks)
  const lists = (["bulletList", "orderedList"] as const).filter((list) => nodes.has(list))
  const levels = takes.levels.filter(isLevel)
  const only = (name: string) => (takes.nodes.includes(name) || takes.marks.includes(name) ? {} : heldOnly)
  return [
    Document.extend({ content: holds.embeds ? "(block | embed)+" : "block+" }),
    Paragraph,
    Text,
    LineBreak,
    ...(nodes.has("heading") && holds.levels.some(isLevel)
      ? [
          // Every pasted heading becomes the nearest level the Field allows. An old one shows at its own.
          Heading.extend({
            parseHTML: () => (levels.length === 0 ? [] : [1, 2, 3, 4, 5, 6].map((level) => ({ tag: `h${level}`, attrs: { level: RichText.nearestLevel(level, levels) } }))),
            renderHTML: ({ node }) => [`h${node.attrs["level"]}`, 0],
          }).configure({ levels }),
        ]
      : []),
    // A list item holds paragraphs and the Field's lists, as the server checks.
    ...(lists.length === 0 ? [] : [ListItem.extend({ content: `paragraph (paragraph | ${lists.join(" | ")})*` }), ListKeymap]),
    ...(nodes.has("bulletList") ? [BulletList.extend(only("bulletList"))] : []),
    ...(nodes.has("orderedList") ? [OrderedList.extend(only("orderedList"))] : []),
    ...(marks.has("bold") ? [Bold.extend(only("bold"))] : []),
    ...(marks.has("italic") ? [Italic.extend(only("italic"))] : []),
    ...(marks.has("link")
      ? [
          // fromEditor keeps only a link's href, whatever attributes TipTap's Link mark carries.
          LinkMark.extend(only("link")).configure({
            openOnClick: false,
            autolink: false,
            isAllowedUri: (href) => Link.isHref(href),
          }),
        ]
      : []),
    ...(!holds.embeds
      ? []
      : [
          Node.create({
            name: "embed",
            group: "embed",
            atom: true,
            draggable: true,
            addAttributes: () => ({ id: { default: null, rendered: false }, type: { default: null, rendered: false }, fields: { default: {}, rendered: false } }),
            // Never parsed from a paste: a copy would carry its original's ID.
            parseHTML: () => [],
            renderHTML: () => ["div", { class: "embed" }],
            addNodeView: () => embedView,
          }),
        ]),
    Extension.create({
      name: "leporello",
      addKeyboardShortcuts: () => ({
        ...(marks.has("link") ? { "Mod-k": () => (hooks.current.openLink(), true) } : {}),
      }),
      // The gap cursor lets the cursor sit beside an Embed where no paragraph is, so typing goes on after one.
      addProseMirrorPlugins: () => [new Plugin({ props: { transformPastedHTML: RichText.rowsFromTables } }), gapCursor(), dropCursor({ color: "currentColor", width: 2 })],
    }),
  ]
}

/** Brings the editor to `value` by replacing only the range that differs, so the cursor stays where it was. */
export const sync = (editor: TipTap, value: unknown) => {
  if (Draft.equal(RichText.fromEditor(editor.getJSON()), value)) return
  const { doc, tr } = editor.state
  const next = editor.schema.nodeFromJSON(RichText.toEditor(value))
  const start = doc.content.findDiffStart(next.content)
  const end = doc.content.findDiffEnd(next.content)
  if (start === null || end === null) return
  const overlap = Math.max(0, start - Math.min(end.a, end.b))
  editor.view.dispatch(tr.replace(start, end.a + overlap, next.slice(start, end.b + overlap)).setMeta(SYNC, true))
}

/** The word the cursor stands in or at, which is what a link is set on when nothing is marked. */
const wordAt = ({ $from, empty }: Selection): { readonly from: number; readonly to: number } | undefined => {
  if (!empty || !$from.parent.isTextblock) return undefined
  const text = $from.parent.textBetween(0, $from.parent.content.size, undefined, "\n")
  const before = text.slice(0, $from.parentOffset).split(/[^\p{L}\p{N}\p{M}_-]/u).at(-1)?.length ?? 0
  const after = /^[\p{L}\p{N}\p{M}_-]*/u.exec(text.slice($from.parentOffset))?.[0].length ?? 0
  return before + after === 0 ? undefined : { from: $from.pos - before, to: $from.pos + after }
}

const findEmbed = (editor: TipTap, id: string): { readonly pos: number; readonly size: number } | undefined => {
  let found: { pos: number; size: number } | undefined
  editor.state.doc.forEach((node, pos) => {
    if (node.type.name === "embed" && node.attrs["id"] === id) found = { pos, size: node.nodeSize }
  })
  return found
}

/** Focuses the editor right after an Embed, in the gap after it when no paragraph follows. */
const focusAfter = (editor: TipTap, id: string) => {
  const found = findEmbed(editor, id)
  if (found !== undefined) {
    const { doc, tr } = editor.state
    const $after = doc.resolve(found.pos + found.size)
    editor.view.dispatch(tr.setSelection($after.nodeAfter?.isTextblock === true ? TextSelection.create(doc, $after.pos + 1) : new GapCursor($after)))
  }
  editor.view.focus()
}

/** Up to how many characters a text is a short one, which needs no large box. */
const SHORT = 400

export const Modal = (props: { readonly title: string; readonly className?: string; readonly onClose: () => void; readonly children: ReactNode }) => {
  const ref = useRef<HTMLDialogElement>(null)
  const titleId = useId()
  useEffect(() => {
    // What scrolls can take the focus too, and would get it before the first box inside it.
    ref.current?.querySelector(".dlg-scroll :is(input, select, textarea, button):enabled")?.setAttribute("autofocus", "")
    showModal(ref.current)
    const [dialog, content] = [ref.current, ref.current?.querySelector(".dlg-scroll")]
    if (dialog === null || content == null || !dialog.classList.contains("dlg-steady")) return
    // It keeps its height while someone writes. It has what its content needs as it opens, and again when that gets more photos.
    const fit = (top: number) => {
      const needs = dialog.offsetHeight + content.scrollHeight - content.clientHeight
      if (content.scrollHeight > content.clientHeight) dialog.style.height = `min(${needs}px, calc(100dvh - ${top + 16}px))`
    }
    fit(16)
    const count = () => content.querySelectorAll(".li, .cap").length
    let entries = count()
    const grown = new MutationObserver(() => {
      const [before, now] = [entries, count()]
      entries = now
      if (now <= before) return
      // Its top stays, with the buttons there.
      const { top } = dialog.getBoundingClientRect()
      dialog.style.marginTop = `${top}px`
      fit(top)
    })
    grown.observe(content, { childList: true, subtree: true })
    return () => grown.disconnect()
  }, [])
  return (
    <dialog
      ref={ref}
      className={props.className === undefined ? "dlg" : `dlg ${props.className}`}
      aria-labelledby={titleId}
      // React tells a window about the ones opened from it too, and closing those leaves this one open.
      onClose={(event) => event.target === event.currentTarget && props.onClose()}
    >
      <h2 className="dlg-t" id={titleId}>
        {props.title}
      </h2>
      {props.children}
    </dialog>
  )
}

function LinkDialog(props: { readonly href: string | null; readonly onSet: (href: string) => void; readonly onRemove: () => void; readonly onClose: () => void }) {
  const [href, setHref] = useState(props.href)
  const [missing, setMissing] = useState(false)
  const marked = useRef<string | undefined>(undefined)
  const mark = useCallback((target: string | undefined) => void (marked.current = target), [])
  const submit = (event: FormEvent) => {
    event.preventDefault()
    const target = marked.current ?? href
    if (target !== null && Link.isHref(target)) return props.onSet(target)
    setMissing(target === null)
  }
  return (
    <Modal title="Wohin führt der Link?" className="dlg-steady" onClose={props.onClose}>
      <form onSubmit={submit}>
        <div className="dlg-scroll">
          <LinkPicker
            value={href}
            autoFocus
            onMarked={mark}
            problem={missing ? "Wähl aus, wohin der Link führen soll." : undefined}
            onChange={(next) => {
              setHref(next)
              setMissing(false)
            }}
          />
        </div>
        <div className="dlg-b">
          <button className="btn-pri" type="submit">
            Link setzen
          </button>
          {props.href !== null && (
            <button className="btn-sm" type="button" onClick={props.onRemove}>
              Link entfernen
            </button>
          )}
          <button className="btn-sm" type="button" onClick={props.onClose}>
            Abbrechen
          </button>
        </div>
      </form>
    </Modal>
  )
}

interface ToolsProps {
  readonly field: Dump.RichTextField
  readonly embeds: Dump.Embeds
  readonly value: unknown
  /** Closes the open undo step, so the next edit starts its own. */
  readonly onSettle: () => void
  /** Takes back what was done since the undo step `step`. */
  readonly onUndoTo: (step: unknown) => void
  /** The inputs for an Embed's Fields; an Embed the Schema no longer declares has none. */
  readonly embedFields: (id: string, embed: Dump.Embed | undefined) => ReactNode
}

type InputProps = ToolsProps & {
  readonly labelledBy: string
  readonly describedBy: string
  readonly invalid: boolean
  readonly onChange: (value: RichText.Doc | null) => void
}

/** The editor for a text. One it can't hold whole shows to read, since editing would drop what it doesn't know. */
export function RichTextInput(props: InputProps) {
  const { field, embeds, value } = props
  const [known, setKnown] = useState(() => holdsFor(field, embeds, value))
  // Only ever more, so that taking the last old heading out keeps the editor and its cursor.
  const holds = RichText.holdingAlso(known, value)
  if (!Draft.equal(holds, known)) setKnown(holds)
  const isShown = useMemo(() => canShow(holds, value), [JSON.stringify(holds), value])
  if (!isShown)
    return (
      <div className="rt-read" role="group" aria-labelledby={props.labelledBy}>
        <p className="hint">In diesem Text ist etwas, das sich hier nicht bearbeiten lässt. Er bleibt, wie er ist. Ändern kann ihn, wer eure Website betreut.</p>
        <p>{RichText.plain(value)}</p>
      </div>
    )
  return <RichTextEditor key={JSON.stringify(holds)} {...props} holds={holds} />
}

function RichTextEditor(props: InputProps & { readonly holds: RichText.Holds }) {
  const { embeds } = props
  const hooks = useRef<Hooks>({ openLink: () => {}, editEmbed: () => {} })
  const changed = useRef(props.onChange)
  changed.current = props.onChange

  const editor = useEditor(
    {
      extensions: extensionsFor(props.holds, takenBy(props.field, embeds), hooks, ReactNodeViewRenderer((view: ReactNodeViewProps) => <EmbedCard view={view} embeds={embeds} hooks={hooks} />)),
      content: RichText.toEditor(props.value),
      shouldRerenderOnTransaction: false,
      // useEditor hands these options to the editor on every render, so the attributes stay current.
      editorProps: {
        attributes: {
          class: "rt-body",
          role: "textbox",
          "aria-multiline": "true",
          "aria-labelledby": props.labelledBy,
          "aria-describedby": props.describedBy,
          "aria-invalid": String(props.invalid),
          ...((props.field.maxLength ?? Infinity) <= SHORT ? { "data-short": "" } : {}),
        },
      },
      onUpdate: ({ editor, transaction }) => {
        if (transaction.getMeta(SYNC) !== true) changed.current(RichText.fromEditor(editor.getJSON()))
      },
      onBlur: () => props.onSettle(),
    },
    [],
  )
  useEffect(() => sync(editor, props.value), [editor, props.value])

  return (
    <div className={props.invalid ? "rt bad" : "rt"}>
      <RichTextTools {...props} editor={editor} hooks={hooks} />
      <EditorContent editor={editor} />
    </div>
  )
}

/**
 * The toolbar of a rich text editor with its dialogs. It offers only what the Field allows, and where the
 * cursor stands in something an update took from the Field, the way out of it. The card
 * shows it above the editor, and the page canvas above the text it edits.
 */
export function RichTextTools(
  props: ToolsProps & {
    readonly editor: TipTap
    readonly hooks: { current: Hooks }
    /** Whether the toolbar offers to edit the selected Embed, where the Embed itself has no button. */
    readonly editsEmbeds?: boolean
  },
) {
  const { editor, field, hooks } = props
  const targets = useTargets()
  const [link, setLink] = useState<{ readonly href: string | null } | null>(null)
  const registry = useContext(RegistryContext)
  /** The Embed whose dialog is open, and the last undo step before it was. */
  const [opened, setOpened] = useState<{ readonly id: string; readonly after: unknown } | null>(null)
  const editing = opened?.id ?? null
  const setEditing = (id: string | null, after?: unknown) => {
    if (id !== null) props.onSettle()
    setOpened(id === null ? null : { id, after: after === undefined ? registry.get(Editor.lastStepAtom) : after })
  }
  // The Embed whose dialog just closed. The editor takes the focus once the modal dialog is gone, since it makes the page inert.
  const [closed, setClosed] = useState<string | null>(null)
  const [inserting, setInserting] = useState(false)
  const insertButton = useRef<HTMLButtonElement>(null)
  const menuId = useId()
  hooks.current = {
    openLink: () => setLink({ href: editor.isActive("link") ? String(editor.getAttributes("link")["href"]) : null }),
    editEmbed: setEditing,
  }

  // What the cursor is wanted for in an Embed has its box in the Embed's dialog.
  const wanted = /\/(em_[^/]+)\//.exec(useAtomValue(Editor.focusAtom) ?? "")?.[1]
  const isHere = wanted !== undefined && FieldPath.embeds(props.value).some((node) => node.attrs.id === wanted)
  useEffect(() => {
    if (isHere) setEditing(wanted)
  }, [isHere, wanted])

  useEffect(() => {
    if (closed === null) return
    focusAfter(editor, closed)
    setClosed(null)
  }, [editor, closed])

  const state = useEditorState({
    editor,
    selector: ({ editor }) => ({
      bold: editor.isActive("bold"),
      italic: editor.isActive("italic"),
      link: editor.isActive("link"),
      bulletList: editor.isActive("bulletList"),
      orderedList: editor.isActive("orderedList"),
      block: editor.isActive("heading") ? String(editor.getAttributes("heading")["level"]) : "p",
      embed: editor.isActive("embed") ? String(editor.getAttributes("embed")["id"]) : null,
    }),
  })

  const marks = new Set(field.marks ?? [])
  const nodes = new Set(field.nodes)
  const allowed = nodes.has("heading") ? (field.headingLevels ?? []).filter(isLevel) : []
  const at = Number(state.block)
  const levels = isLevel(at) && !allowed.includes(at) ? [...allowed, at] : allowed
  // An Embed with a required Field the panel can't edit yet waits for that Field's editor. An image or a file picks from the library.
  const insertable = Dump.allowedEmbeds(field, props.embeds).filter(({ embed }) => embed.fields.every((sub) => Dump.isEditable(sub) || Dump.picks(sub) !== undefined || sub.required !== true))
  const editingNode = editing === null ? undefined : FieldPath.embeds(props.value).find((node) => node.attrs.id === editing)

  // Toolbar buttons keep the editor's selection: they act on mouse down without taking focus.
  const tool = (label: string, active: boolean, run: () => void, className?: string) => (
    <button
      className={className === undefined ? "tool" : `tool ${className}`}
      type="button"
      aria-pressed={active}
      onMouseDown={(event) => event.preventDefault()}
      onClick={run}
    >
      {label}
    </button>
  )

  const insert = (name: string, embed: Dump.Embed) => {
    const node = FieldPath.newEmbed(name, embed)
    setInserting(false)
    props.onSettle()
    const before = registry.get(Editor.lastStepAtom)
    editor.chain().focus().insertContent(node).run()
    props.onSettle()
    setEditing(node.attrs.id, before)
  }

  return (
    <>
      <div className="rt-tools" role="toolbar" aria-label={`${field.label} formatieren`}>
        {levels.length > 0 && (
          <select
            className="tool-sel"
            aria-label="Textart"
            value={state.block}
            onChange={(event) => {
              const level = Number(event.currentTarget.value)
              const chain = editor.chain().focus()
              ;(isLevel(level) ? chain.setHeading({ level }) : chain.setParagraph()).run()
            }}
          >
            <option value="p">Absatz</option>
            {levels.map((level) => (
              <option key={level} value={String(level)}>
                {headingName(level, allowed)}
              </option>
            ))}
          </select>
        )}
        {(marks.has("bold") || state.bold) && tool("Fett", state.bold, () => editor.chain().focus().toggleBold().run(), "b")}
        {(marks.has("italic") || state.italic) && tool("Kursiv", state.italic, () => editor.chain().focus().toggleItalic().run(), "i")}
        {(marks.has("link") || state.link) && tool("Link", state.link, () => hooks.current.openLink())}
        {(nodes.has("bulletList") || state.bulletList) && tool("Liste", state.bulletList, () => editor.chain().focus().toggleBulletList().run())}
        {(nodes.has("orderedList") || state.orderedList) && tool("Nummeriert", state.orderedList, () => editor.chain().focus().toggleOrderedList().run())}
        {props.editsEmbeds === true && state.embed !== null && tool("Bearbeiten", false, () => hooks.current.editEmbed(state.embed ?? ""))}
        {insertable.length > 0 && (
          <span>
            <button ref={insertButton} className="tool" type="button" aria-haspopup="menu" aria-expanded={inserting} aria-controls={menuId} onClick={() => setInserting(!inserting)}>
              Einfügen
            </button>
            {inserting && (
              <Menu
                id={menuId}
                label="Einfügen"
                onClose={() => {
                  setInserting(false)
                  insertButton.current?.focus()
                }}
              >
                {insertable.map(({ name, embed }) => (
                  <MenuItem key={name} onChoose={() => insert(name, embed)}>
                    {embed.label}
                  </MenuItem>
                ))}
              </Menu>
            )}
          </span>
        )}
      </div>
      {link !== null && (
        <LinkDialog
          href={link.href}
          onSet={(href) => {
            setLink(null)
            const word = editor.isActive("link") ? undefined : wordAt(editor.state.selection)
            const chain = editor.chain().focus().extendMarkRange("link")
            if (word !== undefined) chain.setTextSelection(word).setLink({ href }).setTextSelection(word.to).run()
            else if (editor.state.selection.empty && !editor.isActive("link"))
              chain.insertContent({ type: "text", text: Link.wordsFor(href, targets.pages, targets.files ?? [], targets.sectionAt(href)?.name), marks: [{ type: "link", attrs: { href } }] }).run()
            else chain.setLink({ href }).run()
          }}
          onRemove={() => {
            setLink(null)
            editor.chain().focus().extendMarkRange("link").unsetLink().run()
          }}
          onClose={() => {
            setLink(null)
            // After Escape the browser gives the text the focus without the cursor, and what is typed then would be lost.
            requestAnimationFrame(() => editor.view.focus())
          }}
        />
      )}
      {editingNode !== undefined && (
        <EmbedDialog
          title={props.embeds[editingNode.attrs.type]?.label ?? editingNode.attrs.type}
          onRemove={() => {
            const found = findEmbed(editor, editingNode.attrs.id)
            setEditing(null)
            props.onSettle()
            if (found !== undefined) editor.chain().focus().deleteRange({ from: found.pos, to: found.pos + found.size }).run()
            props.onSettle()
          }}
          onClose={() => {
            setEditing(null)
            setClosed(editingNode.attrs.id)
            props.onSettle()
          }}
          onCancel={() => {
            const after = opened?.after
            setEditing(null)
            setClosed(editingNode.attrs.id)
            props.onSettle()
            props.onUndoTo(after)
          }}
        >
          {props.embedFields(editingNode.attrs.id, props.embeds[editingNode.attrs.type])}
        </EmbedDialog>
      )}
    </>
  )
}

function EmbedDialog(props: { readonly title: string; readonly onRemove: () => void; readonly onCancel: () => void; readonly onClose: () => void; readonly children: ReactNode }) {
  return (
    <Modal title={props.title} className="dlg-steady" onClose={props.onClose}>
      <div className="dlg-scroll">{props.children}</div>
      <div className="dlg-b">
        <button className="btn-pri" type="button" onClick={props.onClose}>
          Fertig
        </button>
        <button className="btn-sm" type="button" onClick={props.onCancel}>
          Abbrechen
        </button>
        <button className="btn-sm" type="button" onClick={props.onRemove}>
          Aus dem Text entfernen
        </button>
      </div>
    </Modal>
  )
}
