import type { Api } from "./Api.ts"
import { Days } from "./Days.ts"
import { Kind } from "./Kind.ts"

// Whether everything is all right with the Site, for someone who isn't technical: what the doctor check and
// the Site's warnings found, in words that say what it means for the people who edit and visit.

/** What was found: something to act on, or something the server can only do in part, with nothing to do about it. */
export interface Finding {
  readonly title: string
  /** What it means for the people who edit or visit the Site. */
  readonly means: string
  readonly urgent: boolean
  /** Where the person can put it right themselves. Without it, whoever looks after the server has to. */
  readonly go?: { readonly href: string; readonly label: string }
  /** The check's own words, for whoever looks after the server. */
  readonly technical: string
}

export interface Health {
  /** `ask` when all that is open is whether there is a backup, and `partly` when nothing is wrong that the check could see, and it could not see everything. */
  readonly verdict: "fine" | "help" | "ask" | "partly"
  readonly help: ReadonlyArray<Finding>
  readonly limits: ReadonlyArray<Finding>
  /** The checks that got no answer, by what they are about. */
  readonly unseen: ReadonlyArray<Finding>
}

type Check = Api.Doctor["checks"][string]
type Said = Omit<Finding, "technical" | "urgent"> & { readonly urgent: boolean }

/** A server that takes files of this size takes every photo and nearly every document. */
const EVERYDAY_BYTES = 16 * 1024 * 1024

const limit = (title: string, means: string): Said => ({ title, means, urgent: false })
const trouble = (title: string, means: string, go?: Finding["go"]): Said => ({ title, means, urgent: true, ...(go === undefined ? {} : { go }) })

const CLOCK = trouble("Geplantes geht vielleicht zur falschen Zeit online", "Die Uhr des Servers geht anders als die der Website.")

const checks: Readonly<Record<string, (check: Check) => Said>> = {
  extensions: () => trouble("Dem Server fehlt ein Baustein", "Manches geht deshalb nicht, zum Beispiel Fotos hochladen."),
  memory: (check) => limit("Sehr große Bilder", `Bilder bis ${(check.pixelBudgetMp ?? 0).toLocaleString("de-DE", { maximumFractionDigits: 1 })} Megapixel gehen. Fotos werden vor dem Hochladen von selbst kleiner gemacht.`),
  webp: () => limit("Bilder laden etwas langsamer", "Der Server kann das sparsamste Bildformat nicht."),
  upload: (check) =>
    (check.maxBytes ?? 0) < EVERYDAY_BYTES
      ? trouble("Größere Dateien lassen sich nicht hochladen", `Der Server nimmt nur Dateien bis ${Kind.limit(check.maxBytes ?? 0)}.`)
      : limit("Lange Videos lassen sich nicht hochladen", `Der Server nimmt Dateien bis ${Kind.limit(check.maxBytes ?? 0)}.`),
  flock: () => limit("Gleichzeitiges Bearbeiten", "Der Server kann es nicht auf dem üblichen Weg absichern, deshalb nimmt die Website einen anderen."),
  link: (check) =>
    typeof check.fallback === "string"
      ? limit("Sicheres Speichern", "Der Server kann es nicht auf dem üblichen Weg, deshalb nimmt die Website einen anderen.")
      : trouble("Veröffentlichen ist nicht ganz sicher", "Veröffentlichen zwei Leute im selben Moment, kann eine Änderung verloren gehen."),
  htaccessDeny: () => trouble("Vertrauliches ist nicht geschützt", "Zugänge und Anfragen könnten von außen lesbar sein. Das ist dringend."),
  cache: () => limit("Seiten laden langsamer als möglich", "Besucher sehen alles, es dauert nur etwas länger."),
  time: () => trouble("Geplantes geht vielleicht zu spät online", "Der Server zeigt noch die alte Seite, obwohl die neue schon dran wäre."),
  apacheZone: () => CLOCK,
  authorization: () => limit("KI-Assistenten", "Sie melden sich auf einem anderen Weg an. Für dich ändert sich nichts."),
  outboundHttps: () => limit("KI-Assistenten", "Claude und ChatGPT lassen sich nur mit einem Schlüssel verbinden, nicht mit einer Anmeldung."),
  pdfText: () => limit("Manche Dokumente findet die Suche nur über ihren Titel", "Aus ihnen ließ sich kein Text lesen, etwa weil sie eingescannt sind."),
}

const warnings: Readonly<Record<string, (warning: Api.Warning) => Said>> = {
  apacheZone: () => CLOCK,
  overdue: ({ message }) => trouble("Eine geplante Änderung ging nicht online", message, { href: "#/geplant", label: "Geplantes ansehen" }),
  siteFieldsTaken: ({ message, page }) => trouble("Zwei Dinge wollen dieselbe Adresse", message, page === undefined ? undefined : { href: `#/seiten/${page}`, label: "Seite öffnen" }),
  backupLate: ({ message }) => trouble("Es kommen keine Sicherungen mehr an", message),
}

/** The Site only hears of backups made with its own tools, so there may be others: that is for a person to ask. */
const NO_BACKUP: Finding = {
  title: "Von einer Sicherung ist hier nichts bekannt",
  means: "Frag, wer eure Website betreut, ob es eine gibt. Ohne sie ist nach einem Ausfall des Servers alles weg.",
  urgent: true,
  technical: "Es hat sich noch keine Sicherung gemeldet. Gibt es eine auf anderem Weg?",
}

/** What each check is about, for the list of those that went well or got no answer. */
export const topics: Readonly<Record<string, string>> = {
  php: "Version von PHP",
  extensions: "Bausteine des Servers",
  memory: "Bilder verkleinern",
  webp: "Sparsame Bilder",
  upload: "Dateien hochladen",
  flock: "Gleichzeitiges Bearbeiten",
  link: "Sicheres Speichern",
  htaccessDeny: "Schutz vertraulicher Daten",
  cache: "Schnelle Seiten",
  time: "Geplantes geht pünktlich online",
  apacheZone: "Uhr des Servers",
  authorization: "Anmeldung von KI-Assistenten",
  outboundHttps: "Verbindung zu KI-Assistenten",
  pdfText: "Suche in Dokumenten",
}

export const of = (doctor: Api.Doctor | null, warned: ReadonlyArray<Api.Warning>): Health => {
  const isUnknown = doctor !== null && doctor.backupStoredAt == null && !warned.some(({ code }) => code === "backupLate")
  const found = [
    ...warned.map((warning): Finding => ({ ...(warnings[warning.code]?.(warning) ?? trouble("Ein Hinweis der Website", warning.message)), technical: warning.message })),
    ...Object.entries(doctor?.checks ?? {})
      // The Site warns of a wrong clock by itself, and once is enough.
      .filter(([name, check]) => check.ok === false && !warned.some(({ code }) => code === name))
      .map(([name, check]): Finding => ({ ...(checks[name]?.(check) ?? trouble(topics[name] ?? name, "")), technical: check.message ?? "" })),
    ...(isUnknown ? [NO_BACKUP] : []),
  ]
  const unseen = Object.entries(doctor?.checks ?? {})
    .filter(([, check]) => check.ok === null)
    .map(([name, check]): Finding => ({ title: topics[name] ?? name, means: "", urgent: false, technical: check.message ?? "" }))
  const help = found.filter(({ urgent }) => urgent)
  return { verdict: help.some((finding) => finding !== NO_BACKUP) ? "help" : isUnknown ? "ask" : unseen.length > 0 ? "partly" : "fine", help, limits: found.filter(({ urgent }) => !urgent), unseen }
}

export const verdicts = { fine: "Alles in Ordnung", help: "Etwas braucht Hilfe", ask: "Gibt es eine Sicherung?", partly: "Soweit prüfbar, ist alles in Ordnung" } as const satisfies Record<Health["verdict"], string>

/** How old a report may be to answer for today. */
const FRESH = 24 * 3600 * 1000

/** Whether the check has to run again before the panel can say how things are. */
export const outdated = (doctor: Api.Doctor | null, now: Date = new Date()): boolean => doctor === null || now.getTime() - new Date(doctor.checkedAt).getTime() > FRESH

/** What someone sends to whoever looks after the server, who wants the check's own words. */
export const letter = (health: Health, doctor: Api.Doctor | null, website: string): string => {
  const lines = (title: string, findings: ReadonlyArray<Finding>) => (findings.length === 0 ? [] : [title, ...findings.map((finding) => `- ${finding.title}: ${finding.technical}`), ""])
  const version = doctor?.checks.php?.version
  return [
    "Hallo,",
    "",
    `kannst du dir bitte unsere Website ${website} ansehen? Das hat ihre eigene Prüfung gemeldet${doctor === null ? "" : ` (${Days.ago(doctor.checkedAt)})`}:`,
    "",
    ...lines(health.verdict === "ask" ? "Bitte klären:" : "Braucht Hilfe:", health.help),
    ...lines("Ließ sich nicht prüfen:", health.unseen),
    ...lines("Geht nur eingeschränkt:", health.limits),
    `Die Website läuft mit Leporello${version === undefined ? "" : ` auf PHP ${version}`}.`,
  ].join("\n")
}

export * as Health from "./Health.ts"
