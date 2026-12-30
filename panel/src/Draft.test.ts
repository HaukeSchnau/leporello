import { describe, expect, it } from "vitest"
import { Draft } from "./Draft.ts"
import { Sections } from "./Sections.ts"

const fresh = () => Draft.make({ keys: ["title", "raum"], live: { title: "Brotbackkurs", raum: null }, changeSet: null })
const valid = () => true
const SET = "cs_01JFQC0A1T0000000000000001"

describe("Draft", () => {
  it("names a photo that only this tab put on the Page, also when its description is on the server", () => {
    const [photo, other] = ["md_01JFQB00000000000000000000", "md_01JFQB0FEN0000000000000000"]
    const alt = Draft.otherKey(photo, "alt")
    const draft = Draft.make({ keys: ["bild", alt], live: { bild: other, [alt]: "Ein Laib Brot" }, changeSet: null })
    expect([...Draft.unsavedFiles(draft)]).toEqual([])
    expect([...Draft.unsavedFiles(Draft.edit(Draft.edit(draft, "bild", photo), alt, "Zwei Laibe"))]).toEqual([photo])
    expect([...Draft.unsavedFiles(Draft.edit(Draft.make({ keys: ["bild", alt], live: { bild: photo, [alt]: null }, changeSet: null }), alt, "Zwei Laibe"))], "It is there already.").toEqual([])
  })

  it("counts Field changes, not edits, and steps back through them", () => {
    let draft = fresh()
    draft = Draft.settle(Draft.edit(draft, "title", "Brotbackkurs am"))
    draft = Draft.settle(Draft.edit(draft, "title", "Brotbackkurs am Hafen"))
    draft = Draft.settle(Draft.edit(draft, "raum", "Backstube"))
    expect(Draft.count(draft)).toBe(2)

    draft = Draft.undo(draft)
    expect(draft.values).toEqual({ title: "Brotbackkurs am Hafen", raum: null })
    expect(Draft.count(draft)).toBe(1)
    draft = Draft.undo(draft)
    expect(draft.values.title).toBe("Brotbackkurs am")
    draft = Draft.undo(draft)
    expect(draft.values.title).toBe("Brotbackkurs")
    expect(Draft.count(draft)).toBe(0)
    expect(Draft.canUndo(draft)).toBe(false)
  })

  it("keeps typing in one Field as one step until it settles", () => {
    let draft = fresh()
    for (const value of ["B", "Br", "Bro"]) draft = Draft.edit(draft, "raum", value)
    expect(draft.steps).toHaveLength(1)
    expect(Draft.undo(draft).values.raum).toBeNull()
  })

  it("keeps what arrives of one batch in one step, under later edits and in the steps taken back", () => {
    const add = (name: string) => (value: unknown) => [value, name].filter((part) => part !== null).join(" ")
    const without = (value: unknown) => value
    let draft = Draft.join(fresh(), "batch", "raum", add("Eins"), without)
    draft = Draft.settle(Draft.edit(draft, "raum", "Eins, am Hafen"))
    draft = Draft.join(Draft.undo(draft), "batch", "raum", add("Zwei"), without)
    expect(draft.values.raum).toBe("Eins Zwei")
    expect(Draft.redo(draft).values.raum).toBe("Eins, am Hafen Zwei")

    expect(Draft.lastBatch(draft)).toBe("batch")
    const back = Draft.undo(draft)
    expect(back.values.raum).toBeNull()
    expect(Draft.canUndo(back)).toBe(false)
    expect(Draft.redo(back).values.raum).toBe("Eins Zwei")
  })

  it("drops a Field typed back to its before out of the count", () => {
    const draft = Draft.edit(Draft.edit(fresh(), "title", "Brot"), "title", "Brotbackkurs")
    expect(Draft.count(draft)).toBe(0)
    expect(Draft.request(draft, valid)).toBeNull()
  })

  it("names every draft the server showed it together, each at its rev", () => {
    const changeSet = { id: SET, rev: 2, with: { cs_01JFQC0PH0T0000000000000000: 5 }, changes: [{ field: "title", before: "Brotbackkurs", after: "Brotbackkurs am Hafen" }] }
    const draft = Draft.make({ keys: ["title"], live: { title: "Brotbackkurs" }, changeSet })

    expect(Draft.seen(draft)).toEqual({ changeSet: SET, rev: 2, with: { cs_01JFQC0PH0T0000000000000000: 5 } })
    expect(Draft.request(Draft.edit(draft, "title", "Kurs"), valid)?.with).toEqual({ cs_01JFQC0PH0T0000000000000000: 5 })
    expect(Draft.seen(Draft.saved(draft, { id: SET, rev: 3, changes: [] }))).toEqual({ changeSet: SET, rev: 3, with: {} })
  })

  it("holds for a press what the form shows, and notices a word about a photo that an answer brings", () => {
    const photo = "md_01JFQB00000000000000000000"
    const words = Draft.otherKey(photo, "alt")
    const other = "md_01JFQC00000000000000000000"
    // The Page showed another photo. The person picks the first one again, which they have begun to describe elsewhere.
    const opened = Draft.make({ keys: ["title", "bild", words], live: { title: "Brotbackkurs", bild: photo, [words]: "Ein Laib Brot" }, changeSet: { id: SET, rev: 1, changes: [{ field: "bild", before: photo, after: other }] } })
    const draft = Draft.settle(Draft.edit(opened, "bild", photo))
    const sent = Draft.request(draft, valid)
    const answer = { id: "cs_01JFQC0PH0T0000000000000000", rev: 1, changes: [{ page: photo, field: "alt", before: "Ein Laib Brot", after: "Noch nicht fertig" }] }

    expect(sent).not.toBeNull()
    if (sent === null) return
    expect(Draft.heardOf(draft, answer, sent)).toBe(true)
    const heard = Draft.saved(draft, answer, sent)
    expect(heard.values[words]).toBe("Ein Laib Brot")
    expect(Draft.held(heard).changes.filter((change) => change.page === photo)).toEqual([])
    expect(Draft.heardOf(Draft.make({ keys: ["title", "bild", words], live: { title: "Brotbackkurs", bild: photo, [words]: "Ein Laib Brot" }, changeSet: answer }), answer, { ...sent, changes: [] })).toBe(false)
  })

  it("sends every Field change with the set and rev it last saw, and nothing once saved", () => {
    const draft = Draft.edit(fresh(), "raum", "Backstube")
    expect(Draft.request(draft, valid)).toEqual({ changeSet: null, rev: 0, with: {}, changes: [{ field: "raum", before: null, after: "Backstube" }] })

    const saved = Draft.saved(draft, { id: SET, rev: 1, changes: [{ field: "raum", before: null, after: "Backstube" }] })
    expect(Draft.request(saved, valid)).toBeNull()
    expect(Draft.request(Draft.undo(saved), valid)).toEqual({ changeSet: SET, rev: 1, with: {}, changes: [] })
  })

  it("never sends a value its schema rejects, but keeps the last one the server saved", () => {
    let draft = Draft.edit(fresh(), "title", "Brotbackkurs am Hafen")
    draft = Draft.saved(draft, { id: SET, rev: 1, changes: [{ field: "title", before: "Brotbackkurs", after: "Brotbackkurs am Hafen" }] })
    draft = Draft.edit(Draft.edit(draft, "title", "x".repeat(71)), "raum", "Backstube")
    const isValid = (path: string, value: unknown) => !(path === "title" && value === "x".repeat(71))

    expect(Draft.request(draft, isValid)?.changes).toEqual([
      { field: "title", before: "Brotbackkurs", after: "Brotbackkurs am Hafen" },
      { field: "raum", before: null, after: "Backstube" },
    ])
  })

  it("sends of a photo's words only what the person changed since the server last answered", () => {
    const PHOTO = "md_01JFQB00000000000000000000"
    const alt = Draft.otherKey(PHOTO, "alt")
    const held = [
      { page: PHOTO, field: "alt", before: "Ein Laib Brot", after: "Ein dunkler Laib" },
      { page: PHOTO, field: "caption", before: null, after: "Frisch aus dem Ofen" },
    ]
    let draft = Draft.make({ keys: ["title", "bild", alt], live: { title: "Brotbackkurs", bild: PHOTO, [alt]: "Ein Laib Brot" }, changeSet: { id: SET, rev: 2, changes: held } })
    expect(Draft.count(draft)).toBe(2)
    expect(Draft.request(draft, valid)).toBeNull()

    // Another tab may have written about the photo since, so what this one never touched stays unsaid.
    draft = Draft.settle(Draft.edit(draft, "title", "Kurs am Deich"))
    expect(Draft.request(draft, valid)?.changes).toEqual([{ field: "title", before: "Brotbackkurs", after: "Kurs am Deich" }])

    draft = Draft.settle(Draft.edit(draft, alt, "Ein heller Laib"))
    expect(Draft.request(draft, valid)?.changes.filter((change) => change.page === PHOTO)).toEqual([{ page: PHOTO, field: "alt", before: "Ein Laib Brot", after: "Ein heller Laib" }])

    // Typed back to what is online, it goes out once more, which takes it out of the draft of the photo.
    draft = Draft.settle(Draft.edit(draft, alt, "Ein Laib Brot"))
    expect(Draft.request(draft, valid)?.changes.filter((change) => change.page === PHOTO)).toEqual([{ page: PHOTO, field: "alt", before: "Ein Laib Brot", after: "Ein Laib Brot" }])
    expect(Draft.count(draft)).toBe(2)

    // What an autosave still on its way said goes out again as it is now.
    draft = Draft.settle(Draft.edit(draft, alt, "Ein dunkler Laib"))
    const unheard = [{ page: PHOTO, field: "alt", before: "Ein Laib Brot", after: "Ein heller Laib" }]
    expect(Draft.request(draft, valid, unheard)?.changes.filter((change) => change.page === PHOTO)).toEqual([{ page: PHOTO, field: "alt", before: "Ein Laib Brot", after: "Ein dunkler Laib" }])

    // A photo the Page shows no more is none of its business.
    draft = Draft.settle(Draft.edit(Draft.edit(draft, alt, "Ein heller Laib"), "bild", null))
    expect(Draft.request(draft, valid)?.changes.some((change) => change.page === PHOTO)).toBe(false)
    expect(Object.keys(Draft.unsaved(draft).values), "Nor is it missed: the draft of the photo keeps it.").toEqual(["title", "bild"])
  })

  it("opens a saved set with its values and sends back the changes it doesn't edit", () => {
    const changeSet = {
      id: SET,
      rev: 3,
      changes: [
        { field: "title", before: "Brotbackkurs", after: "Brotbackkurs am Hafen" },
        { field: "title", lang: "en", before: null, after: { value: "Bread course", source: "Brotbackkurs" } },
      ],
    }
    const draft = Draft.make({ keys: ["title", "raum"], live: { title: "Brotbackkurs", raum: null }, changeSet })

    expect(draft.values.title).toBe("Brotbackkurs am Hafen")
    expect(Draft.count(draft)).toBe(2)
    expect(Draft.request(Draft.undo(Draft.edit(draft, "raum", "x")), valid)).toBeNull()
    expect(Draft.request(Draft.edit(draft, "raum", "Backstube"), valid)).toEqual({
      changeSet: SET,
      rev: 3,
      with: {},
      changes: [
        { field: "title", before: "Brotbackkurs", after: "Brotbackkurs am Hafen" },
        { field: "raum", before: null, after: "Backstube" },
        { field: "title", lang: "en", before: null, after: { value: "Bread course", source: "Brotbackkurs" } },
      ],
    })
  })

  it("redoes what undo took back, until the next edit", () => {
    let draft = Draft.settle(Draft.edit(fresh(), "title", "Brotbackkurs am Hafen"))
    draft = Draft.settle(Draft.edit(draft, "raum", "Hafenspeicher"))
    draft = Draft.undo(Draft.undo(draft))
    expect(draft.values).toEqual({ title: "Brotbackkurs", raum: null })

    draft = Draft.redo(draft)
    expect(draft.values).toEqual({ title: "Brotbackkurs am Hafen", raum: null })
    expect(Draft.canRedo(draft)).toBe(true)
    draft = Draft.redo(draft)
    expect(draft.values.raum).toBe("Hafenspeicher")
    expect(Draft.canRedo(draft)).toBe(false)

    const edited = Draft.edit(Draft.undo(draft), "raum", "Keller")
    expect(Draft.canRedo(edited)).toBe(false)
  })

  it("rebases a resolved Field onto the live value, and keeping theirs drops it out", () => {
    const draft = Draft.settle(Draft.edit(Draft.settle(Draft.edit(fresh(), "title", "Brotbackkurs am Hafen")), "raum", "Hafenspeicher"))

    const mine = Draft.resolved(draft, [{ key: "title", keep: "mine", now: "Brotbackkurs (ausgebucht)" }])
    expect(mine.before.title).toBe("Brotbackkurs (ausgebucht)")
    expect(mine.values.title).toBe("Brotbackkurs am Hafen")
    expect(mine.steps.map((step) => Object.keys(step.values))).toEqual([["raum"]])

    const theirs = Draft.resolved(draft, [{ key: "title", keep: "theirs", now: "Brotbackkurs (ausgebucht)" }])
    expect(theirs.values.title).toBe("Brotbackkurs (ausgebucht)")
    expect(Draft.count(theirs)).toBe(1)
  })

  it("keeps what the server doesn't hold yet, and restores it as one undo step", () => {
    let draft = Draft.edit(fresh(), "title", "Brotbackkurs am Hafen")
    draft = Draft.saved(draft, { id: SET, rev: 1, changes: [{ field: "title", before: "Brotbackkurs", after: "Brotbackkurs am Hafen" }] })
    expect(Draft.unsaved(draft).values).toEqual({})
    draft = Draft.edit(draft, "raum", "Hafenspeicher")
    expect(Draft.unsaved(draft)).toEqual({ before: { raum: null }, saved: {}, values: { raum: "Hafenspeicher" } })

    const reopened = Draft.restored(Draft.make({ keys: ["title", "raum"], live: { title: "Brotbackkurs", raum: null }, changeSet: null }), { before: { raum: null, gone: 0 }, saved: {}, values: { raum: "Hafenspeicher", gone: 1 } })
    expect(reopened.values).toEqual({ title: "Brotbackkurs", raum: "Hafenspeicher" })
    expect(Draft.undo(reopened).values.raum).toBeNull()
  })

  it("restores an edit with the value it was made on, so one a colleague published over conflicts", () => {
    const kept = Draft.unsaved(Draft.edit(fresh(), "title", "Brotbackkurs am Hafen"))
    const open = (title: string) => Draft.make({ keys: ["title", "raum"], live: { title, raum: null }, changeSet: null })

    const moved = Draft.restored(open("Brotbackkurs (ausgebucht)"), kept)
    expect(Draft.request(moved, valid)?.changes).toEqual([{ field: "title", before: "Brotbackkurs", after: "Brotbackkurs am Hafen" }])
    expect(Draft.canUndo(moved), "The conflict decides, not an undo step.").toBe(false)

    // The colleague published the same, or the edit went back to where it began: nothing is left of it.
    const live = open("Brotbackkurs am Hafen")
    expect(Draft.restored(live, kept)).toBe(live)
    const other = open("Brotbackkurs (ausgebucht)")
    expect(Draft.restored(other, { before: { title: "Brotbackkurs" }, saved: {}, values: { title: "Brotbackkurs" } })).toBe(other)
  })

  it("restores the word that a Translation still fits, which leaves its text as it was", () => {
    const stale = { value: "Bread class", source: "old" }
    const open = () => Draft.make({ keys: ["en:title"], live: { "en:title": stale }, changeSet: null })
    const kept = Draft.unsaved(Draft.edit(open(), "en:title", { value: "Bread class" }))
    expect(Draft.request(Draft.restored(open(), kept), valid)?.changes).toEqual([{ field: "title", lang: "en", before: stale, after: { value: "Bread class" } }])
  })

  it("takes what a Publish put online as the live values under what was typed since", () => {
    const english = { value: "Bread class", source: "old" }
    let draft = Draft.make({ keys: ["title", "en:title"], live: { title: "Brotbackkurs" }, changeSet: null })
    draft = Draft.edit(Draft.edit(draft, "title", "Brotbackkurs am Hafen"), "en:title", english)
    draft = Draft.saved(draft, {
      id: SET,
      rev: 1,
      changes: [
        { field: "title", before: "Brotbackkurs", after: "Brotbackkurs am Hafen" },
        { field: "title", lang: "en", before: null, after: english },
      ],
    })
    const typed = Draft.edit(Draft.edit(draft, "title", "Brotbackkurs am Deich"), "en:title", { value: "Baking class" })

    const kept = Draft.unsaved(Draft.published(typed, draft))
    expect(kept.before).toEqual({ title: "Brotbackkurs am Hafen", "en:title": english })
    // Publish gave the Translation the source it went live with, which is no colleague's edit.
    const live = { title: "Brotbackkurs am Hafen", "en:title": { value: "Bread class", source: "new" } }
    const reopened = Draft.restored(Draft.make({ keys: ["title", "en:title"], live, changeSet: null }), kept)
    expect(Draft.request(reopened, valid)?.changes.map((change) => change.before)).toEqual([live.title, live["en:title"]])
  })

  it("deletes the Page as one step that sends $page and $path alone, and undo brings the edits back", () => {
    const page = { id: "pg_01JFQ9K0NTAKT0000000000000", fields: { title: "Kontakt" } }
    let draft = Draft.make({ keys: ["title", "$path", "$page"], live: { title: "Kontakt", $path: "kontakt", $page: page }, changeSet: null })
    draft = Draft.settle(Draft.edit(draft, "title", "Kontakt und Anfahrt"))
    draft = Draft.editAll(draft, { $page: null, $path: null })

    expect(Draft.deletes(draft)).toBe(true)
    expect(Draft.count(draft)).toBe(2)
    expect(Draft.request(draft, valid)?.changes).toEqual([
      { field: "$path", before: "kontakt", after: null },
      { field: "$page", before: page, after: null },
    ])
    draft = Draft.undo(draft)
    expect(Draft.request(draft, valid)?.changes).toEqual([{ field: "title", before: "Kontakt", after: "Kontakt und Anfahrt" }])
  })

  it("adopts a value the server normalised, such as a slug it gave a source", () => {
    let draft = Draft.make({ keys: ["en:$slug"], live: {}, changeSet: null })
    draft = Draft.edit(draft, "en:$slug", { value: "contact" })
    const sent = Draft.request(draft, valid)
    expect(sent?.changes).toEqual([{ field: "$slug", lang: "en", before: null, after: { value: "contact" } }])

    draft = Draft.saved(draft, { id: SET, rev: 1, changes: [{ field: "$slug", lang: "en", before: null, after: { value: "contact", source: "0123456789abcdef" } }] }, sent ?? undefined)
    expect(draft.values["en:$slug"]).toEqual({ value: "contact", source: "0123456789abcdef" })
    expect(Draft.request(draft, valid)).toBeNull()
  })

  it("undoes and redoes a deletion as one step over $page and $path, and resolves a moved $path like any key", () => {
    const page = { id: "pg_01JFQ9K0NTAKT0000000000000", fields: { title: "Kontakt" } }
    let draft = Draft.make({ keys: ["title", "$path", "$page"], live: { title: "Kontakt", $path: "kontakt", $page: page }, changeSet: null })
    draft = Draft.editAll(draft, { $page: null, $path: null })
    draft = Draft.undo(draft)
    expect([draft.values.$page, draft.values.$path]).toEqual([page, "kontakt"])
    draft = Draft.redo(draft)
    expect([draft.values.$page, draft.values.$path, Draft.deletes(draft)]).toEqual([null, null, true])

    let moving = Draft.settle(Draft.edit(Draft.make({ keys: ["$path"], live: { $path: "termine/brotbackkurs" }, changeSet: null }), "$path", "kontakt/brotbackkurs"))
    moving = Draft.resolved(moving, [{ key: "$path", keep: "mine", now: "termine/backkurs" }])
    expect(Draft.request(moving, valid)?.changes).toEqual([{ field: "$path", before: "termine/backkurs", after: "kontakt/brotbackkurs" }])
    expect(moving.before.$path).toBe("termine/backkurs")
    expect(Draft.canUndo(moving)).toBe(false)
  })

  describe("a sections Field", () => {
    const hero = { id: "se_01JFQA0HER0000000000000000", type: "hero", variant: "geteilt", tone: "dunkel", fields: { titel: "Brot vom Hafen", bild: null } }
    const zeiten = { id: "se_01JFQA0ZTS0000000000000000", type: "oeffnungszeiten", variant: "tabelle", tone: "hell", fields: { titel: "Öffnungszeiten", zeiten: null } }
    const neu = { id: "se_01JFQZNEW00000000000000000", type: "text", variant: "normal", tone: "hell", fields: { text: null } }
    const english = { value: "Opening hours", source: "x" }
    const titel = `en:inhalt/${zeiten.id}/titel`
    const stack = (changeSet: Draft.ChangeSet | null = null) =>
      Draft.make({ keys: ["title", "inhalt", titel], live: { title: "Über die Backstube", inhalt: [hero, zeiten], [titel]: english }, changeSet, stacks: ["inhalt"] })
    const sent = (draft: Draft) => Draft.request(draft, valid)?.changes

    it("adds a Section last as the whole Section alone, as propose_change does, and anywhere else with the order", () => {
      expect(sent(Draft.edit(stack(), "inhalt", [hero, zeiten, neu]))).toEqual([{ field: `inhalt/${neu.id}`, before: null, after: neu }])
      expect(sent(Draft.edit(stack(), "inhalt", [neu, hero, zeiten]))).toEqual([
        { field: `inhalt/${neu.id}`, before: null, after: neu },
        { field: "inhalt/$order", before: [hero.id, zeiten.id], after: [neu.id, hero.id, zeiten.id] },
      ])
    })

    it("changes a Field inside a Section by its path, and a move by the order alone", () => {
      const draft = Draft.edit(stack(), "inhalt", [{ ...zeiten, fields: { ...zeiten.fields, titel: "Zeiten" } }, hero])
      expect(sent(draft)).toEqual([
        { field: `inhalt/${zeiten.id}/titel`, before: "Öffnungszeiten", after: "Zeiten" },
        { field: "inhalt/$order", before: [hero.id, zeiten.id], after: [zeiten.id, hero.id] },
      ])
      expect(Draft.count(draft)).toBe(2)
    })

    it("takes the Translations inside a Section along when it goes, and leaves them when it comes back", () => {
      const removed = Draft.settle(Draft.edit(stack(), "inhalt", [hero]))
      expect(sent(removed)).toEqual([
        { field: `inhalt/${zeiten.id}`, before: zeiten, after: null },
        { field: `inhalt/${zeiten.id}/titel`, lang: "en", before: english, after: null },
      ])
      const answered = Draft.saved(removed, {
        id: SET,
        rev: 1,
        changes: [
          { field: `inhalt/${zeiten.id}`, before: zeiten, after: null },
          { field: `inhalt/${zeiten.id}/titel`, lang: "en", before: english, after: null },
        ],
      })
      expect(Draft.request(answered, valid)).toBeNull()
      expect(Draft.unsaved(answered).values).toEqual({})
      expect(sent(Draft.undo(answered))).toEqual([])
    })

    it("takes the Translations inside a list item along when it goes, live and drafted, also after the Page opens again", () => {
      const item = { id: "it_01JFQA0Z1T0000000000000000", fields: { tage: "Mo–Fr" } }
      const [live, drafted] = [`en:ablauf/${item.id}/tage`, `en:ablauf/${item.id}/zeit`]
      const open = (changeSet: Draft.ChangeSet | null) => Draft.make({ keys: ["ablauf", live, drafted], live: { ablauf: [item], [live]: { value: "Mon–Fri", source: "x" } }, changeSet })
      const translated = Draft.settle(Draft.edit(open(null), drafted, { value: "7am" }))
      const removed = Draft.settle(Draft.edit(translated, "ablauf", null))

      expect(sent(removed)).toEqual([
        { field: "ablauf", before: [item], after: null },
        { field: `ablauf/${item.id}/tage`, lang: "en", before: { value: "Mon–Fri", source: "x" }, after: null },
      ])
      expect(sent(Draft.undo(removed))).toEqual([{ field: `ablauf/${item.id}/zeit`, lang: "en", before: null, after: { value: "7am" } }])

      const reopened = open({
        id: SET,
        rev: 1,
        changes: [
          { field: "ablauf", before: [item], after: null },
          { field: `ablauf/${item.id}/tage`, lang: "en", before: { value: "Mon–Fri", source: "x" }, after: null },
        ],
      })
      expect(Draft.request(reopened, valid)).toBeNull()
      expect(Draft.unsaved(reopened).values).toEqual({})
      // Keeping a colleague's list brings the item back, and its English with it.
      const kept = Draft.resolved(reopened, [{ key: "ablauf", keep: "theirs", now: [item] }])
      expect(Draft.count(kept)).toBe(0)
    })

    it("rebases every undo and redo step onto what was decided for a path inside the stack", () => {
      const at = `inhalt/${hero.id}/titel`
      const titled = (titel: string, tone = "dunkel") => [{ ...hero, tone, fields: { ...hero.fields, titel } }, zeiten]
      let draft = stack()
      for (const value of [titled("Meine"), titled("Meine", "hell")]) draft = Draft.settle(Draft.edit(draft, "inhalt", value))
      draft = Draft.undo(draft)

      for (const [keep, titel] of [["theirs", "Ihre"], ["mine", "Meine"]] as const) {
        const decided = Draft.resolved(draft, [{ key: at, keep, now: "Ihre" }])
        expect(decided.values.inhalt).toEqual(titled(titel))
        expect(Draft.canUndo(decided), "The heading's own step has nothing left to take back.").toBe(false)
        expect(Draft.redo(decided).values.inhalt).toEqual(titled(titel, "hell"))
        expect(Draft.undo(Draft.redo(decided)).values.inhalt).toEqual(titled(titel))
      }
    })

    it("keeps a colleague's order around a Section the draft added, also when that is undone", () => {
      let draft = Draft.settle(Draft.edit(stack(), "inhalt", [zeiten, hero]))
      draft = Draft.settle(Draft.edit(draft, "inhalt", [zeiten, hero, neu]))
      const decided = Draft.resolved(draft, [{ key: "inhalt/$order", keep: "theirs", now: [hero.id, zeiten.id] }])
      expect(decided.values.inhalt).toEqual([hero, zeiten, neu])
      expect(Draft.undo(decided).values.inhalt).toEqual([hero, zeiten])
    })

    it("puts a Section back where the live Site has it when the colleague's edit of it is kept", () => {
      const removed = Draft.settle(Draft.edit(stack(), "inhalt", [zeiten]))
      const edited = { ...hero, fields: { ...hero.fields, titel: "Ihre" } }
      const decided = Draft.resolved(removed, [{ key: `inhalt/${hero.id}`, keep: "theirs", now: edited }])
      expect(decided.values.inhalt).toEqual([edited, zeiten])
      expect(Draft.canUndo(decided)).toBe(false)
    })

    it("restores only what was edited in the stack, onto the Sections as they are now", () => {
      const kept = Draft.unsaved(Draft.edit(stack(), "inhalt", [zeiten, { ...hero, fields: { ...hero.fields, titel: "Brot vom Watt" } }]))
      const open = (inhalt: ReadonlyArray<Sections.Section>) => Draft.make({ keys: ["inhalt"], live: { inhalt }, changeSet: null, stacks: ["inhalt"] })

      // A colleague changed another Section and added one: both stay, and nothing conflicts.
      const theirs = { ...zeiten, fields: { ...zeiten.fields, titel: "Geöffnet" } }
      expect(sent(Draft.restored(open([hero, theirs, neu]), kept))).toEqual([
        { field: `inhalt/${hero.id}/titel`, before: "Brot vom Hafen", after: "Brot vom Watt" },
        { field: "inhalt/$order", before: [hero.id, zeiten.id, neu.id], after: [zeiten.id, hero.id, neu.id] },
      ])
      // They changed the same heading: the edit names the one it was made on.
      const both = Draft.restored(open([{ ...hero, fields: { ...hero.fields, titel: "Brot vom Deich" } }, zeiten]), kept)
      expect(sent(both)?.[0]).toEqual({ field: `inhalt/${hero.id}/titel`, before: "Brot vom Hafen", after: "Brot vom Watt" })
      // They removed the Section: the text comes back in it, for the person to see.
      const gone = Draft.restored(open([zeiten]), kept)
      expect(Sections.read("inhalt", gone.values.inhalt, `inhalt/${hero.id}/titel`)).toBe("Brot vom Watt")
    })

    it("names the places where a copy differs from what another tab saved, and leaves that tab's Sections alone", () => {
      const copy = Draft.unsaved(Draft.edit(stack(), "inhalt", [{ ...hero, fields: { ...hero.fields, titel: "Brot vom Watt" } }, zeiten]))
      const now = stack({ id: SET, rev: 1, changes: [{ field: `inhalt/${zeiten.id}/titel`, before: "Öffnungszeiten", after: "Geöffnet" }] })
      const mine = Draft.restored(now, copy)
      expect(Draft.differences(now, mine)).toEqual([{ field: `inhalt/${hero.id}/titel`, now: "Brot vom Hafen", mine: "Brot vom Watt" }])
      expect(Draft.differences(now, now)).toEqual([])
      expect(sent(mine)).toEqual([
        { field: `inhalt/${hero.id}/titel`, before: "Brot vom Hafen", after: "Brot vom Watt" },
        { field: `inhalt/${zeiten.id}/titel`, before: "Öffnungszeiten", after: "Geöffnet" },
      ])
    })

    it("restores only what was edited since the last save, also an edit back to the live value", () => {
      const change = (after: string) => ({ field: `inhalt/${zeiten.id}/titel`, before: "Öffnungszeiten", after })
      const held = stack({ id: SET, rev: 1, changes: [change("Zeiten")] })
      const other = stack({ id: SET, rev: 2, changes: [change("Geöffnet")] })
      const edited = Draft.unsaved(Draft.edit(held, "inhalt", [{ ...hero, fields: { ...hero.fields, titel: "Brot vom Watt" } }, { ...zeiten, fields: { ...zeiten.fields, titel: "Zeiten" } }]))
      expect(Draft.differences(other, Draft.restored(other, edited)).map(({ field }) => field)).toEqual([`inhalt/${hero.id}/titel`])
      const back = Draft.unsaved(Draft.edit(held, "inhalt", [hero, zeiten]))
      expect(sent(Draft.restored(held, back))).toEqual([])
    })

    it("composes the set's paths into the stack when the Page opens again", () => {
      const draft = stack({
        id: SET,
        rev: 3,
        changes: [
          { field: "inhalt/$order", before: [hero.id, zeiten.id], after: [neu.id, zeiten.id, hero.id] },
          { field: `inhalt/${neu.id}`, before: null, after: neu },
          { field: `inhalt/${hero.id}/titel`, before: "Brot vom Hafen", after: "Brot vom Deich" },
        ],
      })
      expect(draft.values.inhalt).toEqual([neu, zeiten, { ...hero, fields: { ...hero.fields, titel: "Brot vom Deich" } }])
      expect(draft.before.inhalt).toEqual([hero, zeiten])
      expect(Draft.count(draft)).toBe(3)
      expect(Draft.request(draft, valid)).toBeNull()
    })
  })

  it("counts and sends the Section a new Page starts with only once someone wrote in it", () => {
    const first: Sections.Section = { id: "se_01JFQC0A1T0000000000000001", type: "text", variant: null, tone: null, fields: { text: null } }
    const written = { ...first, fields: { text: "Im März fahren wir." } }
    const other = { ...first, id: "se_01JFQC0A1T0000000000000002", fields: { text: "Danach." } }
    const page = Draft.begin(Draft.make({ keys: ["title", "inhalt"], live: {}, changeSet: null, stacks: ["inhalt"] }), { inhalt: first })
    expect(page.values.inhalt).toEqual([first])
    expect(Draft.canUndo(page)).toBe(false)
    expect(Draft.count(page)).toBe(0)
    expect(Draft.unsaved(page).values).toEqual({})
    expect(Draft.request(page, valid)).toBeNull()

    const beside = Draft.edit(page, "inhalt", [first, other])
    expect(Draft.request(beside, valid)?.changes.map((change) => change.field)).toEqual([`inhalt/${other.id}`])
    expect(Draft.unsaved(beside).values).toEqual({ inhalt: [other] })
    expect(Draft.request(Draft.edit(page, "inhalt", [written]), valid)?.changes).toEqual([{ field: `inhalt/${first.id}`, before: null, after: written }])
  })
})

