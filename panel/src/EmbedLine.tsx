import { RegistryContext, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { useContext, useEffect } from "react"
import type { Dump } from "./Dump.ts"
import { FieldPath } from "./FieldPath.ts"
import { Library } from "./Library.ts"
import { Link } from "./Link.ts"
import { Panel } from "./Panel.ts"

const isFile = (value: unknown): value is string => Predicate.isString(value) && Link.isHref(value) && Link.kindOf(value) === "file"

/** What an Embed in a text holds, in a line: its photo, small, and its first words or the name of what it leads to. */
export function EmbedLine({ embed, values }: { readonly embed: Dump.Embed | undefined; readonly values: Readonly<Record<string, unknown>> }) {
  const registry = useContext(RegistryContext)
  const library = useAtomValue(Library.libraryAtom)
  const auth = useAtomValue(Panel.authAtom)
  const fields = embed?.fields ?? []
  const inLists = fields.flatMap((field) => (field.type === "list" ? FieldPath.items(values[field.name]).flatMap((item) => Object.values(item.fields)) : []))
  const names = [...new Set([...fields.map((field) => values[field.name]), ...inLists].filter(isFile))]
  const needs = names.length > 0
  useEffect(() => {
    if (needs) Library.load(registry)
  }, [registry, needs])
  const files = library.kind === "loaded" ? names.flatMap((name) => library.files.find(({ id }) => id === Link.reference(name)) ?? []) : []
  const pictures = files.flatMap((file) => (file.thumbnail === null ? [] : [{ id: file.id, src: file.thumbnail }]))
  const words = fields.filter((field) => field.type === "text").map((field) => values[field.name]).find((value): value is string => Predicate.isString(value) && value !== "")
  const linked = fields.flatMap((field) => (field.type === "link" && Predicate.isString(values[field.name]) ? [String(values[field.name])] : []))[0]
  const page = linked === undefined || auth.kind !== "in" ? undefined : auth.pages.find(({ id }) => id === Link.reference(linked))
  const [first] = files
  return (
    <>
      {pictures.slice(0, 4).map(({ id, src }) => (
        <img className="embed-pic" key={id} src={src} alt="" />
      ))}
      <span className="embed-s">
        {words ?? (first !== undefined && files.length === 1 ? Link.fileName(first) : (page?.title ?? (linked !== undefined && Link.reference(linked) === null ? Link.textOf(linked) : files.length > 1 ? `${files.length} Fotos` : "")))}
      </span>
    </>
  )
}
