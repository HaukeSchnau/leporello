import { useState } from "react"
import type { Api } from "./Api.ts"
import { People } from "./People.ts"
import { QrCode } from "./QrCode.tsx"
import { Route } from "./Route.ts"

// The sheet an admin hands someone: printed, or its link sent. It is the one time the link is on the screen.

/** Why the person gets it: they are new, forgot their password, or lost their phone. */
export type Reason = "invite" | "password" | "phone"

export interface Handed {
  readonly reason: Reason
  readonly account: Api.AccountEntry
  readonly link: Api.AccountWithLink["link"]
}

const until = new Intl.DateTimeFormat("de-DE", { weekday: "long", day: "numeric", month: "long", hour: "2-digit", minute: "2-digit" })

const urlOf = ({ reason, link }: Handed) => (reason === "invite" ? Route.welcomeUrl(link.token) : Route.resetUrl(link.token))

/** The paper itself, light in every appearance. Printing leaves out everything around it (styles.css). */
function Sheet({ handed, siteName }: { readonly handed: Handed; readonly siteName: string }) {
  const { reason, account, link } = handed
  const enrolls = account.role === "admin" && reason !== "password"
  return (
    <article className="sheet" aria-label={`Blatt für ${account.displayName}`}>
      <p className="sheet-site">{siteName}</p>
      <h3>{reason === "invite" ? "Dein Zugang zur Website" : "Dein neues Passwort"}</h3>
      <p>Für {account.name ?? account.email}</p>
      <div className="sheet-b">
        <ol>
          <li>Halte die Kamera deines Handys auf das Quadrat und tipp auf den Link.</li>
          <li>Denk dir ein Passwort aus, mindestens 12 Zeichen lang.</li>
          <li>{enrolls ? "Richte ein, womit du dich zusätzlich ausweist. Die Seite zeigt dir, wie. Dann bist du drin." : reason === "password" && account.role === "admin" ? "Bestätige die Anmeldung wie sonst auch. Dann bist du drin." : "Fertig, du bist drin."}</li>
        </ol>
        <QrCode content={urlOf(handed)} label="QR-Code mit dem Link" />
      </div>
      <p>
        Am Computer meldest du dich danach hier an: <b>{`${window.location.host}/panel`}</b>
        <br />
        mit <b>{account.email}</b> und deinem Passwort.
      </p>
      <p className="sheet-f">
        Gilt bis {until.format(new Date(link.expiresAt))} Uhr und nur einmal. Gib das Blatt nicht weiter: Wer es hat, kommt in deinen Zugang.
      </p>
    </article>
  )
}

export function HandOver({ handed, siteName, onUse, onDone }: { readonly handed: Handed; readonly siteName: string; /** The person printed it or has its link. */ readonly onUse: () => void; readonly onDone: () => void }) {
  const [copied, setCopied] = useState<"no" | "yes" | "failed">("no")
  const url = urlOf(handed)
  const name = People.called(handed.account.displayName)
  const copy = () =>
    navigator.clipboard.writeText(url).then(
      () => (onUse(), setCopied("yes")),
      () => setCopied("failed"),
    )
  return (
    <>
      <p className="rg-p">Druck das Blatt aus und gib es {name}, oder schick den Link als Nachricht. Du siehst beides nur jetzt. Geht es verloren, machst du ein neues.</p>
      <Sheet handed={handed} siteName={siteName} />
      {copied === "failed" && (
        <label className="fld">
          <span className="fld-l">Der Browser lässt das Kopieren nicht zu. Kopier den Link von hier:</span>
          <input className="in" readOnly value={url} onFocus={(event) => event.currentTarget.select()} onCopy={onUse} />
        </label>
      )}
      <div className="dlg-b">
        <button className="btn-pri" type="button" onClick={() => (onUse(), window.print())}>
          Drucken
        </button>
        <button className="btn-sec" type="button" onClick={() => void copy()}>
          {copied === "yes" ? "Link kopiert" : "Link kopieren"}
        </button>
        <button className="btn-sm" type="button" onClick={onDone}>
          Fertig
        </button>
      </div>
    </>
  )
}
