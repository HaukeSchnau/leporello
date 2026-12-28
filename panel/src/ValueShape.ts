import * as Predicate from "effect/Predicate"

// A custom Field type's value shape: the JSON Schema subset that src/Schema/ValueShape.php reads,
// which the build refuses to widen. The Formular builds its form from it and checks a value against
// it as the server does, in German and at the path of each part.

interface About {
  readonly title?: string
  readonly description?: string
}

export interface StringNode extends About {
  readonly type: "string"
  readonly minLength?: number
  readonly maxLength?: number
  readonly pattern?: string
  readonly enum?: ReadonlyArray<string>
}

export interface NumberNode extends About {
  readonly type: "number" | "integer"
  readonly minimum?: number
  readonly maximum?: number
}

export interface BooleanNode extends About {
  readonly type: "boolean"
}

export interface ObjectNode extends About {
  readonly type: "object"
  readonly properties?: Readonly<Record<string, Node>>
  readonly required?: ReadonlyArray<string>
  readonly additionalProperties?: boolean
}

export interface ArrayNode extends About {
  readonly type: "array"
  readonly items: Node
  readonly minItems?: number
  readonly maxItems?: number
}

export type Node = StringNode | NumberNode | BooleanNode | ObjectNode | ArrayNode

/** Where a part sits in a value: property names and item positions. */
export type Path = ReadonlyArray<string | number>

export interface Problem {
  readonly path: Path
  readonly message: string
}

const KEYWORDS: Readonly<Record<Node["type"], ReadonlyArray<string>>> = {
  string: ["minLength", "maxLength", "pattern", "enum"],
  number: ["minimum", "maximum"],
  integer: ["minimum", "maximum"],
  boolean: [],
  object: ["properties", "required", "additionalProperties"],
  array: ["items", "minItems", "maxItems"],
}

const isType = (type: unknown): type is Node["type"] => Predicate.isString(type) && Object.hasOwn(KEYWORDS, type)
const isCount = (value: unknown) => Number.isInteger(value) && (value as number) >= 0
const isStrings = (value: unknown) => Array.isArray(value) && value.every(Predicate.isString)

/** A shape from the dump, or why the panel cannot read it: a keyword the server never sends today. */
export const parse = (shape: unknown, at = ""): { readonly node: Node } | { readonly refused: string } => {
  const where = at === "" ? "" : ` bei ${at}`
  if (!Predicate.isObject(shape) || !isType(shape.type)) return { refused: `Ein Teil${where} hat keinen bekannten type.` }
  const known = ["type", "title", "description", ...KEYWORDS[shape.type]]
  const unknown = Object.keys(shape).find((keyword) => !known.includes(keyword))
  if (unknown !== undefined) return { refused: `Das Schlüsselwort ${unknown}${where} kennt das Formular nicht.` }
  const wrong = Object.entries(shape).find(([keyword, value]) => {
    switch (keyword) {
      case "title":
      case "description":
      case "pattern":
        return !Predicate.isString(value)
      case "minLength":
      case "maxLength":
      case "minItems":
      case "maxItems":
        return !isCount(value)
      case "minimum":
      case "maximum":
        return !Number.isFinite(value)
      case "enum":
      case "required":
        return !isStrings(value)
      case "additionalProperties":
        return !Predicate.isBoolean(value)
      case "properties":
        return !Predicate.isObject(value)
      default:
        return false
    }
  })
  if (wrong !== undefined) return { refused: `Das Schlüsselwort ${wrong[0]}${where} hat einen Wert, den das Formular nicht liest.` }
  if (shape.type === "object" && Predicate.isObject(shape.properties)) {
    const properties: Record<string, Node> = {}
    for (const [name, property] of Object.entries(shape.properties)) {
      const parsed = parse(property, at === "" ? name : `${at}.${name}`)
      if ("refused" in parsed) return parsed
      properties[name] = parsed.node
    }
    return { node: { ...shape, properties } as ObjectNode }
  }
  if (shape.type === "array") {
    const items = parse(shape.items, at === "" ? "items" : `${at}.items`)
    return "refused" in items ? items : { node: { ...shape, items: items.node } as ArrayNode }
  }
  return { node: shape as unknown as Node }
}

/**
 * Why the generated form cannot edit values of this shape, or undefined when it can. An object
 * without properties says nothing about what goes in it, so only a Site's own editor can edit one.
 */
export const formRefusal = (node: Node): string | undefined => {
  switch (node.type) {
    case "object":
      return node.properties === undefined || Object.keys(node.properties).length === 0
        ? "Ein Teil ist ein Objekt ohne properties."
        : Object.values(node.properties).map(formRefusal).find(Predicate.isNotUndefined)
    case "array":
      return formRefusal(node.items)
    default:
      return undefined
  }
}

// `^\d{4}-\d{2}-\d{2}$` and its spellings: a day, which the form asks for with a date input.
const DAY_PATTERNS = new Set(["^\\d{4}-\\d{2}-\\d{2}$", "^[0-9]{4}-[0-9]{2}-[0-9]{2}$"])

/** Whether a string's pattern asks for a day as YYYY-MM-DD. */
export const isDay = (node: StringNode) => node.pattern !== undefined && DAY_PATTERNS.has(node.pattern)

const regex = (pattern: string) => {
  try {
    return new RegExp(pattern, "u")
  } catch {
    // The server compiled it as PCRE; a pattern JavaScript reads otherwise is left to the server.
    return undefined
  }
}

const decimal = (value: number) => String(value).replace(".", ",")
const plural = (count: number, one: string, many: string) => `${count} ${count === 1 ? one : many}`

/** The problems with a part, before its properties or items are looked at. */
const ownProblems = (node: Node, value: unknown): ReadonlyArray<string> | "inside" => {
  if (value === null) return ["Bitte füll das aus."]
  switch (node.type) {
    case "string": {
      if (!Predicate.isString(value)) return ["Bitte gib einen Text ein."]
      const length = [...value].length
      const problems: Array<string> = []
      if (node.minLength !== undefined && length < node.minLength) problems.push(`Mindestens ${node.minLength} Zeichen, jetzt ${length}.`)
      if (node.maxLength !== undefined && length > node.maxLength) problems.push(`Höchstens ${node.maxLength} Zeichen, jetzt ${length}.`)
      if (node.pattern !== undefined && regex(node.pattern)?.test(value) === false) {
        problems.push(isDay(node) ? "Bitte schreib das Datum mit Jahr, zum Beispiel 11.02.2027." : "Das hat nicht die verlangte Form.")
      }
      if (node.enum !== undefined && !node.enum.includes(value)) problems.push("Bitte wähl eine der Möglichkeiten.")
      return problems
    }
    case "number":
    case "integer": {
      if (!Number.isFinite(value)) return [node.type === "integer" ? "Bitte gib eine ganze Zahl ein." : "Bitte gib eine Zahl ein."]
      const number = value as number
      if (node.type === "integer" && !Number.isInteger(number)) return ["Bitte gib eine ganze Zahl ein."]
      const problems: Array<string> = []
      if (node.minimum !== undefined && number < node.minimum) problems.push(`Mindestens ${decimal(node.minimum)}.`)
      if (node.maximum !== undefined && number > node.maximum) problems.push(`Höchstens ${decimal(node.maximum)}.`)
      return problems
    }
    case "boolean":
      return Predicate.isBoolean(value) ? [] : ["Bitte wähl an oder aus."]
    case "object":
      return Predicate.isObject(value) ? "inside" : ["Das passt nicht zu diesem Feld."]
    case "array": {
      if (!Array.isArray(value)) return ["Das ist keine Liste."]
      const problems: Array<string> = []
      if (node.minItems !== undefined && value.length < node.minItems) problems.push(`Mindestens ${plural(node.minItems, "Eintrag", "Einträge")}.`)
      if (node.maxItems !== undefined && value.length > node.maxItems) problems.push(`Höchstens ${plural(node.maxItems, "Eintrag", "Einträge")}.`)
      return problems.length > 0 ? problems : "inside"
    }
  }
}

const problemsAt = (node: Node, value: unknown, path: Path): ReadonlyArray<Problem> => {
  const own = ownProblems(node, value)
  if (own !== "inside") return own.map((message) => ({ path, message }))
  if (node.type === "array" && Array.isArray(value)) return value.flatMap((item, index) => problemsAt(node.items, item, [...path, index]))
  if (node.type !== "object" || !Predicate.isObject(value)) return []
  const properties = node.properties ?? {}
  return [
    ...(node.required ?? []).filter((name) => !Object.hasOwn(value, name)).map((name) => ({ path: [...path, name], message: "Bitte füll das aus." })),
    ...Object.entries(value).flatMap(([name, part]) => {
      const property = properties[name]
      if (property !== undefined) return problemsAt(property, part, [...path, name])
      return node.additionalProperties === false ? [{ path, message: `${name} gehört nicht zu diesem Wert.` }] : []
    }),
  ]
}

/** What is wrong with a value that is not null, each at its part's path; the empty path is the whole value. */
export const problems = (node: Node, value: unknown): ReadonlyArray<Problem> =>
  value === "" || (Array.isArray(value) && value.length === 0) ? [{ path: [], message: "Ein leerer Wert wird als null gespeichert." }] : problemsAt(node, value, [])

/** A path as the server writes it before a problem: `von`, `tage[0].tag`. */
export const at = (path: Path) => path.reduce<string>((text, key) => (Predicate.isNumber(key) ? `${text}[${key}]` : text === "" ? key : `${text}.${key}`), "")

/** The part of the shape at `path`, or undefined when the shape has no such part. */
export const nodeAt = (node: Node, path: Path): Node | undefined => {
  const [key, ...rest] = path
  if (key === undefined) return node
  if (Predicate.isNumber(key)) return node.type === "array" ? nodeAt(node.items, rest) : undefined
  const property = node.type === "object" ? node.properties?.[key] : undefined
  return property === undefined ? undefined : nodeAt(property, rest)
}

const PATH = /^(?:[^.[\]]+|\[\d+\])(?:\.[^.[\]]+|\[\d+\])*$/

const pathOf = (text: string): Path | undefined =>
  PATH.test(text) ? [...text.matchAll(/\[(\d+)\]|([^.[\]]+)/g)].map((match) => (match[1] !== undefined ? Number(match[1]) : (match[2] ?? ""))) : undefined

/**
 * Where a message from the server belongs. The server writes a shape problem as `<path>: <problem>`,
 * and a Site's own validation may do the same, as the starter's `von: … is not a day of the calendar`.
 * A message whose start names no part of the shape belongs to the whole value.
 */
export const locate = (node: Node, message: string): Problem | undefined => {
  for (let colon = message.indexOf(": "); colon > 0; colon = message.indexOf(": ", colon + 1)) {
    const path = pathOf(message.slice(0, colon))
    if (path !== undefined && nodeAt(node, path) !== undefined) return { path, message: message.slice(colon + 2) }
  }
  return undefined
}

/** A part's label: its title, else its property name, else its position. */
export const label = (node: Node, key: string | number) => node.title ?? (Predicate.isNumber(key) ? `Eintrag ${key + 1}` : key)

/** The labels of the parts along `path`, as a problem under a Site's own editor names them. */
export const labels = (node: Node, path: Path): string =>
  path
    .map((key, index) => {
      const part = nodeAt(node, path.slice(0, index + 1))
      return part === undefined ? String(key) : label(part, key)
    })
    .join(", ")

export const isEmpty = (value: unknown) =>
  value === null || value === undefined || value === "" || (Array.isArray(value) && value.length === 0) || (Predicate.isObject(value) && Object.keys(value).length === 0)

/**
 * The value with the part at `path` set to `next`. An emptied property leaves its object, and a whole
 * value left empty is null, as the server stores every empty value. An item stays in its list until
 * it is removed, so a list keeps its positions.
 */
export const write = (value: unknown, path: Path, next: unknown): unknown => {
  const put = (current: unknown, [key, ...rest]: Path): unknown => {
    if (key === undefined) return next
    if (Predicate.isNumber(key)) {
      const items = Array.isArray(current) ? [...current] : []
      items[key] = put(items[key] ?? null, rest)
      return items
    }
    const object: Record<string, unknown> = Predicate.isObject(current) ? { ...current } : {}
    const part = put(object[key] ?? null, rest)
    if (isEmpty(part)) delete object[key]
    else object[key] = part
    return object
  }
  const written = put(value, path)
  return isEmpty(written) ? null : written
}

/** The value the form starts a new list item with. */
export const empty = (node: Node): unknown => {
  switch (node.type) {
    case "object":
      return {}
    case "boolean":
      return false
    default:
      return null
  }
}

/** The part of a value at `path`, or null where it has none. */
export const read = (value: unknown, path: Path): unknown =>
  path.reduce<unknown>((part, key) => {
    if (Predicate.isNumber(key)) return Array.isArray(part) ? (part[key] ?? null) : null
    return Predicate.isObject(part) ? (part[key] ?? null) : null
  }, value)

export * as ValueShape from "./ValueShape.ts"
