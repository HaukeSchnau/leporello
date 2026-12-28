import { useAtomValue } from "@effect/atom-react"
import type { Api } from "./Api.ts"
import { Editor } from "./Editor.ts"
import { PageTree } from "./PageTree.ts"

// The way from the panel to the website: the Page as visitors see it now, at the address they use.

/** The Page's URL in the language the person works in, or in German while it has none there; undefined while no visitor can see the Page. */
export const useWebsiteUrl = (page: Api.PageSummary | undefined): string | undefined => {
  const lang = useAtomValue(Editor.languageAtom)
  return (lang === null ? undefined : page?.urls[lang]) ?? Object.values(page?.urls ?? {})[0]
}

/** Above the page preview: opens the public Page while there is one. */
export function WebsiteLink(props: { readonly page: Api.PageSummary | undefined }) {
  const url = useWebsiteUrl(props.page)
  // The bar says whether the Page is online.
  if (props.page === undefined || url === undefined) return null
  return (
    <p className="web">
      <a className="btn-sm web-a" href={url} target="_blank" rel="noreferrer">
        Seite auf der Website ansehen
      </a>{" "}
      <span className="web-url">
        {window.location.host}
        {url}
      </span>
    </p>
  )
}

/** Under the Page's title in its card: its address as a visitor types it, which opens it. */
export function Address(props: { readonly page: Api.PageSummary | undefined; readonly path: string }) {
  const url = useWebsiteUrl(props.page)
  return url === undefined ? (
    <span className="card-sub">{PageTree.url(props.path)}</span>
  ) : (
    <a className="card-sub" href={url} target="_blank" rel="noreferrer">
      {window.location.host}
      {url}
    </a>
  )
}

/** In the message after publishing: the way to what is online now. */
export function SeeOnline(props: { readonly page: Api.PageSummary | undefined }) {
  const url = useWebsiteUrl(props.page)
  return url === undefined ? null : (
    <a className="web-see" href={url} target="_blank" rel="noreferrer">
      Seite ansehen
    </a>
  )
}
