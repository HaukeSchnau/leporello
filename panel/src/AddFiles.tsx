import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { useContext, useEffect, useId, useMemo, useState } from "react"
import { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"
import { Link } from "./Link.ts"
import { toggled } from "./Loeschen.tsx"
import { Thumb } from "./Player.tsx"
import { Shelf, START } from "./Shelf.tsx"

/** Files for a list whose entries hold one each: several from the device, or several the library has, in the order picked. */
export function AddFiles(props: { readonly list: Dump.ListField; readonly field: Dump.Field; readonly path: string; readonly controller: Editor.Controller }) {
  const { list, field, path, controller } = props
  const registry = useContext(RegistryContext)
  const id = useId()
  const library = useAtomValue(Library.libraryAtom)
  const [picking, setPicking] = useState(false)
  const [view, setView] = useState(START)
  const [picked, setPicked] = useState<ReadonlySet<string>>(new Set())
  const kinds = useMemo(() => Dump.picks(field) ?? [], [field])
  const files = useMemo(() => (library.kind === "loaded" ? library.files.filter((file) => kinds.includes(Kind.of(file.type))) : []), [library, kinds])
  useEffect(() => {
    if (picking) Library.load(registry)
  }, [registry, picking])
  const photos = kinds.length === 1 && kinds[0] === "image"
  const [one, many] = photos ? ["Foto", "Fotos"] : ["Datei", "Dateien"]
  const insert = () => {
    const empty = [...picked].map((file) => {
      const item = FieldPath.newItem(list)
      return { ...item, fields: { ...item.fields, [field.name]: file } }
    })
    controller.changeItems(path, (now) => [...now, ...empty])
    const [first] = empty
    if (first !== undefined) registry.set(Editor.addedAtom, FieldPath.item(path, first.id))
    setPicked(new Set())
    setPicking(false)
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
      <button className="btn-sm" type="button" aria-expanded={picking} aria-controls={`${id}-shelf`} onClick={() => setPicking(!picking)}>
        {photos ? "Aus den Fotos wählen" : "Aus den Dokumenten wählen"}
      </button>
      {picking && (
        <div className="img-shelf af" id={`${id}-shelf`} role="group" aria-label={photos ? "Fotos" : "Dokumente"}>
          <Shelf files={files} view={view} onView={setView} startsWithSearch search={`${one} suchen`}>
            {(shown) => (
              <div className={photos ? "img-lib" : "img-lib img-rows"}>
                {shown.map((file) => (
                  <label className="img-pick" key={file.id}>
                    <input type="checkbox" checked={picked.has(file.id)} onChange={(event) => setPicked(toggled(picked, file.id, event.currentTarget.checked))} />
                    <Thumb type={file.type} src={file.thumbnail} />
                    <span>{Link.fileName(file)}</span>
                  </label>
                ))}
              </div>
            )}
          </Shelf>
          <button className="btn-pri" type="button" disabled={picked.size === 0} onClick={insert}>
            {picked.size === 0 ? `${many} einfügen` : picked.size === 1 ? `1 ${one} einfügen` : `${picked.size} ${many} einfügen`}
          </button>
        </div>
      )}
    </>
  )
}
