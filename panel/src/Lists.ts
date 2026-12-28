import { Dump } from "./Dump.ts"
import { FieldPath } from "./FieldPath.ts"
import { Names } from "./Names.ts"

// What the panel makes of a list from its Fields alone, so no Site has to say how its lists are edited.

/** The Field of a list whose entries are one line of text each. */
export const lineOf = (list: Dump.ListField): Dump.TextField | undefined => {
  const [only, ...others] = list.fields
  return only?.type === "text" && only.multiline !== true && others.length === 0 ? only : undefined
}

/**
 * How a list is edited: `lines` like a list in a letter, `tiles` as pictures with their words below, `folded` as a line
 * for each entry that opens, and `open` with every Field in sight.
 */
export type Form = "lines" | "tiles" | "folded" | "open"

export const formOf = (list: Dump.ListField): Form =>
  lineOf(list) !== undefined ? "lines" : Dump.pictureOf(list) !== undefined ? "tiles" : list.fields.length > 2 || list.fields.some((sub) => sub.type === "richtext" || sub.type === "list") ? "folded" : "open"

/** The file an entry is about, which it starts with: one it can't be without, or all it has. */
export const fileOf = (list: Dump.ListField): Dump.Field | undefined => list.fields.find((sub) => Dump.picks(sub) !== undefined && (sub.required === true || list.fields.length === 1))

/** The texts a picture's entry must have, written below the picture itself. */
export const captionsOf = (list: Dump.ListField): ReadonlyArray<Dump.Field> => list.fields.filter((sub) => sub.type === "text" && sub.required === true)

/** What one entry is: the Schema's word, for a list of lines what each line is, else nothing. */
const nounOf = (list: Dump.ListField): string | undefined => list.entry ?? lineOf(list)?.label

/** What an entry is called by its place, while nothing in it names it: "Person 3". */
export const nth = (list: Dump.ListField, position: number): string => `${nounOf(list) ?? "Eintrag"} ${position}`

/** What the button that adds an entry says. */
export const adding = (list: Dump.ListField): string => {
  const noun = nounOf(list)
  return noun === undefined ? `Zu „${list.label}“ hinzufügen` : `${noun} hinzufügen`
}

/** The same where there is little room. */
export const plus = (list: Dump.ListField): string => `+ ${nounOf(list) ?? "Eintrag"}`

/** An entry in a sentence: what it is and what it is called. */
export const called = (list: Dump.ListField, name: string | undefined, position: number): string =>
  name === undefined ? nth(list, position) : nounOf(list) === undefined ? `„${name}“` : `${nounOf(list)} „${name}“`

/** The labels of the Fields of its own that an entry still lacks. */
export const missing = (list: Dump.ListField, item: FieldPath.Item): ReadonlyArray<string> =>
  Dump.shown(list.fields, item.fields)
    .filter((field) => field.required === true && (item.fields[field.name] ?? null) === null)
    .map((field) => field.label)

export interface Place {
  readonly path: string
  readonly name: string
}

/**
 * The lists an entry of the one at `path` may move to: those of the same Field in the entries around it, such as the
 * people of every group, that one included. `outer` is the outermost list with its value.
 */
export const places = (outer: Dump.ListField, value: unknown, at: string, path: string, titleOf: Names.TitleOf): ReadonlyArray<Place> => {
  // `gruppen/it_…/personen` goes through the entries of `gruppen` into their `personen`.
  const inner = path.slice(at.length + 1).split("/").filter((_, index) => index % 2 === 1)
  const walk = (list: Dump.ListField, held: unknown, here: string, rest: ReadonlyArray<string>, names: ReadonlyArray<string>): ReadonlyArray<Place> => {
    const [name, ...deeper] = rest
    if (name === undefined) return [{ path: here, name: names.join(" › ") }]
    const next = list.fields.find((field): field is Dump.ListField => field.type === "list" && field.name === name)
    if (next === undefined) return []
    return FieldPath.items(held).flatMap((item, index) => {
      const own = Names.ofItem(list, item, titleOf)
      // A group without a name goes by the one around it.
      return walk(next, item.fields[name], FieldPath.join(here, item.id, name), deeper, own === undefined && names.length > 0 ? names : [...names, own ?? nth(list, index + 1)])
    })
  }
  return inner.length === 0 ? [] : walk(outer, value, at, inner, [])
}

export * as Lists from "./Lists.ts"
