import type { ReactNode } from "react"
import type { Areas } from "./Areas.ts"
import { Icon, type IconName } from "./Icon.tsx"
import { OneTab } from "./OneTab.ts"

// The line of every list in the panel: a picture, what it is, what stands under that, and its state in words.

/** Whether visitors see it and what still waits. The mark's shape differs per state, and the word says it. */
export function StateMark({ state }: { readonly state: Areas.State }) {
  return (
    <span className="st" data-kind={state.kind}>
      <i className="st-mk" aria-hidden="true" /> {state.text}
    </span>
  )
}

/** The first photo of what a line is about, or an icon in its place. */
export function Picture({ src, icon }: { readonly src: string | null | undefined; readonly icon: IconName }) {
  return <span className="row-pic">{src == null ? <Icon name={icon} /> : <img src={src} alt="" loading="lazy" decoding="async" />}</span>
}

export function Row(props: {
  /** Where it opens, or null for a line that only says something. */
  readonly href: string | null
  readonly lead?: ReactNode
  readonly title: string
  readonly detail?: string | undefined
  /** Who and when, under what they did. */
  readonly note?: string | undefined
  readonly state?: Areas.State | undefined
  /** What else can be done with it, beside the way to it. */
  readonly act?: ReactNode
}) {
  const inside = (
    <>
      {props.lead}
      <span className="row-t">
        <span className="row-n">{props.title}</span>
        {props.detail !== undefined && props.detail !== "" && <small className={props.note === undefined ? undefined : "row-what"}>{props.detail}</small>}
        {props.note !== undefined && <small>{props.note}</small>}
      </span>
      {props.state !== undefined && <StateMark state={props.state} />}
    </>
  )
  return (
    <li className="row">
      {props.href === null ? (
        <span className="row-a">{inside}</span>
      ) : (
        <a className="row-a" href={props.href} {...(props.href.startsWith("/") ? { target: OneTab.WEBSITE } : {})}>
          {inside}
        </a>
      )}
      {props.act}
    </li>
  )
}
