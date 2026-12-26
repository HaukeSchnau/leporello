import type { RichText } from "./RichText.ts"

// The server says in English why it refuses a value, for a coding agent or an Assistant. What someone can
// cause in the panel is said here in the panel's own words. Reasons.test.ts holds each against the PHP source.

const NODES: Readonly<Record<string, string>> = {
  heading: "In diesem Text sind keine Überschriften erlaubt. Setz den Cursor hinein und wähl oben „Absatz“.",
  bulletList: "In diesem Text sind keine Listen erlaubt. Setz den Cursor hinein und klick oben auf „Liste“.",
  orderedList: "In diesem Text sind keine nummerierten Listen erlaubt. Setz den Cursor hinein und klick oben auf „Nummeriert“.",
} satisfies Partial<Record<(typeof RichText.NODES)[number], string>>
const MARKS: Readonly<Record<string, string>> = { bold: "Fett", italic: "Kursiv", link: "Link" } satisfies Record<(typeof RichText.MARKS)[number], string>

const REASONS: ReadonlyArray<readonly [RegExp, (...found: ReadonlyArray<string>) => string | undefined]> = [
  [/^is required$/, () => "Bitte füll dieses Feld aus."],
  [/\bat most (\d+) characters, got (\d+)$/, (max, now) => `Höchstens ${max} Zeichen, jetzt ${now}.`],
  [/^must be one line$/, () => "Bitte nur eine Zeile."],
  [/^must be a string, got/, () => "Bitte gib einen Text ein."],
  [/^must be a number, got/, () => "Bitte gib eine Zahl ein."],
  [/^is too large, got/, () => "Diese Zahl ist zu groß."],
  [/^must be a whole number, got/, () => "Bitte gib eine ganze Zahl ein."],
  [/^at most (\d+) decimals, got/, (most) => `Höchstens ${most} Nachkommastellen.`],
  [/^must be a date as YYYY-MM-DDTHH:MM, got/, () => "Bitte gib Datum und Uhrzeit an."],
  [/^must be a date as YYYY-MM-DD(?: or YYYY-MM-DDTHH:MM)?, got/, () => "Bitte gib ein Datum an."],
  [/^must be a time as HH:MM, got/, () => "Bitte gib eine Uhrzeit wie 09:45 an."],
  [/^must be an email address, got/, () => "Bitte gib eine E-Mail-Adresse wie name@beispiel.de an."],
  [/^must be a phone number, got/, () => "Bitte nur Ziffern, Leerzeichen und + / - ( )."],
  [/^must be true or false, got/, () => "Bitte wähl an oder aus."],
  [/a colour as #rrggbb, got/, () => "Bitte gib eine Farbe wie #3a7bd5 an."],
  [/^(?:must be one of|may hold only) .*, got/, () => "Bitte wähl eine der Möglichkeiten."],
  [/^only http, https, mailto and tel links/, () => "Erlaubt sind Links mit https://, http://, mailto: oder tel:."],
  [/^must be a media ID/, () => "Bitte wähl eine Datei aus der Mediathek."],
  [/: heading level (\d) is not allowed; allowed: ([\d, ]+)$/, (level, allowed = "") => `„Überschrift ${level}“ ist in diesem Text nicht erlaubt. Setz den Cursor hinein und wähl oben „Absatz“ oder Überschrift ${allowed.replace(/, (?=\d+$)/, " oder ")}.`],
  [/: (\w+) is not allowed here; allowed:/, (what = "") => (Object.hasOwn(NODES, what) ? NODES[what] : Object.hasOwn(MARKS, what) ? `„${MARKS[what]}“ ist in diesem Text nicht erlaubt. Markier die Stelle und klick oben auf „${MARKS[what]}“.` : undefined)],
]

/** What the server's reason means to the person, or undefined for one that nobody causes by editing. */
export const inGerman = (reason: string): string | undefined => {
  for (const [pattern, words] of REASONS) {
    const found = pattern.exec(reason)
    if (found !== null) return words(...found.slice(1))
  }
  return undefined
}

export * as Reasons from "./Reasons.ts"
