import { type ReactNode, useState } from "react"
import { Icon, type IconName } from "./Icon.tsx"

/** One of the person's own things: how it is now, and on a press where they change it. */
export function Own(props: { readonly icon: IconName; readonly title: string; readonly detail: string; readonly open?: boolean; readonly children: ReactNode }) {
  const [open, setOpen] = useState(props.open ?? false)
  return (
    <li className="row own">
      <details open={open} onToggle={(event) => setOpen(event.currentTarget.open)}>
        <summary className="row-a">
          <span className="row-ico">
            <Icon name={props.icon} />
          </span>
          <span className="row-t">
            <span className="row-n">{props.title}</span>
            <small>{props.detail}</small>
          </span>
        </summary>
        {/* A password field stays out of a closed part, where a password manager would fill it unseen. */}
        {open && <div className="own-b">{props.children}</div>}
      </details>
    </li>
  )
}
