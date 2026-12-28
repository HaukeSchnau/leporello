import { useState } from "react"
import type { Api } from "./Api.ts"
import type { Areas } from "./Areas.ts"
import { Icon } from "./Icon.tsx"
import { PageList } from "./PageList.tsx"
import { OpenPages } from "./Uebersetzung.tsx"

/** The Pages of the Site as its menu shows them, without those of an Area, which have a list of their own. */
export function Seiten(props: { readonly pages: ReadonlyArray<Api.PageSummary>; readonly areas: ReadonlyArray<Areas.Area>; readonly drafts: ReadonlyArray<Api.TeamDraft>; readonly csrf: string; readonly account: string }) {
  const [untranslated, setUntranslated] = useState(false)
  return (
    <section className="screen" aria-label="Seiten">
      <header className="screen-h">
        <h1>Seiten</h1>
        <a className="btn-pri btn-ico" href="#/seiten/neu">
          <Icon name="plus" />
          Neue Seite
        </a>
      </header>
      <OpenPages pages={props.pages} shown={untranslated} onToggle={() => setUntranslated(!untranslated)} />
      <nav className="pages" aria-label="Seiten">
        <PageList pages={props.pages} areas={props.areas} drafts={props.drafts} untranslated={untranslated} csrf={props.csrf} account={props.account} />
      </nav>
    </section>
  )
}
