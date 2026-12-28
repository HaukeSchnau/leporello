import { readFileSync } from "node:fs"
import { join } from "node:path"
import { expect, it } from "vitest"
import { Reasons } from "./Reasons.ts"

// What a file under src/Schema/ says, a refusal it makes, and what the person reads.
const reasons = [
  ["Field", "'is required'", "is required", "Bitte füll dieses Feld aus."],
  ["Field", "'must be a string, got '", "must be a string, got 7", "Bitte gib einen Text ein."],
  ["Text", '"at most {$this->maxLength} characters, got $length"', "at most 200 characters, got 212", "Höchstens 200 Zeichen, jetzt 212."],
  ["RichText", '"at most {$this->maxLength} characters, got $length"', "at most 280 characters, got 300", "Höchstens 280 Zeichen, jetzt 300."],
  ["Text", "'must be one line'", "must be one line", "Bitte nur eine Zeile."],
  ["Number", "'must be a number, got '", 'must be a number, got "zwölf"', "Bitte gib eine Zahl ein."],
  ["Number", "'is too large, got '", "is too large, got 1.0e+300", "Diese Zahl ist zu groß."],
  ["Number", "'must be a whole number, got '", "must be a whole number, got 1.5", "Bitte gib eine ganze Zahl ein."],
  ["Number", '"at most {$this->decimals} decimals, got "', "at most 2 decimals, got 1.234", "Höchstens 2 Nachkommastellen."],
  ["Date", '"must be a date as $form, got "', 'must be a date as YYYY-MM-DD, got "morgen"', "Bitte gib ein Datum an."],
  ["Date", "'YYYY-MM-DD or YYYY-MM-DDTHH:MM'", 'must be a date as YYYY-MM-DD or YYYY-MM-DDTHH:MM, got "morgen"', "Bitte gib ein Datum an."],
  ["Date", "'YYYY-MM-DDTHH:MM'", 'must be a date as YYYY-MM-DDTHH:MM, got "morgen"', "Bitte gib Datum und Uhrzeit an."],
  ["Date", '"lies before $this->after, which is $start"', "lies before start, which is 2027-02-11T14:00", "Das liegt vor dem Anfang."],
  ["Time", "'must be a time as HH:MM, got '", 'must be a time as HH:MM, got "neun"', "Bitte gib eine Uhrzeit wie 09:45 an."],
  ["Email", "'must be an email address, got '", 'must be an email address, got "a@b"', "Bitte gib eine E-Mail-Adresse wie name@beispiel.de an."],
  ["Tel", "'must be a phone number, got '", 'must be a phone number, got "x"', "Bitte nur Ziffern, Leerzeichen und + / - ( )."],
  ["Toggle", "'must be true or false, got '", "must be true or false, got 1", "Bitte wähl an oder aus."],
  ["Select", '"must be one of $oneOf, got "', 'must be one of kurs, fest, got "markt"', "Bitte wähl eine der Möglichkeiten."],
  ["Select", '"may hold only $oneOf, got "', "may hold only kurs, fest, got markt", "Bitte wähl eine der Möglichkeiten."],
  ["Colour", "'a colour as #rrggbb'", 'must be one of blau or a colour as #rrggbb, got "rot"', "Bitte gib eine Farbe wie #3a7bd5 an."],
  ["Link", "'only http, https, mailto and tel links,", "only http, https, mailto and tel links, or a pg_ or md_ ID with an optional #fragment, are allowed, got x", "Erlaubt sind Links mit https://, http://, mailto: oder tel:."],
  ["Image", "'must be a media ID (md_ and a ULID), got '", "must be a media ID (md_ and a ULID), got 7", "Bitte wähl eine Datei aus."],
  ["RichText", '"$here: heading level "', "content[0]: heading level 2 is not allowed; allowed: 3, 4", "Diese Überschrift gibt es in diesem Text nicht. Setz den Cursor hinein und wähl oben eine andere oder „Absatz“."],
  ["RichText", '"$here: $type is not allowed here; allowed: "', "content[0]: heading is not allowed here; allowed: paragraph", "In diesem Text sind keine Überschriften erlaubt. Setz den Cursor hinein und wähl oben „Absatz“."],
  ["RichText", '"$type is not allowed here; allowed: "', "content[0].content[1]: bold is not allowed here; allowed: none", "„Fett“ ist in diesem Text nicht erlaubt. Markier die Stelle und klick oben auf „Fett“."],
] as const

it.each(reasons)("%s says %s", (file, says, reason, german) => {
  expect(readFileSync(join(import.meta.dirname, `../../src/Schema/${file}.php`), "utf8"), "The server words it differently now, so src/Reasons.ts has to follow.").toContain(says)
  expect(Reasons.inGerman(reason)).toBe(german)
})

it("leaves what nobody causes by editing to the general answer", () => {
  for (const reason of ["content[2]: must be a node with a type", "content[0]: table is not allowed here; allowed: paragraph", "content[0]: constructor is not allowed here; allowed: paragraph", "content[0]: __proto__ is not allowed here; allowed: paragraph", "ends before it starts"]) expect(Reasons.inGerman(reason)).toBeUndefined()
})
