import { useMemo, useSyncExternalStore } from "react"

// The panel routes by the URL's hash, so a reload reopens the same screen and the Site serves one
// index.html. A password link's token sits in the hash too, which the browser never sends to the server.

export type Route =
  | { readonly kind: "home" }
  | { readonly kind: "page"; readonly id: string }
  | { readonly kind: "new" }
  | { readonly kind: "accounts" }
  | { readonly kind: "welcome"; readonly token: string }

const page = /^#\/seiten\/(pg_[0-9A-HJKMNP-TV-Z]{26})$/
const welcome = /^#\/willkommen\/([A-Za-z0-9_-]{43})$/

export const parse = (hash: string): Route => {
  const id = page.exec(hash)?.[1]
  if (id !== undefined) return { kind: "page", id }
  const token = welcome.exec(hash)?.[1]
  if (token !== undefined) return { kind: "welcome", token }
  return hash === "#/konten" ? { kind: "accounts" } : hash === "#/seiten/neu" ? { kind: "new" } : { kind: "home" }
}

/** The link an admin hands a person, built from the panel's own address. */
export const welcomeUrl = (token: string) => `${window.location.origin}/panel/#/willkommen/${token}`

const subscribe = (onChange: () => void) => {
  window.addEventListener("hashchange", onChange)
  return () => window.removeEventListener("hashchange", onChange)
}

export const useRoute = (): Route => {
  const hash = useSyncExternalStore(subscribe, () => window.location.hash)
  return useMemo(() => parse(hash), [hash])
}

export * as Route from "./Route.ts"
