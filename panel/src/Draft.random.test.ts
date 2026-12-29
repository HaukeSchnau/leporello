import { describe, expect, it } from "vitest"
import { Draft } from "./Draft.ts"

// The panel's own bookkeeping, at random: one person with two tabs on a Page that shows a photo, and a third tab that
// writes about the photo elsewhere, against a server of a few lines. Each tab is a Draft and what the browser kept of
// it. Two things must hold whatever they do: nothing is saved over a word the form did not show when the person
// typed there, and nothing goes online about the photo but what the form shows.

const PHOTO = "md_01JFQB00000000000000000000"
const ALT = Draft.otherKey(PHOTO, "alt")
const KEYS = ["title", "bild", ALT]

type Change = Draft.ChangeSet["changes"][number]
interface Part {
  readonly id: string
  readonly rev: number
  readonly changes: ReadonlyArray<Change>
}

/** The one random number generator of a run (mulberry32), so a seed that fails comes back. */
const random = (seed: number) => () => {
  seed = (seed + 0x6d2b79f5) | 0
  let t = Math.imul(seed ^ (seed >>> 15), 1 | seed)
  t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t
  return ((t ^ (t >>> 14)) >>> 0) / 4294967296
}

/** A server that keeps the person's draft of the Page and of the photo, and refuses what builds on another state, as EditingChangeSets does. */
const server = () => {
  const live: Record<string, unknown> = { title: "Brotbackkurs", bild: PHOTO, [ALT]: "Ein Laib Brot" }
  let [own, file, made]: [Part | null, Part | null, number] = [null, null, 0]
  const next = (part: Part | null, changes: ReadonlyArray<Change>): Part | null => (changes.length === 0 ? null : { id: part?.id ?? `cs_${++made}`, rev: (part?.rev ?? 0) + 1, changes })
  const view = (): Draft.ChangeSet | null => {
    const [first, ...rest] = [own, file].flatMap((part) => (part === null ? [] : [part]))
    return first === undefined ? null : { id: first.id, rev: first.rev, with: Object.fromEntries(rest.map((part) => [part.id, part.rev])), changes: [own, file].flatMap((part) => part?.changes ?? []) }
  }
  const isSeen = (seen: Pick<Draft.Request, "changeSet" | "rev">) => (view()?.id ?? null) === seen.changeSet && (view()?.rev ?? 0) === seen.rev
  const about = (changes: ReadonlyArray<{ readonly page?: string | undefined; readonly field: string; readonly after: unknown }>) =>
    JSON.stringify(changes.filter((change) => change.page !== undefined).map((change) => [change.field, change.after]).sort())
  return {
    live,
    view,
    /** What the photo's draft says at a place, if it says something there. */
    saysAbout: (field: string) => file?.changes.find((change) => change.field === field),
    save: (request: Draft.Request): boolean => {
      if (!isSeen(request) || JSON.stringify(view()?.with ?? {}) !== JSON.stringify(request.with)) return false
      own = next(own, request.changes.filter((change) => change.page === undefined && !Draft.equal(change.before, change.after)))
      const written = request.changes.filter((change) => change.page !== undefined)
      const kept = (file?.changes ?? []).filter((change) => !written.some((edit) => edit.field === change.field))
      if (written.length > 0) file = next(file, [...kept, ...written.filter((change) => !Draft.equal(change.before, change.after)).map((change) => ({ ...change, page: PHOTO }))])
      return true
    },
    publish: (held: ReturnType<typeof Draft.held>): boolean => {
      if (!isSeen(held) || about(held.changes) !== about(view()?.changes ?? [])) return false
      for (const change of view()?.changes ?? []) live[Draft.keyOf(change)] = change.after
      own = file = null
      return true
    },
    /** A tab on another Page that shows the photo writes about it. */
    elsewhere: (words: string) => {
      file = next(file, [{ page: PHOTO, field: "alt", before: live[ALT], after: words }])
    },
  }
}

interface Tab {
  draft: Draft
  /** What the form showed at each place when the person began to type there, until the server has what they typed. */
  readonly showed: Map<string, unknown>
  /** What the person was asked about instead of having it put back. */
  offered: number
}

/** The set a copy of the browser was made on, which is how 5a13b505b873 told whether to put it back. */
type MadeOn = Pick<Draft, "changeSet" | "rev">

/** Plays one seed. The answer is what went wrong, in words, or null. */
const play = (seed: number, putsBack: (opened: Draft, copy: Draft.Unsaved, madeOn: MadeOn) => boolean): string | null => {
  const [chance, site] = [random(seed), server()]
  const pick = <A>(of: ReadonlyArray<A>): A => of[Math.floor(chance() * of.length)] as A
  const fresh = () => Draft.make({ keys: KEYS, live: site.live, changeSet: site.view() })
  const tabs: ReadonlyArray<Tab> = [0, 1].map(() => ({ draft: fresh(), showed: new Map(), offered: 0 }))
  /** Reads the record again, as the editor does after a refusal: what the browser kept goes back, or is offered. */
  const reopen = (tab: Tab) => {
    const [copy, madeOn, opened] = [Draft.unsaved(tab.draft), tab.draft, fresh()]
    const back = Object.keys(copy.values).length > 0 && putsBack(opened, copy, madeOn)
    if (Object.keys(copy.values).length > 0 && !back) tab.offered++
    tab.draft = back ? Draft.restored(opened, copy) : opened
    if (!back) tab.showed.clear()
  }
  for (let step = 0; step < 60; step++) {
    const tab = pick(tabs)
    const act = pick(["type", "type", "describe", "describe", "save", "save", "save", "elsewhere", "publish", "reload"] as const)
    if (act === "type" || act === "describe") {
      const key = act === "type" ? "title" : ALT
      if (!tab.showed.has(key)) tab.showed.set(key, tab.draft.values[key])
      tab.draft = Draft.settle(Draft.edit(tab.draft, key, `${act} ${step}`))
    } else if (act === "elsewhere") {
      site.elsewhere(`elsewhere ${step}`)
    } else if (act === "reload") {
      reopen(tab)
    } else if (act === "save") {
      const request = Draft.request(tab.draft, () => true)
      if (request === null) continue
      const there = site.saysAbout("alt")
      const writes = request.changes.find((change) => change.page === PHOTO)
      if (!site.save(request)) {
        reopen(tab)
        continue
      }
      if (writes !== undefined && there !== undefined && !Draft.equal(there.after, writes.after) && !Draft.equal(there.after, tab.showed.get(ALT)))
        return `seed ${seed}, step ${step}: "${String(writes.after)}" was saved over "${String(there.after)}", which the form never showed`
      const before = tab.draft
      tab.showed.clear()
      tab.draft = Draft.saved(before, site.view(), request)
      if (Draft.heardOf(before, site.view(), request)) reopen(tab)
    } else if (Draft.request(tab.draft, () => true) === null) {
      const [shown, says] = [tab.draft.values[ALT], site.saysAbout("alt")]
      if (!site.publish(Draft.held(tab.draft))) reopen(tab)
      else if (says !== undefined && !Draft.equal(says.after, shown)) return `seed ${seed}, step ${step}: "${String(says.after)}" went online while the form showed "${String(shown)}"`
      else tab.draft = fresh()
    }
  }
  return null
}

const SEEDS = Array.from({ length: 300 }, (_, seed) => seed + 1)
const byItsSet = (opened: Draft, _: Draft.Unsaved, madeOn: MadeOn) => opened.changeSet === madeOn.changeSet && opened.rev === madeOn.rev

describe("the panel's bookkeeping, at random", () => {
  it("saves nothing over a word the form did not show, and puts nothing else online", () => {
    expect(SEEDS.flatMap((seed) => play(seed, (opened, copy, madeOn) => byItsSet(opened, copy, madeOn) && Draft.standsAsTyped(opened, copy)) ?? [])).toEqual([])
  })

  it("finds the lost description with the rule of before, which put a copy back whenever the Page's own draft was the same", () => {
    expect(SEEDS.map((seed) => play(seed, byItsSet)).find((wrong) => wrong !== null)).toMatch(/was saved over/)
  })
})
