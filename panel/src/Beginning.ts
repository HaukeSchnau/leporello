import type { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"
import { PageTree } from "./PageTree.ts"

// Where a new Page starts and what kind it is, from where the person was when they asked for one.

export interface Beginning {
  readonly template: string
  /** The folder it lies in, null for the top. */
  readonly under: string | null
}

/** The Templates the Site can still make a Page of, by name. */
const possibleIn = (dump: Dump.Shape, pages: ReadonlyArray<Api.PageSummary>) => Object.entries(dump.templates).filter(([name, entry]) => entry.once !== true || !pages.some((page) => page.template === name))

/** What the person chooses from: every kind but those of an Area, which have a button of their own, and the one they `start` with. */
export const templates = (dump: Dump.Shape, pages: ReadonlyArray<Api.PageSummary>, start: string | undefined): ReadonlyArray<readonly [string, Dump.Template]> =>
  possibleIn(dump, pages).filter(([name, entry]) => entry.area === undefined || name === start)

/** The folder a Page of `template` starts in when the person was at `at`: there, or in the first the Template allows. */
export const placeOf = (dump: Dump.Shape, pages: ReadonlyArray<Api.PageSummary>, template: string, at: string | null): string | null => {
  const places = PageTree.places(pages, dump.templates[template]?.under)
  return (places.find((place) => place.path === at) ?? places[0])?.path ?? null
}

/**
 * A new Page beside what the person was looking at, `at`: an entry on the list of its kind and beside another
 * entry, and otherwise a Page in the section, of the kind most Pages there are.
 */
export const beside = (dump: Dump.Shape, pages: ReadonlyArray<Api.PageSummary>, at: string | null): Beginning | undefined => {
  const possible = possibleIn(dump, pages)
  const first = (possible.find(([, entry]) => entry.area === undefined) ?? possible[0])?.[0]
  const here = pages.find((page) => page.path === at)
  if (first === undefined) return undefined
  const make = (template: string, under: string | null): Beginning => ({ template, under: placeOf(dump, pages, template, under) })
  if (at === null || at === "home") return make(first, null)
  const listed = possible.find(([, entry]) => entry.under?.includes(at) === true)
  if (listed !== undefined) return make(listed[0], at)
  const own = possible.find(([name]) => name === here?.template)
  if (own?.[1].under !== undefined) return make(own[0], PageTree.parent(at))
  const folder = PageTree.parent(at) === null || PageTree.below(pages, at).length > 0 ? at : PageTree.parent(at)
  const free = possible.filter(([, entry]) => entry.under === undefined && entry.area === undefined).map(([name]) => name)
  const near = pages.filter((page) => PageTree.parent(page.path) === folder && free.includes(page.template)).map((page) => page.template)
  const most = free.toSorted((a, b) => near.filter((name) => name === b).length - near.filter((name) => name === a).length)[0]
  return make(near.length > 0 ? (most ?? first) : own !== undefined && free.includes(own[0]) ? own[0] : (free[0] ?? first), folder)
}

/** `start` moved to `place`: of the kind most Pages there are, unless those are the entries of an Area or have a folder of their own. */
export const moved = (dump: Dump.Shape, pages: ReadonlyArray<Api.PageSummary>, start: Beginning | undefined, place: string | null): Beginning | undefined => {
  const there = beside(dump, pages, place)
  const kind = there === undefined ? undefined : dump.templates[there.template]
  return start === undefined || (there !== undefined && kind?.area === undefined && kind?.under === undefined) ? there : { template: start.template, under: placeOf(dump, pages, start.template, place) }
}

/**
 * Where the cursor goes on a new Page: what it can't be without, such as the day of an event, then the stack that starts
 * with a Section, or else the first Field after the title. Other Sections are chosen, not typed, and on a phone from a
 * list over the page.
 */
export const firstField = (template: Dump.Template | undefined): string | undefined => {
  const all = template?.fields.filter((field) => field.name !== "title" && field.setting !== true && field.name !== template.menuField?.field) ?? []
  const fields = all.filter((field) => field.type !== "sections")
  const stack = all.find((field) => field.type === "sections" && field.startsWith !== undefined)
  return (stack === undefined ? fields[0] : (fields.find((field) => field.required === true && field.default === undefined) ?? stack))?.name
}

export * as Beginning from "./Beginning.ts"
