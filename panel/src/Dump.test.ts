import * as Schema from "effect/Schema"
import { describe, expect, it } from "vitest"
import { Dump } from "./Dump.ts"

// The Termin Template of the fixture Site's dump, with the list the panel's browser tests add.
const dump = Schema.decodeUnknownSync(Dump.Shape)({
  format: 1,
  sourceLanguage: "de",
  languages: ["de", "en"],
  embeds: {},
  fieldTypes: {},
  sectionTypes: {},
  forms: {},
  tones: {},
  templates: {
    termin: {
      label: "Termin",
      fields: [
        { name: "title", type: "text", label: "Titel", required: true, translatable: true, maxLength: 70 },
        { name: "untertitel", type: "text", label: "Untertitel", help: "Steht unter dem Titel.", maxLength: 200, multiline: true },
        { name: "raum", type: "text", label: "Raum" },
        { name: "teaser", type: "richtext", label: "Kurztext", marks: ["bold"], nodes: ["paragraph"] },
        { name: "anmeldung", type: "link", label: "Anmeldung" },
        { name: "start", type: "date", label: "Beginn", required: true, withTime: true },
        { name: "ende", type: "date", label: "Ende" },
        { name: "abgabe", type: "date", label: "Abgabe", withTime: "optional" },
        { name: "einlass", type: "time", label: "Einlass" },
        { name: "preis", type: "number", label: "Preis", decimals: 2, unit: "€" },
        { name: "plaetze", type: "number", label: "Plätze" },
        { name: "kategorie", type: "select", label: "Kategorie", options: [{ value: "kurs", label: "Kurs" }, { value: "fest", label: "Fest" }] },
        { name: "ausgebucht", type: "toggle", label: "Ausgebucht" },
        { name: "telefon", type: "tel", label: "Telefon" },
        { name: "email", type: "email", label: "E-Mail" },
        {
          name: "ablauf",
          type: "list",
          label: "Ablauf",
          fields: [
            { name: "zeit", type: "time", label: "Uhrzeit", required: true },
            { name: "schritt", type: "text", label: "Schritt", required: true },
          ],
        },
      ],
    },
  },
})
const fields = dump.templates.termin?.fields ?? []

const problem = (path: string, value: unknown) => {
  const field = Dump.fieldAt(fields, path)
  if (field === undefined || !Dump.isEditable(field)) throw new Error(`${path} is no editable Field`)
  return Dump.problem(Dump.valueSchema(field), value)
}

const item = (id: string, zeit: unknown, schritt: unknown) => ({ id, fields: { zeit, schritt } })
const ID = "it_01JFQ9AB1A0000000000000001"

describe("Dump.valueSchema", () => {
  it("accepts what the server accepts", () => {
    expect(problem("title", "ä".repeat(70))).toBeUndefined()
    expect(problem("untertitel", "Zwei\nZeilen")).toBeUndefined()
    expect(problem("raum", null)).toBeUndefined()
    for (const href of ["https://example.org/a?b#c", "mailto:kurse@example.org", "tel:+49-4298-123456", "pg_01JFQ9NEWS0000000000000000#sorten", "md_01JFQD00000000000000000000#page=2"])
      expect(problem("anmeldung", href)).toBeUndefined()
    expect(problem("start", "2028-02-29T23:59")).toBeUndefined()
    expect(problem("ende", "2027-02-14")).toBeUndefined()
    for (const either of ["2027-02-14", "2027-02-14T09:05"]) expect(problem("abgabe", either)).toBeUndefined()
    expect(problem("einlass", "09:45")).toBeUndefined()
    expect(problem("preis", 49.5)).toBeUndefined()
    expect(problem("plaetze", 12)).toBeUndefined()
    expect(problem("kategorie", null)).toBeUndefined()
    expect(problem("ausgebucht", false)).toBeUndefined()
    expect(problem("telefon", "+49 (4298) 123/456")).toBeUndefined()
    expect(problem("ablauf", [item(ID, "10:00", "Sauerteig ansetzen")])).toBeUndefined()
    expect(problem("ablauf", null)).toBeUndefined()
  })

  it("refuses what the server refuses, in German", () => {
    expect(problem("title", "ä".repeat(71))).toBe("Höchstens 70 Zeichen, jetzt 71.")
    expect(problem("title", null)).toBe("Bitte füll dieses Feld aus.")
    expect(problem("raum", "Zwei\nZeilen")).toBe("Bitte nur eine Zeile.")
    expect(problem("anmeldung", "javascript:alert(1)")).toBe("Erlaubt sind Links mit https://, http://, mailto: oder tel:.")
    expect(problem("anmeldung", "pg_01JFQ9NEWS0000000000000000#a b")).toBeDefined()
    expect(problem("start", "2027-02-29T10:00")).toBe("Bitte schreib das Datum mit Jahr, zum Beispiel 11.02.2027.")
    expect(problem("start", "2027-02-14")).toBe("Bitte gib Datum und Uhrzeit an.")
    expect(problem("ende", "2027-02-14T10:00")).toBe("Bitte gib ein Datum an.")
    expect(problem("einlass", "24:00")).toBe("Bitte gib eine Uhrzeit wie 09:45 an.")
    expect(problem("preis", "zwölf")).toBe("Bitte gib eine Zahl ein.")
    expect(problem("preis", 12.345)).toBe("Höchstens 2 Nachkommastellen.")
    expect(problem("plaetze", 1.5)).toBe("Bitte gib eine ganze Zahl ein.")
    expect(problem("kategorie", "markt")).toBe("Bitte wähl eine der Möglichkeiten.")
    expect(problem("ausgebucht", "ja")).toBeDefined()
    expect(problem("telefon", "12")).toBe("Bitte nur Ziffern, Leerzeichen und + / - ( ).")
    expect(problem("email", "kurse")).toBe("Bitte gib eine E-Mail-Adresse wie name@beispiel.de an.")
    expect(problem("ablauf", [])).toBe("Eine leere Liste wird als null gespeichert.")
    expect(problem("ablauf", [item("it_1", "10:00", "Backen")])).toBeDefined()
    expect(problem("ablauf", [item(ID, null, "Backen")])).toBeDefined()
  })

  it("finds a list item's Field by its path, and leaves Fields it doesn't edit to the server", () => {
    expect(problem(`ablauf/${ID}/zeit`, null)).toBe("Bitte füll dieses Feld aus.")
    expect(Dump.fieldAt(fields, `ablauf/${ID}/schritt`)?.label).toBe("Schritt")
    expect(Dump.fieldAt(fields, `raum/${ID}/schritt`)).toBeUndefined()
    expect(Dump.fieldAt(fields, "teaser")).toEqual({ name: "teaser", type: "richtext", label: "Kurztext", marks: ["bold"], nodes: ["paragraph"] })
  })
})
