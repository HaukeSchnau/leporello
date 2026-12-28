import type { ReactNode } from "react"
import type { Api } from "./Api.ts"
import { ChangePassword } from "./ChangePassword.tsx"
import { Icon, type IconName } from "./Icon.tsx"
import { Own } from "./Own.tsx"
import { OwnName } from "./OwnName.tsx"
import type { Route } from "./Route.ts"
import { Row } from "./Row.tsx"
import { OwnFactor } from "./SecondFactor.tsx"

/** Everything about people and settings: the person's own things first, and apart from them, looking after the others. */
export function Zugang({ session, open, logout }: { readonly session: Api.Session; readonly open: Route.Own | null; readonly logout: ReactNode }) {
  const admin = session.account.role === "admin"
  const entry = (href: string, icon: IconName, title: string, detail: string) => <Row key={href} href={href} lead={<span className="row-ico"><Icon name={icon} /></span>} title={title} detail={detail} />
  return (
    <section className="screen" aria-label={admin ? "Team und Zugang" : "Dein Zugang"}>
      <header className="screen-h">
        <h1>{admin ? "Team und Zugang" : "Dein Zugang"}</h1>
      </header>
      <h2>Für dich</h2>
      <ul className="rows" aria-label="Für dich">
        <Own icon="people" title="Dein Name" detail={session.account.name ?? "Noch keiner. So sehen dich die anderen."} open={open === "name"}>
          <OwnName session={session} />
        </Own>
        <Own icon="pen" title="Passwort ändern" detail={`Du meldest dich an mit ${session.account.email}`} open={open === "password"}>
          <ChangePassword session={session} />
        </Own>
        <OwnFactor session={session} open={open === "factor"} />
        {entry("#/assistenten", "star", "KI-Assistenten", "ChatGPT oder Claude Änderungen vorschlagen lassen. Nur, wenn du so etwas benutzt.")}
      </ul>
      {admin && (
        <>
          <h2>Für alle</h2>
          <ul className="rows" aria-label="Für alle">
            {entry("#/konten", "people", "Team", "Jemanden einladen, ein Passwort zurücksetzen, einen Zugang beenden")}
            {entry("#/server", "list", "Technik", "Ob auf dem Server alles in Ordnung ist")}
          </ul>
        </>
      )}
      <p className="access-out">{logout}</p>
    </section>
  )
}
