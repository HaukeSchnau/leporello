import { useAtomValue } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as AsyncResult from "effect/reactivity/AsyncResult"
import * as Atom from "effect/reactivity/Atom"
import { type ReactNode, useState } from "react"
import type { Api } from "./Api.ts"

// The Site's name and mark at the top of the panel, taken from what its own home page tells browsers: the
// icon of its tab, and the name it is shared under. So no Site has to give either to the panel again.

interface Told {
  readonly name: string | null
  readonly title: string | null
  readonly icon: string | null
}
const NOTHING: Told = { name: null, title: null, icon: null }

const read = async (): Promise<Told> => {
  try {
    const response = await fetch("/", { credentials: "omit" })
    if (!response.ok) return NOTHING
    const page = new DOMParser().parseFromString(await response.text(), "text/html")
    const href = page.querySelector('link[rel~="icon"]')?.getAttribute("href") ?? null
    const icon = href === null ? null : new URL(href, window.location.origin)
    return {
      name: page.querySelector('meta[property="og:site_name"]')?.getAttribute("content")?.trim() || null,
      title: page.title.trim() || null,
      // The panel's policy shows no image of another host.
      icon: icon?.origin === window.location.origin ? icon.pathname + icon.search : null,
    }
  } catch {
    return NOTHING
  }
}

/** The Site's name as the server put it into the tab. */
export const SERVED = document.title

const toldAtom = Atom.make(Effect.promise(read)).pipe(Atom.keepAlive)

const useTold = (): Told => {
  const told = useAtomValue(toldAtom)
  return AsyncResult.isSuccess(told) ? told.value : NOTHING
}

/** What the Site is called: as it is shared, or by its home Page's title without what follows the name there. Before a login only the home page itself tells that title. */
export const useSiteName = (pages: ReadonlyArray<Api.PageSummary>): string => {
  const told = useTold()
  return told.name ?? (pages.find((page) => page.path === "home")?.title ?? told.title)?.split(/\s+[–—|·-]\s+/)[0] ?? SERVED
}

export function Brand({ name }: { readonly name: string }): ReactNode {
  const { icon } = useTold()
  const [broken, setBroken] = useState(false)
  return (
    <a className="brand" href="#/">
      <span className="brand-mk" aria-hidden="true">
        {icon !== null && !broken ? <img src={icon} alt="" onError={() => setBroken(true)} /> : name.slice(0, 1).toUpperCase()}
      </span>
      <span className="brand-n">{name}</span>
    </a>
  )
}
