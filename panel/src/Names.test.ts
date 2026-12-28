import { expect, it } from "vitest"
import type { Dump } from "./Dump.ts"
import { Names } from "./Names.ts"

const FORM = "md_01JFQB00000000000000000000"
const SPORT = "pg_01JFQ9ABSCHN1TTE0000000000"
const titleOf = (id: string) => ({ [FORM]: "Anmeldebogen 2027", [SPORT]: "Sport" })[id]
const downloads: Dump.ListField = {
  name: "eintraege",
  label: "Einträge",
  type: "list",
  fields: [
    { name: "datei", label: "Datei", type: "link", required: true },
    { name: "name", label: "Name", type: "text" },
    { name: "stand", label: "Stand", type: "date" },
    { name: "hinweis", label: "Hinweis", type: "text" },
  ],
}
const name = (fields: Readonly<Record<string, unknown>>) => Names.ofItem(downloads, { id: "it_1", fields }, titleOf)

it("calls an entry by its name, else by the document or Page it leads to, before a remark or a date", () => {
  expect(name({ datei: FORM, name: "Bogen für Klasse 5", stand: "2026-11-18", hinweis: "Bitte zuerst lesen" })).toBe("Bogen für Klasse 5")
  expect(name({ datei: FORM, name: null, stand: "2026-11-18", hinweis: "Bitte zuerst lesen" })).toBe("Anmeldebogen 2027")
  expect(name({ datei: `${SPORT}#se_01JFQA0HER0000000000000000`, name: null, stand: null, hinweis: null })).toBe("Sport")
  expect(name({ datei: "md_01JFQB00000000000000000009", name: null, stand: "2026-11-18", hinweis: "Bitte zuerst lesen" }), "A file that is gone names nothing.").toBe("Bitte zuerst lesen")
  expect(name({ datei: "https://www.example.org/bogen", name: null, stand: "2026-11-18", hinweis: null })).toBe("example.org/bogen")
  expect(name({ datei: null, name: null, stand: "2026-11-18", hinweis: null })).toBe("18.11.2026")
})
