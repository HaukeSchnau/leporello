import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { arrayMove } from "@dnd-kit/sortable"
import { type KeyboardEvent, type ReactNode, useCallback, useContext, useEffect, useId, useRef, useState } from "react"
import { AddFiles } from "./AddFiles.tsx"
import { AltText } from "./AltText.ts"
import { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { About, FieldEditor, FieldList } from "./Formular.tsx"
import { Caption, WHY } from "./ImageDescription.tsx"
import { Library } from "./Library.ts"
import { Lines } from "./Lines.tsx"
import { Lists } from "./Lists.ts"
import { Menu, MenuItem } from "./Menu.tsx"
import { Names } from "./Names.ts"
import { Panel } from "./Panel.ts"
import { Handle, Sortable, useEntry } from "./Sortable.tsx"
import { Sight } from "./Sight.ts"
import { UploadList } from "./UploadList.tsx"
import { Uploads } from "./Uploads.ts"

// A list Field. What it looks like follows from its Fields (Lists.ts), and it has one way to add an entry: at its end,
// or between two entries where the pointer is.

/** An entry that left the list, and what its place says until the next edit. */
interface Gone {
  readonly id: string
  readonly at: number
  readonly text: string
  /** The undo step that took it. */
  readonly step: unknown
}

export function ListInput({ field, path, controller }: { readonly field: Dump.ListField; readonly path: string; readonly controller: Editor.Controller }) {
  const registry = useContext(RegistryContext)
  const id = useId()
  const items = FieldPath.items(useAtomValue(Editor.valueAtom(path)))
  const form = Lists.formOf(field)
  const line = Lists.lineOf(field)
  const isGrid = form === "tiles"
  const titleOf = useTitles()
  const place = Uploads.at(useAtomValue(Editor.recordAtom), path)
  const [left, setLeft] = useState<Gone | null>(null)
  const step = useAtomValue(Editor.lastStepAtom)
  // Its line goes with the next edit and leaves its room, since that edit may be a letter further down. It makes way for the entry itself.
  const gone = left === null || items.some(({ id }) => id === left.id) ? null : { at: left.at, line: <GoneLine key="gone" text={left.text} went={left.step !== step} onUndo={controller.undo} /> }

  const leave = (item: FieldPath.Item, said: (name: string) => string, run: () => void) => {
    const at = items.findIndex((other) => other.id === item.id)
    const name = Names.ofItem(field, item, titleOf)
    run()
    setLeft({ id: item.id, at, text: said(Lists.called(field, name, at + 1)), step: registry.get(Editor.lastStepAtom) })
  }
  const remove = (item: FieldPath.Item) =>
    leave(item, (name) => `${name} entfernt.`, () => controller.changeItems(path, (now) => now.filter((other) => other.id !== item.id)))
  const move = (item: FieldPath.Item, to: Lists.Place) => leave(item, (name) => `${name} ist jetzt in „${to.name}“.`, () => controller.moveItem(path, item.id, to.path))
  const sort = (active: string, over: string) =>
    controller.changeItems(path, (now) => {
      const [from, to] = [now.findIndex((item) => item.id === active), now.findIndex((item) => item.id === over)]
      return from === -1 || to === -1 ? now : arrayMove([...now], from, to)
    })

  // An entry that is about a file starts with the file, and any other one with its text.
  const file = Lists.fileOf(field)
  const add = (
    <div className="lst-add">
      {file !== undefined ? (
        <AddFiles list={field} field={file} path={path} controller={controller} />
      ) : (
        <button className="btn-sm" type="button" onClick={() => controller.addItem(path, field)}>
          {Lists.adding(field)}
        </button>
      )}
    </div>
  )
  return (
    <fieldset className="fld lst" aria-describedby={`${id}-about`}>
      <legend className="fld-l">
        {field.label}
        {field.required === true && <span className="req"> (Pflichtfeld)</span>}
      </legend>
      {line !== undefined ? (
        <Lines list={field} line={line} path={path} controller={controller} onMove={sort} onRemove={remove} gone={gone} />
      ) : (
        <>
          {isGrid && add}
          {isGrid && items.length > 0 && isDescribed(field) && <p className="hint">Beschreibung: {WHY}</p>}
          <Sortable ids={items.map((item) => item.id)} isGrid={isGrid} nth={(position) => Lists.nth(field, position)} onMove={sort}>
            <ol className={isGrid ? "lst-items lst-grid" : "lst-items"} onKeyDown={isGrid ? toNextWords : undefined}>
              {items.map((item, index) => [
                gone?.at === index && gone.line,
                <ItemCard key={item.id} list={field} form={form} path={path} item={item} position={index + 1} controller={controller} titleOf={titleOf} onRemove={() => remove(item)} onMove={(to) => move(item, to)} />,
              ])}
              {gone !== null && gone.at >= items.length && gone.line}
            </ol>
          </Sortable>
          {!isGrid && add}
        </>
      )}
      <UploadList uploads={controller.uploads} place={place} />
      <About id={id} field={field} path={path} />
    </fieldset>
  )
}

function GoneLine({ text, went, onUndo }: { readonly text: string; readonly went: boolean; readonly onUndo: () => void }) {
  const back = useRef<HTMLButtonElement>(null)
  // The button that was pressed went with the entry.
  useEffect(() => back.current?.focus({ preventScroll: true }), [])
  return (
    <li className={went ? "li-gone went" : "li-gone"} aria-hidden={went}>
      <span role="status">{text}</span>{" "}
      <button className="chipbtn" type="button" ref={back} onClick={onUndo}>
        Rückgängig
      </button>
    </li>
  )
}

/** Whether a picture's own description stands below it: it must have one, or nothing else says what it shows. */
const isDescribed = (list: Dump.ListField) => {
  const picture = Dump.pictureOf(list)
  return picture?.describedBy === undefined && (picture?.requireAlt === true || Lists.captionsOf(list).length === 0)
}

/** The file an entry of a grid shows, or undefined while it has none or the library is not there yet. */
const useFile = (id: unknown) => {
  const library = useAtomValue(Library.libraryAtom)
  return library.kind === "loaded" ? library.files.find((file) => file.id === id) : undefined
}

/** The titles of the Pages and files, by which an entry that leads to one is called. */
const useTitles = (): Names.TitleOf => {
  const registry = useContext(RegistryContext)
  const auth = useAtomValue(Panel.authAtom)
  const library = useAtomValue(Library.libraryAtom)
  useEffect(() => Library.load(registry), [registry])
  const pages = auth.kind === "in" ? auth.pages : undefined
  const files = library.kind === "loaded" ? library.files : undefined
  return useCallback((id) => (id.startsWith("md_") ? files?.find((file) => file.id === id)?.title : pages?.find((page) => page.id === id)?.title) ?? undefined, [pages, files])
}

const AND = new Intl.ListFormat("de")

const TEXT = "input:not([type=file], [type=checkbox], [type=radio]), textarea, [contenteditable=true]"

const isEmpty = (box: HTMLElement) => (box instanceof HTMLInputElement || box instanceof HTMLTextAreaElement || box instanceof HTMLSelectElement ? box.value === "" : box.textContent === "")

/** Enter goes on to the words of the next picture, and Shift+Enter back to those before: none of them has a second line. */
const toNextWords = (event: KeyboardEvent<HTMLElement>) => {
  const { target } = event
  if (event.key !== "Enter" || event.nativeEvent.isComposing || !(target instanceof HTMLTextAreaElement) || target.closest(".tile") === null || target.getAttribute("aria-multiline") === "true") return
  event.preventDefault()
  const boxes = [...event.currentTarget.querySelectorAll<HTMLElement>(".tile textarea")]
  boxes[boxes.indexOf(target) + (event.shiftKey ? -1 : 1)]?.focus({ preventScroll: true })
}

/** Whether the person is still where they added the entry, and not writing or pressing something else by now. */
const isWaiting = (entry: HTMLElement) => {
  const at = document.activeElement
  return at === null || at === document.body || (!at.matches(TEXT) && (at.classList.contains("la") || at.closest(".lst")?.contains(entry) === true))
}

/** Brings an entry just added into view once, with the cursor in the first Field that is still empty. */
const useArrival = (at: string, isReady: boolean) => {
  const registry = useContext(RegistryContext)
  const isNew = useAtomValue(Editor.addedAtom) === at
  const entry = useRef<HTMLLIElement>(null)
  useEffect(() => {
    const box = entry.current
    if (!isNew || !isReady || box === null) return
    registry.set(Editor.addedAtom, null)
    if (!isWaiting(box)) return
    const boxes = [...box.querySelectorAll<HTMLElement>(`${TEXT}, select`)]
    const first = boxes.find(isEmpty) ?? boxes[0]
    Sight.bring(box, Sight.ROOM)
    first?.focus({ preventScroll: true })
  }, [isNew, isReady, registry, at])
  return { entry, isNew }
}

/** One entry of a list: a line that opens, a picture with its words, or all of its Fields. */
function ItemCard(props: {
  readonly list: Dump.ListField
  readonly form: Lists.Form
  readonly path: string
  readonly item: FieldPath.Item
  readonly position: number
  readonly controller: Editor.Controller
  readonly titleOf: Names.TitleOf
  readonly onRemove: () => void
  readonly onMove: (to: Lists.Place) => void
}) {
  const { list, item, controller } = props
  const sorted = useEntry(item.id)
  const label = Lists.nth(list, props.position)
  const at = FieldPath.item(props.path, item.id)
  const pathOf = (name: string) => FieldPath.join(props.path, item.id, name)
  const picture = Dump.pictureOf(list)
  const file = useFile(picture === undefined ? null : item.fields[picture.name])
  const name = Names.ofItem(list, item, props.titleOf) ?? file?.title ?? undefined
  const inner = list.fields.find((sub): sub is Dump.ListField => sub.type === "list")
  const captions = props.form === "tiles" ? Lists.captionsOf(list) : []
  const describes = props.form === "tiles" && isDescribed(list)
  // A picture's words are written below it, and those of a photo come with the library.
  const { entry, isNew } = useArrival(at, !describes || captions.length > 0 || file !== undefined)
  const pointed = useAtomValue(Editor.pointedInAtom(at))
  const incomplete = useAtomValue(Editor.itemIncompleteAtom(at))
  const isTiled = props.form === "tiles"
  // What has a box below the picture is written there.
  const isBelow = pointed !== null && (captions.some((field) => pathOf(field.name) === pointed) || (describes && picture !== undefined && AltText.at(pathOf(picture.name)) === pointed))
  const wanted = (pointed !== null && !isBelow) || (!isTiled && (isNew || incomplete))
  const [opened, setOpened] = useState(wanted)
  // Opening follows what the person selects on the page, and stays when they select something else.
  const [seen, setSeen] = useState(wanted)
  if (wanted !== seen) {
    setSeen(wanted)
    if (wanted) setOpened(true)
  }
  // One that is added anywhere has the column to itself, but for the group it lies in.
  const added = useAtomValue(Editor.addedAtom)
  const [last, setLast] = useState(added)
  if (added !== last) {
    setLast(added)
    if (added !== null && /\/it_[^/]+$/.test(added) && added !== at && !added.startsWith(`${at}/`)) setOpened(false)
  }
  const open = opened || props.form === "open"
  const isTile = isTiled && !open
  const missing = incomplete ? Lists.missing(list, item) : []
  const lacking = missing[0]
  // What a picture lacks and has a box for says so there.
  const isSaid = isTile && captions.some((field) => field.label === lacking)
  const setEntry = (box: HTMLLIElement | null) => {
    entry.current = box
    sorted.ref(box)
  }
  return (
    <li ref={setEntry} className={`li${isTile ? " tile" : ""}${sorted.isDragging ? " dragging" : ""}`} role="group" aria-label={label} data-open={open ? "" : undefined} style={sorted.style}>
      {!isTiled && (
        <button className="li-in" type="button" tabIndex={open ? 0 : -1} aria-label={`${Lists.plus(list)} vor ${label}`} onClick={() => controller.addItem(props.path, list, item.id)}>
          <span>
            {Lists.plus(list)}
            <span className="li-in-t"> davor</span>
          </span>
        </button>
      )}
      <div className="li-h">
        <Handle label={label} drags={sorted.drags} />
        {props.form === "open" ? (
          <span className="li-n li-name">{name ?? label}</span>
        ) : (
          <button
            className="li-n li-t"
            type="button"
            aria-expanded={open}
            onClick={() => setOpened(!open)}
            // A mouse drags a picture by the picture itself. A finger there scrolls, so it takes the handle.
            onPointerDown={(event) => isTile && event.pointerType === "mouse" && sorted.onPointerDown?.(event)}
          >
            {isTile && (file?.thumbnail == null ? <span className="tile-pic">Kein Foto</span> : <img className="tile-pic" data-type={file.type} src={file.thumbnail} alt="" loading="lazy" draggable={false} />)}
            <span className="li-name">{name ?? label}</span>
            {!open && incomplete && !isSaid && <span className="li-lacks">{lacking === undefined ? "unvollständig" : `${lacking} fehlt`}</span>}
            {!open && !isTile && !incomplete && <Missed list={list} at={pathOf} />}
          </button>
        )}
        {/* A group takes another entry without being opened first. */}
        {inner !== undefined && !open && (
          <button className="li-x" type="button" aria-label={`${Lists.plus(inner)} zu „${inner.label}“ in „${name ?? label}“`} onClick={() => controller.addItem(pathOf(inner.name), inner)}>
            {Lists.plus(inner)}
          </button>
        )}
        {open && <MoveTo list={list} path={props.path} titleOf={props.titleOf} onMove={props.onMove} />}
        {/* A folded list shows names alone: beside each of them the word frightened people who came to read. */}
        {open && (
          <button className="li-x" type="button" aria-label={`${label} entfernen`} onClick={props.onRemove}>
            Entfernen
          </button>
        )}
      </div>
      {isTile && captions.map((field) => <FieldEditor key={field.name} field={field} path={pathOf(field.name)} controller={controller} />)}
      {isTile && describes && file !== undefined && picture !== undefined && <Caption file={file} path={pathOf(picture.name)} controller={controller} />}
      {open && (
        <div className="li-fs">
          <Until missing={missing} />
          <FieldList fields={list.fields} at={pathOf} controller={controller} />
        </div>
      )}
    </li>
  )
}

/**
 * What an entry still needs before the page shows it, above its Fields. The line keeps its room once all is there, and
 * an entry that lacked nothing as it was opened gets none: the Field says what it needs.
 */
function Until({ missing }: { readonly missing: ReadonlyArray<string> }) {
  const [said, setSaid] = useState(missing)
  if (missing.length > 0 && said.length > 0 && missing.join() !== said.join()) setSaid(missing)
  if (said.length === 0) return null
  return (
    <p className={missing.length === 0 ? "hint li-until went" : "hint li-until"} aria-hidden={missing.length === 0}>
      Auf der Seite zu sehen, sobald {AND.format(said.map((label) => `„${label}“`))} ausgefüllt {said.length === 1 ? "ist" : "sind"}.
    </p>
  )
}

/** Says of a folded entry that it has no photo when nearly all the others have one. */
function Missed({ list, at }: { readonly list: Dump.ListField; readonly at: (name: string) => string }): ReactNode {
  const photo = list.fields.find((sub) => sub.type === "other" && sub.of === "image")
  const isMissed = useAtomValue(Editor.isMissedAtom(photo === undefined ? "" : at(photo.name)))
  return isMissed && <span className="li-lacks">ohne Foto</span>
}

/** Moves an entry into the same list of another entry around it, such as a person into another group. */
function MoveTo(props: { readonly list: Dump.ListField; readonly path: string; readonly titleOf: Names.TitleOf; readonly onMove: (to: Lists.Place) => void }) {
  const open = useAtomValue(Editor.openAtom)
  const id = useId()
  const button = useRef<HTMLButtonElement>(null)
  const [isOpen, setOpen] = useState(false)
  const places = open.kind === "editing" ? Editor.placesFor(open, props.path, props.titleOf).filter(({ path }) => path !== props.path) : []
  if (places.length === 0) return null
  return (
    <span
      className="li-to"
      onBlur={(event) => {
        if (!event.currentTarget.contains(event.relatedTarget)) setOpen(false)
      }}
    >
      <button className="li-x" type="button" ref={button} aria-haspopup="menu" aria-expanded={isOpen} aria-controls={id} onClick={() => setOpen(!isOpen)}>
        Verschieben
      </button>
      {isOpen && (
        <Menu
          id={id}
          label="Verschieben nach"
          onClose={() => {
            setOpen(false)
            button.current?.focus()
          }}
        >
          <p className="menu-h" aria-hidden="true">
            Verschieben nach
          </p>
          {places.map((place) => (
            <MenuItem key={place.path} onChoose={() => props.onMove(place)}>
              {place.name}
            </MenuItem>
          ))}
        </Menu>
      )}
    </span>
  )
}

/** What an item is called where it stands alone: its first text, else the title of its file, else its place. */
export function ItemName({ list, item, position }: { readonly list: Dump.ListField; readonly item: FieldPath.Item; readonly position: number }) {
  const picture = Dump.pictureOf(list)
  const file = useFile(picture === undefined ? null : item.fields[picture.name])
  return Names.ofItem(list, item, useTitles()) ?? file?.title ?? Lists.nth(list, position)
}
