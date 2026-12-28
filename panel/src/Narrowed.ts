import { RegistryContext } from "@effect/atom-react"
import { useContext, useLayoutEffect } from "react"
import { viewsAtom } from "./Bereich.tsx"
import { viewAtom as documentsAtom } from "./Dokumente.tsx"
import { viewAtom as photosAtom } from "./Fotos.tsx"
import type { Route } from "./Route.ts"
import { START } from "./Shelf.tsx"

/**
 * A list stays narrowed and searched while the person opens its entries and comes back. Whoever was somewhere else
 * meanwhile looks for something new, so it starts whole again.
 */
export const useNarrowed = (route: Route.Route) => {
  const registry = useContext(RegistryContext)
  useLayoutEffect(() => {
    if (route.kind === "page" || route.kind === "media") return
    registry.update(viewsAtom, (views) => {
      const own = route.kind === "area" ? views[route.name] : undefined
      return route.kind === "area" && own !== undefined ? { [route.name]: own } : {}
    })
    if (route.kind !== "library" || route.only !== "pdf") registry.set(documentsAtom, START)
    if (route.kind !== "library" || route.only === "pdf") registry.set(photosAtom, START)
  }, [registry, route])
}

export * as Narrowed from "./Narrowed.ts"
