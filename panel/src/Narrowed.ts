import { RegistryContext } from "@effect/atom-react"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import { useContext, useEffect, useLayoutEffect } from "react"
import { viewsAtom } from "./Bereich.tsx"
import { viewAtom as documentsAtom } from "./Dokumente.tsx"
import { viewAtom as photosAtom } from "./Fotos.tsx"
import { Route } from "./Route.ts"
import { START } from "./Shelf.tsx"

const isList = (route: Route.Route) => route.kind === "area" || route.kind === "library"

/** Shows every list whole again. */
export const forget = (registry: AtomRegistry.AtomRegistry) => {
  registry.set(viewsAtom, {})
  registry.set(documentsAtom, START)
  registry.set(photosAtom, START)
}

/**
 * A list stays narrowed and searched while the person opens its entries and comes back, by the bar or the browser.
 * Whoever presses its name anywhere else, or was somewhere else meanwhile, looks for something new: the list is whole
 * again. A search from yesterday hid what somebody had just written.
 */
export const useNarrowed = (route: Route.Route) => {
  const registry = useContext(RegistryContext)
  useEffect(() => {
    const press = (event: MouseEvent) => {
      const link = event.target instanceof Element ? event.target.closest<HTMLAnchorElement>('a[href^="#/"]:not(.bar-back)') : null
      if (link !== null && isList(Route.parse(link.hash))) forget(registry)
    }
    window.addEventListener("click", press, true)
    return () => window.removeEventListener("click", press, true)
  }, [registry])
  useLayoutEffect(() => {
    if (route.kind === "page" || route.kind === "media" || isList(route)) return
    forget(registry)
  }, [registry, route])
}

export * as Narrowed from "./Narrowed.ts"
