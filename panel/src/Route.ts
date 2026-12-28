import { useEffect, useMemo, useRef, useSyncExternalStore } from "react"

// The panel routes by the URL's hash, so a reload reopens the same screen and the Site serves one
// index.html. A password link's token sits in the hash too, which the browser never sends to the server.
// The reset mail's link comes from the Site's config (src/Http/PanelApi.php), so its path stays in step with `reset`.

/** One of the person's own things on the page about people and settings. */
export type Own = "name" | "password" | "factor"

export type Route =
  | { readonly kind: "home" }
  /** `seq` is the entry of its history to show it at. */
  | { readonly kind: "page"; readonly id: string; readonly seq: number | null }
  /** The Pages of an Area, by its Template. */
  | { readonly kind: "area"; readonly name: string }
  | { readonly kind: "pages" }
  /** The media library, of one kind of file or whole. */
  | { readonly kind: "library"; readonly only: "image" | "pdf" | null }
  | { readonly kind: "media"; readonly id: string; readonly seq: number | null }
  /** A new Page: of an Area's Template, under a folder, or as the person chooses. */
  | { readonly kind: "new"; readonly template: string | null; readonly under: string | null }
  | { readonly kind: "proposal"; readonly id: string }
  /** Everything about people and settings, with one of the person's own things open. */
  | { readonly kind: "access"; readonly open: Own | null }
  | { readonly kind: "accounts" }
  | { readonly kind: "server" }
  | { readonly kind: "submissions" }
  | { readonly kind: "welcome"; readonly token: string }
  | { readonly kind: "reset"; readonly token: string }
  | { readonly kind: "forgot" }
  | { readonly kind: "scheduled" }
  | { readonly kind: "assistants" }
  | { readonly kind: "trash" }
  /** The history of the whole Site. */
  | { readonly kind: "history" }

const page = /^#\/seiten\/(pg_[0-9A-HJKMNP-TV-Z]{26})(?:\/verlauf\/(\d{1,8}))?$/
const area = /^#\/(bereich|neu)\/([a-z][a-z0-9-]*)$/
const under = /^#\/seiten\/neu\/([a-z0-9]+(?:[/-][a-z0-9]+)*)$/
const media = /^#\/medien\/(md_[0-9A-HJKMNP-TV-Z]{26})(?:\/verlauf\/(\d{1,8}))?$/
// The server sends the review URL an Assistant hands out here (src/Http/PanelBundle.php).
const proposal = /^#\/vorschlaege\/(cs_[0-9A-HJKMNP-TV-Z]{26})$/
const welcome = /^#\/willkommen\/([A-Za-z0-9_-]{43})$/
const reset = /^#\/neues-passwort\/([A-Za-z0-9_-]{43})$/

export const parse = (hash: string): Route => {
  const seqOf = (seq: string | undefined) => (seq === undefined ? null : Number(seq))
  const [, id, at] = page.exec(hash) ?? []
  if (id !== undefined) return { kind: "page", id, seq: seqOf(at) }
  const [, list, name] = area.exec(hash) ?? []
  if (name !== undefined) return list === "neu" ? { kind: "new", template: name, under: null } : { kind: "area", name }
  const folder = under.exec(hash)?.[1]
  if (folder !== undefined) return { kind: "new", template: null, under: folder }
  const [, file, fileAt] = media.exec(hash) ?? []
  if (file !== undefined) return { kind: "media", id: file, seq: seqOf(fileAt) }
  const proposed = proposal.exec(hash)?.[1]
  if (proposed !== undefined) return { kind: "proposal", id: proposed }
  const token = welcome.exec(hash)?.[1]
  if (token !== undefined) return { kind: "welcome", token }
  const resetToken = reset.exec(hash)?.[1]
  if (resetToken !== undefined) return { kind: "reset", token: resetToken }
  switch (hash) {
    case "#/konten":
      return { kind: "accounts" }
    case "#/server":
      return { kind: "server" }
    // Its first name, which older mails and bookmarks have.
    case "#/nachrichten":
    case "#/anfragen":
      return { kind: "submissions" }
    case "#/seiten":
      return { kind: "pages" }
    case "#/medien":
      return { kind: "library", only: null }
    case "#/fotos":
      return { kind: "library", only: "image" }
    case "#/dokumente":
      return { kind: "library", only: "pdf" }
    case "#/zugang":
      return { kind: "access", open: null }
    case "#/seiten/neu":
      return { kind: "new", template: null, under: null }
    case "#/passwort-vergessen":
      return { kind: "forgot" }
    case "#/name":
      return { kind: "access", open: "name" }
    case "#/passwort":
      return { kind: "access", open: "password" }
    // The conflict mail links here (src/Changes/DueRun.php).
    case "#/geplant":
      return { kind: "scheduled" }
    case "#/anmeldung":
      return { kind: "access", open: "factor" }
    case "#/verlauf":
      return { kind: "history" }
    case "#/papierkorb":
      return { kind: "trash" }
    case "#/assistenten":
      return { kind: "assistants" }
    default:
      return { kind: "home" }
  }
}

/** The link an admin hands someone new, built from the panel's own address. */
export const welcomeUrl = (token: string) => `${window.location.origin}/panel/#/willkommen/${token}`
/** The one for whoever has an account and needs a new password. */
export const resetUrl = (token: string) => `${window.location.origin}/panel/#/neues-passwort/${token}`

const subscribe = (onChange: () => void) => {
  window.addEventListener("hashchange", onChange)
  return () => window.removeEventListener("hashchange", onChange)
}

export const useRoute = (): Route => {
  const hash = useSyncExternalStore(subscribe, () => window.location.hash)
  return useMemo(() => parse(hash), [hash])
}

/** Whether the screen that calls it still shows, so an answer that comes late takes nobody away from where they went. */
export const useShowing = (): { readonly current: boolean } => {
  const showing = useRef(false)
  useEffect(() => {
    showing.current = true
    return () => {
      showing.current = false
    }
  }, [])
  return showing
}

export * as Route from "./Route.ts"
