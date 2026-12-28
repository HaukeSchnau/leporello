import { expect, test } from "vitest"
import type { Api } from "./Api.ts"
import { Beginning } from "./Beginning.ts"
import type { Dump } from "./Dump.ts"

const template = (label: string, more: Partial<Dump.Template> = {}): Dump.Template => ({ label, fields: [], ...more })
const dump: Dump.Shape = {
  sourceLanguage: "de",
  fieldTypes: {},
  languages: ["de"],
  embeds: {},
  sectionTypes: {},
  forms: {},
  tones: {},
  templates: {
    neuigkeit: template("Neuigkeit", { under: ["betrieb/aktuelles"] }),
    home: template("Startseite", { once: true }),
    seite: template("Seite"),
    kurs: template("Kurs"),
  },
}
const page = (path: string, name: string): Api.PageSummary => ({ id: `pg_${path}`, path, template: name, status: "listed", title: path, sections: [], urls: {}, translations: {} })
const pages = [
  page("home", "home"),
  page("betrieb", "seite"),
  page("betrieb/aktuelles", "seite"),
  page("betrieb/aktuelles/ausflug", "neuigkeit"),
  page("betrieb/kantine", "seite"),
  page("angebote", "seite"),
  page("angebote/backen", "kurs"),
  page("angebote/kneten", "kurs"),
]

test.each([
  ["betrieb", "seite", "betrieb"],
  ["betrieb/kantine", "seite", "betrieb"],
  ["betrieb/aktuelles", "neuigkeit", "betrieb/aktuelles"],
  ["betrieb/aktuelles/ausflug", "neuigkeit", "betrieb/aktuelles"],
  ["angebote", "kurs", "angebote"],
  ["angebote/backen", "kurs", "angebote"],
  ["home", "neuigkeit", "betrieb/aktuelles"],
  [null, "neuigkeit", "betrieb/aktuelles"],
])("a new Page asked for at %s", (at, name, under) => {
  expect(Beginning.beside(dump, pages, at)).toEqual({ template: name, under })
})

test("the cursor on a new Page: first what it needs, then the Section it starts with", () => {
  const text = { type: "text", name: "einleitung", label: "Einleitung" } as const
  const inhalt = { type: "sections", name: "inhalt", label: "Inhalt", allow: ["text"] } as const
  const start = { type: "date", name: "start", label: "Beginn", required: true } as const
  const title = { type: "text", name: "title", label: "Titel", required: true } as const
  const first = (...fields: ReadonlyArray<Dump.Field>) => Beginning.firstField(template("Seite", { fields: [title, ...fields] }))
  expect(first(text, inhalt)).toBe("einleitung")
  expect(first(text, { ...inhalt, startsWith: "text" })).toBe("inhalt")
  expect(first(text, start, { ...inhalt, startsWith: "text" })).toBe("start")
  expect(first({ ...start, default: "today" }, { ...inhalt, startsWith: "text" })).toBe("inhalt")
  expect(first(inhalt)).toBeUndefined()
})
