import { describe, expect, it } from "vitest"
import type { Dump } from "./Dump.ts"
import { Lost } from "./Lost.ts"

const text = (name: string, translatable = false): Dump.Field => ({ name, label: name, type: "text", ...(translatable ? { translatable } : {}) })
const TAGE = "it_01JFQA0Z1T0000000000000000"
const NEU = "it_01JFQA0Z1T0000000000000009"
const HERO = "se_01JFQA0HER0000000000000000"
const TEXT = "se_01JFQA0TXT0000000000000000"

const known: Lost.Known = {
  fields: [text("title", true), { name: "zeiten", label: "Zeiten", type: "list", fields: [text("tage")] }, { name: "inhalt", label: "Inhalt", type: "sections", allow: ["text"] }, { name: "foto", label: "Foto", type: "other", of: "image" }],
  embeds: {},
  kit: { text: { label: "Text", variants: {}, tones: [], fields: [text("text")] } },
  languages: ["en"],
  closed: [],
}
const section = (id: string, type: string, fields: Readonly<Record<string, unknown>>) => ({ id, type, variant: null, tone: null, fields })
const live = { title: "Kurs", raum: "Backstube", zeiten: [{ id: TAGE, fields: { tage: "Mo", zeit: "7 Uhr" } }], inhalt: [section(HERO, "hero", { titel: "Brot" }), section(TEXT, "text", { text: "Hallo", rand: "breit" })] }

const sort = (entries: Readonly<Record<string, unknown>>, values: Readonly<Record<string, unknown>> = {}) => {
  const { kept, lost } = Lost.sort(known, live, { ...live, ...values }, Object.entries(entries).map(([path, value]) => ({ path, value })))
  return { kept: Object.fromEntries(kept.map(({ path, value }) => [path, value])), lost: lost.map(({ path, name, value }) => [path, name, value]) }
}

describe("Lost.sort", () => {
  it("keeps the point of a photo, which no Schema names, on the photo and on a Page that shows it", () => {
    const point = { x: 30, y: 20 }
    const file = "md_01JFQA0F0T0000000000000000"
    const onPhoto = Lost.sort({ ...known, fields: [text("title")] }, { title: "Lauf", focus: null, $media: {} }, { focus: point }, [{ path: "focus", value: point }])
    expect(onPhoto).toEqual({ kept: [{ path: "focus", value: point }], lost: [] })
    const onPage = Lost.sort(known, { ...live, foto: file }, live, [{ path: "raum", value: "Speicher" }, { path: `${file}/focus`, value: point }])
    expect(onPage.kept).toEqual([{ path: `${file}/focus`, value: point }])
    expect(sort({ focus: "Mitte" }).lost, "A Field of that name that is gone from a Page is told all the same.").toEqual([["focus", "focus", "Mitte"]])
  })

  it("takes out a Field that is gone, and leaves the rest", () => {
    expect(sort({ title: "Neu", raum: "Speicher" })).toEqual({ kept: { title: "Neu" }, lost: [["raum", "raum", "Speicher"]] })
    expect(sort({ raum: null }), "Emptied, there is nothing to tell.").toEqual({ kept: {}, lost: [] })
  })

  it("puts a list's sub-field that is gone back to what is online, and drops it from a new entry", () => {
    const zeiten = [{ id: TAGE, fields: { tage: "Di", zeit: "9 Uhr" } }, { id: NEU, fields: { tage: "Mi", zeit: null } }]
    expect(sort({ zeiten })).toEqual({ kept: { zeiten: [{ id: TAGE, fields: { tage: "Di", zeit: "7 Uhr" } }, { id: NEU, fields: { tage: "Mi" } }] }, lost: [[`zeiten/${TAGE}/zeit`, "zeit", "9 Uhr"]] })
  })

  it("leaves a list alone that holds only what is online", () => {
    const zeiten = [{ id: TAGE, fields: { tage: "Di", zeit: "7 Uhr" } }]
    expect(sort({ zeiten })).toEqual({ kept: { zeiten }, lost: [] })
  })

  it("takes out what is in a Section whose type is gone, a whole new one, and a Field that left a type", () => {
    const added = section("se_01JFQA0HER0000000000000009", "hero", { titel: "Zweites" })
    const paths = { [`inhalt/${HERO}/titel`]: "Kuchen", [`inhalt/${HERO}/$tone`]: "hell", [`inhalt/${added.id}`]: added, [`inhalt/${TEXT}/rand`]: "schmal", [`inhalt/${TEXT}/text`]: "Moin" }
    expect(sort(paths, { inhalt: [...live.inhalt, added] })).toEqual({
      kept: { [`inhalt/${TEXT}/text`]: "Moin" },
      lost: [
        [`inhalt/${HERO}/titel`, "titel", "Kuchen"],
        [`inhalt/${added.id}`, "hero", added],
        [`inhalt/${TEXT}/rand`, "rand", "schmal"],
      ],
    })
  })

  it("takes out a Translation of a Field or into a language that is gone", () => {
    expect(sort({ "en:title": { value: "Course" }, "en:raum": { value: "Loft" }, "fr:title": { value: "Cours" }, "fr:$slug": { value: "cours" } })).toEqual({
      kept: { "en:title": { value: "Course" } },
      lost: [
        ["en:raum", "raum (en)", "Loft"],
        ["fr:title", "title (fr)", "Cours"],
        ["fr:$slug", "Adresse (fr)", "cours"],
      ],
    })
  })

  it("takes out a value its Field can't show since an update made it another kind, and puts back what is online", () => {
    expect(sort({ zeiten: "Mo bis Fr, 7 Uhr", [`inhalt/${TEXT}/text`]: [{ id: NEU, fields: {} }] })).toEqual({
      kept: { zeiten: live.zeiten, [`inhalt/${TEXT}/text`]: "Hallo" },
      lost: [
        ["zeiten", "Zeiten", "Mo bis Fr, 7 Uhr"],
        [`inhalt/${TEXT}/text`, "text", [{ id: NEU, fields: {} }]],
      ],
    })
    expect(sort({ inhalt: "Alles neu" }).lost).toEqual([["inhalt", "Inhalt", "Alles neu"]])
  })

  it("leaves a photo's description when the Field that showed the photo is gone: it is the draft of the photo", () => {
    const file = "md_01JFQB00000000000000000000"
    expect(sort({ titelbild: file, [`${file}/alt`]: "Der Hafen" })).toEqual({ kept: { [`${file}/alt`]: "Der Hafen" }, lost: [["titelbild", "titelbild", file]] })
    expect(sort({ raum: "Speicher", foto: file, [`${file}/alt`]: "Der Hafen" }).kept).toEqual({ foto: file, [`${file}/alt`]: "Der Hafen" })
  })

  it("takes out what is said about a photo that is somebody else's by now, and tells the words of it", () => {
    const [closed, open] = ["md_01JFQB00000000000000000000", "md_01JFQB0FEN0000000000000000"]
    const entries = Object.entries({ [`${closed}/alt`]: "Der Hafen", [`${closed}/focus`]: { x: 30, y: 20 }, [`${closed}/en:alt`]: { value: "The harbour", source: "x" }, [`${closed}/$media`]: null, [`${open}/alt`]: "Der Ofen" }).map(([path, value]) => ({ path, value }))
    expect(Lost.sort({ ...known, closed: [closed] }, live, live, entries)).toEqual({
      kept: [{ path: `${closed}/$media`, value: null }, { path: `${open}/alt`, value: "Der Ofen" }],
      lost: [
        { path: `${closed}/alt`, name: "Beschreibung des Bildes", value: "Der Hafen" },
        { path: `${closed}/en:alt`, name: "Beschreibung des Bildes (en)", value: "The harbour" },
      ],
    })
  })
})
