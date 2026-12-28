import type { ReactNode } from "react"
import type { Api } from "./Api.ts"
import { Icon, type IconName } from "./Icon.tsx"
import { Row } from "./Row.tsx"

/** Everything about people and settings in one place, each by what a person wants to do there. */
export function Zugang({ session, logout }: { readonly session: Api.Session; readonly logout: ReactNode }) {
  const admin = session.account.role === "admin"
  const entry = (href: string, icon: IconName, title: string, detail: string) => <Row key={href} href={href} lead={<span className="row-ico"><Icon name={icon} /></span>} title={title} detail={detail} />
  return (
    <section className="screen" aria-label={admin ? "Team und Zugang" : "Dein Zugang"}>
      <header className="screen-h">
        <h1>{admin ? "Team und Zugang" : "Dein Zugang"}</h1>
      </header>
      <h2>Für dich</h2>
      <ul className="rows" aria-label="Für dich">
        {entry("#/anmeldung", "key", "Name und Anmeldung", "Wie die anderen dich sehen, und die Anmeldung mit Fingerabdruck oder Handy")}
        {entry("#/passwort", "pen", "Passwort ändern", session.account.email)}
        {entry("#/assistenten", "star", "KI-Assistenten", "Claude oder ChatGPT mit der Website verbinden")}
      </ul>
      {admin && (
        <>
          <h2>Für alle</h2>
          <ul className="rows" aria-label="Für alle">
            {entry("#/konten", "people", "Team", "Wer hier mitarbeitet, und neue Leute einladen")}
            {entry("#/server", "list", "Technik", "Ob auf dem Server alles in Ordnung ist")}
          </ul>
        </>
      )}
      <p className="access-out">{logout}</p>
    </section>
  )
}
