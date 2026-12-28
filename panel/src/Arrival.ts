import * as Option from "effect/Option"
import * as Schema from "effect/Schema"

// Where someone was on the website when they pressed "Seite bearbeiten": the words in the middle of their screen, which
// the button leaves in this browser's storage (src/Http/EditButton.php). The panel opens the Page at the same words.

const KEY = "leporello.arrival"
/** After this long the person has come some other way. */
const FRESH = 60_000

const Arrival = Schema.fromJsonString(
  Schema.Struct({
    page: Schema.String,
    /** When, in milliseconds. */
    at: Schema.Number,
    /** Texts of the page, the one nearest the middle first, each with how many of the same words come before it and how far down the window it stood. */
    places: Schema.Array(Schema.Struct({ words: Schema.String, nth: Schema.Number, top: Schema.Number })),
  }),
)

/** Takes what the button left for a Page, once. */
const take = (page: string): (typeof Arrival.Type)["places"] => {
  try {
    const arrival = Option.getOrUndefined(Schema.decodeUnknownOption(Arrival)(localStorage.getItem(KEY)))
    if (arrival?.page !== page) return []
    localStorage.removeItem(KEY)
    return Date.now() - arrival.at < FRESH ? arrival.places : []
  } catch {
    return []
  }
}

/** The element of the page beside the form that shows what the person looked at, and how far down the window it stood. */
export const at = (page: string, shown: Document): { readonly element: Element; readonly top: number } | undefined => {
  const places = take(page)
  if (places.length === 0) return undefined
  const texts = new Map<string, Array<Element>>()
  const walk = shown.createTreeWalker(shown.body, NodeFilter.SHOW_TEXT)
  while (walk.nextNode()) {
    const words = (walk.currentNode.nodeValue ?? "").replace(/\s+/g, " ").trim()
    const element = walk.currentNode.parentElement
    if (words !== "" && element !== null && element.closest("script, style, noscript, template") === null) texts.set(words, [...(texts.get(words) ?? []), element])
  }
  for (const { words, nth, top } of places) {
    const element = texts.get(words)?.[nth]
    if (element !== undefined && element.getBoundingClientRect().height > 0) return { element, top }
  }
  return undefined
}

/** Calls `run` when the button is pressed for a Page the panel has open already, which changes no address. */
export const onAgain = (run: () => void) => {
  const hear = (event: StorageEvent) => {
    if (event.key === KEY && event.newValue !== null) run()
  }
  window.addEventListener("storage", hear)
  return () => window.removeEventListener("storage", hear)
}

export * as Arrival from "./Arrival.ts"
