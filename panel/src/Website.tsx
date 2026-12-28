import { useAtomValue } from "@effect/atom-react"
import type { Api } from "./Api.ts"
import { Editor } from "./Editor.ts"
import { PageTree } from "./PageTree.ts"
import { OneTab } from "./OneTab.ts"

// The way from the panel to the website: the Page as visitors see it now, at the address they use.

/** The Page's URL in the language the person works in, or in German while it has none there; undefined while no visitor can see the Page. */
export const useWebsiteUrl = (page: Api.PageSummary | undefined): string | undefined => {
  const lang = useAtomValue(Editor.languageAtom)
  return (lang === null ? undefined : page?.urls[lang]) ?? Object.values(page?.urls ?? {})[0]
}

/** The same for the open Page, which `live` says is online before the list of Pages has heard of it. */
const useOpenUrl = (page: Api.PageSummary | undefined, path: string, live: string | null) => {
  const url = useWebsiteUrl(page)
  return live === null || live === "draft" ? undefined : (url ?? PageTree.url(path))
}

/** Under the Page's title in its card: its address as a visitor types it, which opens it. */
export function Address(props: { readonly page: Api.PageSummary | undefined; readonly path: string; readonly live: string | null }) {
  const url = useOpenUrl(props.page, props.path, props.live)
  return url === undefined ? (
    <span className="card-sub">{PageTree.url(props.path)}</span>
  ) : (
    <a className="card-sub" href={url} target={OneTab.WEBSITE}>
      {window.location.host}
      {url}
    </a>
  )
}

/** In the bar beside whether the Page is online: the one way to what visitors see now. */
export function SeeOnline(props: { readonly page: Api.PageSummary | undefined; readonly path: string; readonly live: string | null }) {
  const url = useOpenUrl(props.page, props.path, props.live)
  return url === undefined ? null : (
    <a className="web-see" href={url} target={OneTab.WEBSITE}>
      Auf der Website ansehen
    </a>
  )
}
