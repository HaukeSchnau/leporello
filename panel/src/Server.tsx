import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { useContext, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { Kind } from "./Kind.ts"
import { Panel } from "./Panel.ts"

// The admin's Server screen: what the doctor check found on the host, the largest image it resizes,
// and the warnings the Site has, such as an Apache clock in another zone or a scheduled change that
// could not go live.

/** Each doctor check's name in the panel, in the report's order. */
const checkLabels: Readonly<Record<string, string>> = {
  php: "PHP-Version",
  extensions: "PHP-Erweiterungen",
  memory: "Arbeitsspeicher",
  webp: "WebP-Bilder",
  upload: "Hochladen",
  flock: "Dateisperre",
  link: "Sicheres Speichern",
  htaccessDeny: "Geschützte Ordner",
  cache: "Schnelle Auslieferung",
  time: "Geplante Änderungen",
  apacheZone: "Zeitzone des Servers",
  authorization: "Zugang für Assistenten",
  outboundHttps: "Verbindungen nach außen",
}

type Report = { readonly kind: "loading" } | { readonly kind: "none" } | { readonly kind: "loaded"; readonly doctor: Api.Doctor }

const megapixels = (value: number) => value.toLocaleString("de-DE", { maximumFractionDigits: 1 })

const checkedAt = (iso: string) => new Date(iso).toLocaleString("de-DE", { dateStyle: "long", timeStyle: "short" })

export function Server({ session }: { readonly session: Api.Session }) {
  const registry = useContext(RegistryContext)
  const [report, setReport] = useState<Report>({ kind: "loading" })
  const [warnings, setWarnings] = useState<ReadonlyArray<Api.Warning>>([])
  const [running, setRunning] = useState(false)
  const [problem, setProblem] = useState<string | null>(null)

  const failed = (failure: Api.Unauthorized | Api.Stale | Api.Conflicted | Api.Invalid | Api.Refused | Api.Offline) => {
    if (failure._tag === "Api.Unauthorized") return Panel.signedOut(registry, failure)
    setProblem(failure._tag === "Api.Refused" ? failure.message : "Der Server ist gerade nicht erreichbar. Versuch es gleich noch einmal.")
  }

  useEffect(() => {
    let current = true
    void Effect.runPromise(Effect.result(Effect.all([Api.doctor, Api.warnings]))).then((result) => {
      if (!current) return
      if (Result.isFailure(result)) return failed(result.failure)
      const [doctor, found] = result.success
      setReport(doctor === null ? { kind: "none" } : { kind: "loaded", doctor })
      setWarnings(found)
    })
    return () => {
      current = false
    }
  }, [registry])

  const check = async () => {
    setRunning(true)
    const result = await Effect.runPromise(Effect.result(Effect.all([Api.runDoctor(session.csrf), Api.warnings])))
    setRunning(false)
    if (Result.isFailure(result)) return failed(result.failure)
    setProblem(null)
    setReport({ kind: "loaded", doctor: result.success[0] })
    setWarnings(result.success[1])
  }

  const doctor = report.kind === "loaded" ? report.doctor : null
  const budget = doctor?.checks.memory?.pixelBudgetMp
  const findings = doctor === null ? [] : Object.entries(doctor.checks).filter(([, entry]) => entry.ok !== true)

  return (
    <section className="card server" aria-labelledby="server-h">
      <header className="card-h">
        <h1 className="card-t" id="server-h">
          Technik
        </h1>
        <span className="card-sub">Was der Server dieser Website kann</span>
      </header>

      {report.kind === "loading" && (
        <p className="mat-empty" aria-busy="true">
          Der letzte Bericht wird geladen …
        </p>
      )}
      {report.kind === "none" && <p className="card-lead">Der Server wurde noch nicht geprüft.</p>}

      {doctor !== null && (
        <>
          <dl className="srv-facts">
            <dt>Bilder bis</dt>
            <dd>{budget === undefined || budget === null ? "ohne Grenze" : `${megapixels(budget)} Megapixel`}</dd>
            {doctor.checks.upload?.maxBytes !== undefined && (
              <>
                <dt>Dateien bis</dt>
                <dd>{Kind.size(doctor.checks.upload.maxBytes)}</dd>
              </>
            )}
            <dt>Zuletzt geprüft</dt>
            <dd>{checkedAt(doctor.checkedAt)}</dd>
            <dt>Letzte Sicherung</dt>
            <dd>{doctor.backupStoredAt === null ? "keine bekannt" : checkedAt(doctor.backupStoredAt)}</dd>
          </dl>
          <p className="card-lead">
            So groß darf ein Bild höchstens sein, damit der Server es verkleinern kann. Das Panel verkleinert Fotos schon vor dem Hochladen auf 3200 Pixel an der
            langen Seite.
          </p>
        </>
      )}

      {(warnings.length > 0 || findings.length > 0) && (
        <>
          <h2 className="card-t">Hinweise</h2>
          <ul className="srv-list">
            {warnings.map((warning, index) => (
              <li className="srv-item" key={`w${index}`}>
                <span className="srv-state" data-state="bad">
                  <i className="dot" aria-hidden="true" /> Hinweis
                </span>
                <span>{warning.message}</span>
              </li>
            ))}
            {findings.map(([name, entry]) => (
              <li className="srv-item" key={name}>
                <span className="srv-state" data-state={entry.ok === false ? "bad" : "unknown"}>
                  <i className="dot" aria-hidden="true" /> {entry.ok === false ? "Problem" : "Unklar"}
                </span>
                <span>
                  <b>{checkLabels[name] ?? name}:</b> {entry.message ?? ""}
                </span>
              </li>
            ))}
          </ul>
        </>
      )}
      {doctor !== null && warnings.length === 0 && findings.length === 0 && <p className="card-lead">Alles in Ordnung.</p>}

      <button className="btn-pri" type="button" disabled={running} onClick={() => void check()}>
        {running ? "Wird geprüft …" : "Jetzt prüfen"}
      </button>

      {problem !== null && (
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {problem}
        </p>
      )}
    </section>
  )
}
