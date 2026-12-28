import { expect, test } from "vitest"
import type { Api } from "./Api.ts"
import { Health } from "./Health.ts"

const report = (checks: Api.Doctor["checks"]): Api.Doctor => ({ checkedAt: "2026-01-05T07:00:00Z", backupStoredAt: "2026-01-05T03:00:00Z", checks: { php: { ok: true, version: "8.3.1" }, ...checks } })
const verdict = (checks: Api.Doctor["checks"], warnings: ReadonlyArray<Api.Warning> = []) => Health.of(report(checks), warnings).verdict

test("what the host does another way, or only slower, is no reason to call anyone", () => {
  expect(verdict({})).toBe("fine")
  expect(verdict({ flock: { ok: false, fallback: "mkdir" }, link: { ok: false, fallback: "fopen" }, cache: { ok: false }, webp: { ok: false }, upload: { ok: false, maxBytes: 64 * 1024 * 1024 } })).toBe("fine")
})

test("what puts data, the publishing or everyday files at risk is", () => {
  for (const [name, check] of Object.entries({ htaccessDeny: { ok: false }, link: { ok: false }, extensions: { ok: false }, time: { ok: false }, upload: { ok: false, maxBytes: 2 * 1024 * 1024 }, somethingNew: { ok: false, message: "Neu." } }))
    expect([name, verdict({ [name]: check })]).toEqual([name, "help"])
  expect(verdict({}, [{ code: "backupLate", message: "Seitdem kam keine mehr an." }])).toBe("help")
})

test("a check without an answer neither calls for help nor counts as fine", () => {
  expect(verdict({ cache: { ok: null, message: "Unbekannt." } })).toBe("partly")
  expect(verdict({ cache: { ok: null }, htaccessDeny: { ok: false } })).toBe("help")
})

test("a clock that is wrong is named once, though the check and the Site both say so", () => {
  expect(Health.of(report({ apacheZone: { ok: false, message: "UTC+05:00" } }), [{ code: "apacheZone", message: "UTC+05:00" }]).help).toHaveLength(1)
})

test("the text for whoever looks after the server has the check's own words and the Site's address", () => {
  const letter = Health.letter(Health.of(report({ htaccessDeny: { ok: false, message: "Der Webserver liefert Dateien aus storage/ aus." } }), []), report({}), "backstube-moewe.test")
  expect(letter).toContain("backstube-moewe.test")
  expect(letter).toContain("Der Webserver liefert Dateien aus storage/ aus.")
  expect(letter).toContain("PHP 8.3.1")
})

test("a report counts for a day", () => {
  const doctor = report({})
  expect([Health.outdated(null), Health.outdated(doctor, new Date("2026-01-06T06:00:00Z")), Health.outdated(doctor, new Date("2026-01-06T08:00:00Z"))]).toEqual([true, false, true])
})

test("a Site that knows of no backup is not fine: the panel asks, and hands over the question", () => {
  const unknown = { ...report({}), backupStoredAt: null }
  const health = Health.of(unknown, [])
  expect(health.verdict).toBe("ask")
  expect(health.help.map(({ title }) => title)).toEqual(["Von einer Sicherung ist hier nichts bekannt"])
  expect(Health.letter(health, unknown, "backstube-moewe.test")).toContain("Gibt es eine auf anderem Weg?")
  expect(Health.of({ ...report({ htaccessDeny: { ok: false } }), backupStoredAt: null }, []).verdict).toBe("help")
})
