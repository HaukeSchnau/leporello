import * as Atom from "effect/reactivity/Atom"
import type { Api } from "./Api.ts"
import type { Areas } from "./Areas.ts"
import { PageTree } from "./PageTree.ts"

// Where among the Pages the person is, so that a new one starts there: the section they opened last in the list, or
// the one of the Page they looked at last. A reload forgets it.

/** The path of the section, null for the top level. */
export const placeAtom = Atom.make<string | null>(null).pipe(Atom.keepAlive)

/** The section a Page lies in: itself when others lie below it. Undefined for the entry of an Area, which has its own way to a new one. */
export const of = (pages: ReadonlyArray<Api.PageSummary>, areas: ReadonlyArray<Areas.Area>, page: Api.PageSummary): string | null | undefined =>
  areas.some((area) => area.name === page.template) ? undefined : PageTree.below(pages, page.path).length > 0 ? page.path : PageTree.parent(page.path)

export * as Here from "./Here.ts"
