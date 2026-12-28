import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { useContext, useEffect, useMemo, useRef, useState } from "react"
import { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { FileWindow } from "./FileWindow.tsx"
import { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"
import { Link } from "./Link.ts"
import { toggled } from "./Loeschen.tsx"
import { Thumb } from "./Player.tsx"

/** Files for a list whose entries hold one each: several from the device, or several the library has, in the order picked. */
export function AddFiles(props: { readonly list: Dump.ListField; readonly field: Dump.Field; readonly path: string; readonly controller: Editor.Controller }) {
  const { list, field, path, controller } = props
  const registry = useContext(RegistryContext)
  const pick = useRef<HTMLButtonElement>(null)
  const library = useAtomValue(Library.libraryAtom)
  const [picking, setPicking] = useState(false)
  const [picked, setPicked] = useState<ReadonlySet<string>>(new Set())
  const kinds = useMemo(() => Dump.picks(field) ?? [], [field])
  const files = useMemo(() => (library.kind === "loaded" ? library.files.filter((file) => kinds.includes(Kind.of(file.type))) : []), [library, kinds])
  useEffect(() => {
    if (picking) Library.load(registry)
  }, [registry, picking])
  const photos = kinds.length === 1 && kinds[0] === "image"
  const [one, many] = photos ? ["Foto", "Fotos"] : ["Datei", "Dateien"]
  const close = () => {
    setPicked(new Set())
    setPicking(false)
  }
  const insert = () => {
    const empty = [...picked].map((file) => {
      const item = FieldPath.newItem(list)
      return { ...item, fields: { ...item.fields, [field.name]: file } }
    })
    controller.changeItems(path, (now) => [...now, ...empty])
    const [first] = empty
    if (first !== undefined) registry.set(Editor.addedAtom, FieldPath.item(path, first.id))
    close()
  }
  return (
    <>
      <label className="btn-sm img-up">
        <input
          type="file"
          multiple
          accept={kinds.map((kind) => Kind.ACCEPT[kind]).join(",")}
          onChange={(event) => {
            const chosen = [...(event.currentTarget.files ?? [])]
            event.currentTarget.value = ""
            controller.addFiles(path, list, field.name, kinds, chosen)
          }}
        />
        {many} hinzufügen
      </label>
      <button ref={pick} className="btn-sm" type="button" aria-haspopup="dialog" onClick={() => setPicking(true)}>
        {photos ? "Aus den Fotos wählen" : "Aus den Dokumenten wählen"}
      </button>
      {picking && (
        <FileWindow
          photos={photos}
          files={files}
          onClose={() => {
            close()
            requestAnimationFrame(() => pick.current?.focus({ preventScroll: true }))
          }}
          action={
            <button className="btn-pri" type="button" disabled={picked.size === 0} onClick={insert}>
              {picked.size === 0 ? `${many} einfügen` : picked.size === 1 ? `1 ${one} einfügen` : `${picked.size} ${many} einfügen`}
            </button>
          }
        >
          {(shown) => (
            <div className={photos ? "img-lib" : "img-lib img-rows"} role="group" aria-label={photos ? "Fotos" : "Dokumente"}>
              {shown.map((file) => (
                <label className="img-pick" key={file.id}>
                  <input type="checkbox" checked={picked.has(file.id)} onChange={(event) => setPicked(toggled(picked, file.id, event.currentTarget.checked))} />
                  <Thumb type={file.type} src={file.thumbnail} />
                  <span>{Link.fileName(file)}</span>
                </label>
              ))}
            </div>
          )}
        </FileWindow>
      )}
    </>
  )
}
