import type { ReactNode } from "react"
import type { Areas } from "./Areas.ts"
import { Areas as AreaLinks } from "./Areas.ts"
import { Icon } from "./Icon.tsx"
import type { Nav } from "./Nav.ts"
import { SearchEntry, SearchTab } from "./Suche.tsx"
import { OneTab } from "./OneTab.ts"

export function NavLink({ item, current }: { readonly item: Nav.Item; readonly current: boolean }) {
  return (
    <a className="ri" href={item.href} title={item.label} aria-current={current ? "page" : undefined} {...(item.outside === true ? { target: OneTab.WEBSITE } : {})}>
      <Icon name={item.icon} />
      <span className="ri-l">{item.label}</span>
      {item.count !== undefined && item.count > 0 && <span className="ri-n">{item.count.toLocaleString("de-DE")}</span>}
    </a>
  )
}

/** The rail on a wide screen: every place in the panel, by icon and word. */
export function Rail(props: {
  readonly nav: Nav.Nav
  readonly place: string | null
  readonly brand: ReactNode
  /** What needs someone, between the places and the foot. */
  readonly children: ReactNode
  readonly logout: ReactNode
}) {
  const { nav, place } = props
  const link = (item: Nav.Item) => (
    <li key={item.key}>
      <NavLink item={item} current={item.key === place} />
    </li>
  )
  return (
    <nav className="rail" aria-label="Bereiche">
      {props.brand}
      <ul>
        <li>
          <SearchEntry />
        </li>
        {[nav.start, ...nav.work].map(link)}
      </ul>
      {props.children}
      <ul className="rail-foot">
        {nav.foot.map(link)}
        <li>{props.logout}</li>
      </ul>
    </nav>
  )
}

/** Which places a phone's tabs hold: the first two of the work, around the plus of the first Area. */
export const tabsOf = (nav: Nav.Nav): { readonly items: ReadonlyArray<Nav.Item>; readonly plus: Areas.Area | undefined } => ({
  items: nav.areas.length > 0 ? nav.work.slice(0, 2) : nav.work.filter((item) => item.key === "$pages" || item.key === "$photos"),
  plus: nav.areas[0],
})

/** The phone's tabs, under the thumb. They go while a record is open, whose bar leads back. */
export function Tabs({ nav, place }: { readonly nav: Nav.Nav; readonly place: string | null }) {
  const { items, plus } = tabsOf(nav)
  const [first, ...others] = items
  const tab = (item: Nav.Item) => (
    <a key={item.key} className="tab" href={item.href} aria-current={item.key === place ? "page" : undefined}>
      <Icon name={item.icon} />
      <span>{item.label}</span>
    </a>
  )
  return (
    <nav className="tabs" aria-label="Bereiche">
      {tab(nav.start)}
      {first !== undefined && tab(first)}
      {plus !== undefined && (
        <a className="tab-plus" href={AreaLinks.startHref(plus)} aria-label={plus.start}>
          <Icon name="plus" />
        </a>
      )}
      {others.map(tab)}
      <SearchTab />
    </nav>
  )
}
