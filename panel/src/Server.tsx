import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import { useContext, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { Days } from "./Days.ts"
import { Health } from "./Health.ts"
import { Icon } from "./Icon.tsx"
import { Kind } from "./Kind.ts"
import { Panel } from "./Panel.ts"
import { Press } from "./Press.tsx"
import { Problem } from "./Problem.tsx"

// The admin's Technik screen: whether everything is all right, in one sentence, what to do when it isn't,
// and behind one press what the doctor check found, for whoever looks after the server.

type Seen = { readonly doctor: Api.Doctor | null; readonly warnings: ReadonlyArray<Api.Warning> }

/** The last report and the warnings as of now. */
const read = Effect.all({ doctor: Api.doctor, warnings: Api.warnings })

const icons = { fine: "check", help: "alert", ask: "alert", partly: "check" } as const satisfies Record<Health.Health["verdict"], string>

export function Server({ session }: { readonly session: Api.Session }) {
  const registry = useContext(RegistryContext)
  const [seen, setSeen] = useState<Seen | null>(null)
  const [running, setRunning] = useState(false)
  const [problem, setProblem] = useState<string | null>(null)
  const [copied, setCopied] = useState<"no" | "yes" | "failed">("no")

  const failed = (shown: string | Api.Unauthorized) => (typeof shown === "string" ? setProblem(shown) : Panel.signedOut(registry, shown))
  const check = async () => {
    setRunning(true)
    setProblem(null)
    setCopied("no")
    await Attempt.run(Api.runDoctor(session.csrf).pipe(Effect.flatMap((doctor) => Api.warnings.pipe(Effect.map((warnings) => ({ doctor, warnings }))))), setSeen, failed)
    setRunning(false)
  }
  // An old report says nothing about today, so opening the screen checks again.
  useEffect(() => {
    let here = true
    void Attempt.run(
      read,
      (last) => {
        if (!here) return
        setSeen(last)
        if (Health.outdated(last.doctor)) void check()
      },
      (shown) => {
        if (here) failed(shown)
      },
    )
    return () => {
      here = false
    }
  }, [])

  const health = seen === null || seen.doctor === null ? null : Health.of(seen.doctor, seen.warnings)
  const letter = health === null ? "" : Health.letter(health, seen?.doctor ?? null, window.location.host)
  const copy = () =>
    navigator.clipboard.writeText(letter).then(
      () => setCopied("yes"),
      () => setCopied("failed"),
    )
  // Someone has to look after the server for whatever the admin can't put right on a page of the panel.
  const forOthers = health !== null && (health.verdict === "partly" || health.help.some(({ go }) => go === undefined))

  return (
    <section className="screen health" aria-labelledby="server-h">
      <header className="screen-h">
        <h1 id="server-h">Technik</h1>
      </header>
      <div className="health-c">
        {running || health === null || seen === null ? (
          (running || problem === null) && (
            <p className="health-v" aria-busy="true">
              {running ? "Wird gerade geprüft …" : "Wird geladen …"}
            </p>
          )
        ) : (
          <>
            <p className="health-v" role="status" data-verdict={health.verdict}>
              <Icon name={icons[health.verdict]} />
              {Health.verdicts[health.verdict]}
            </p>
            <p className="health-when">
              Geprüft: {Days.ago(seen.doctor?.checkedAt ?? "")}.{" "}
              {seen.doctor?.backupStoredAt != null && `Letzte Sicherung: ${Days.ago(seen.doctor.backupStoredAt)}.`}
            </p>
            {health.help.length > 0 && (
              <ul className="health-l" aria-label={health.verdict === "ask" ? "Zu klären" : "Braucht Hilfe"}>
                {health.help.map((finding, index) => (
                  <li key={index}>
                    <b>{finding.title}</b>
                    <span>{finding.means}</span>
                    {finding.go !== undefined && <a href={finding.go.href}>{finding.go.label}</a>}
                  </li>
                ))}
              </ul>
            )}
            {forOthers && (
              <>
                <p>
                  {health.verdict === "partly"
                    ? "Du musst nichts tun. Den Rest kann nur ansehen, wer eure Website betreut. Dafür ist der Text zum Kopieren."
                    : health.verdict === "ask" ? "Für die Frage gibt es einen Text zum Kopieren." : "Beheben kann das, wer eure Website betreut. Kopier den Text und schick ihn dorthin."}
                </p>
                <div className="dlg-b">
                  <button className={health.verdict === "partly" ? "btn-sec" : "btn-pri"} type="button" onClick={() => void copy()}>
                    {copied === "yes" ? "Text kopiert" : "Text kopieren"}
                  </button>
                </div>
                {copied === "failed" && (
                  <label className="fld">
                    <span className="fld-l">Der Browser lässt das Kopieren nicht zu. Kopier den Text von hier:</span>
                    <textarea className="in" readOnly rows={8} value={letter} onFocus={(event) => event.currentTarget.select()} />
                  </label>
                )}
              </>
            )}
          </>
        )}
        <Problem problem={problem} />
        {(seen !== null || problem !== null) && !running && (
          <Press className="btn-sm" onPress={() => check()}>
            Noch einmal prüfen
          </Press>
        )}
      </div>
      {health !== null && !running && seen?.doctor != null && <Details health={health} doctor={seen.doctor} />}
    </section>
  )
}

/** Every check with its own words. */
function Details({ health, doctor }: { readonly health: Health.Health; readonly doctor: Api.Doctor }) {
  const budget = doctor.checks.memory?.pixelBudgetMp
  const groups = [
    [health.verdict === "ask" ? "Zu klären" : "Braucht Hilfe", health.help],
    ["Geht nur eingeschränkt", health.limits],
    ["Ließ sich nicht prüfen", health.unseen],
  ] as const
  return (
    <details className="health-all">
      <summary>Einzelheiten für die Technik</summary>
      {groups.map(
        ([title, findings]) =>
          findings.length > 0 && (
            <section key={title}>
              <h2>{title}</h2>
              <ul className="health-l" aria-label={title}>
                {findings.map((finding, index) => (
                  <li key={index}>
                    <b>{finding.title}</b>
                    {finding.means !== finding.technical && finding.means !== "" && <span>{finding.means}</span>}
                    <small>{finding.technical}</small>
                  </li>
                ))}
              </ul>
            </section>
          ),
      )}
      <h2>In Ordnung</h2>
      <p>
        {Object.entries(doctor.checks)
          .filter(([, check]) => check.ok === true)
          .map(([name]) => Health.topics[name] ?? name)
          .join(", ")}
      </p>
      <dl className="srv-facts">
        <dt>Bilder bis</dt>
        <dd>{budget == null ? "ohne Grenze" : `${budget.toLocaleString("de-DE", { maximumFractionDigits: 1 })} Megapixel`}</dd>
        {doctor.checks.upload?.maxBytes !== undefined && (
          <>
            <dt>Dateien bis</dt>
            <dd>{Kind.limit(doctor.checks.upload.maxBytes)}</dd>
          </>
        )}
        {doctor.checks.php?.version !== undefined && (
          <>
            <dt>PHP</dt>
            <dd>{doctor.checks.php.version}</dd>
          </>
        )}
      </dl>
    </details>
  )
}
