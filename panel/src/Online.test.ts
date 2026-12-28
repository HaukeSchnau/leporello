import { describe, expect, test } from "vitest"
import { Online } from "./Online.ts"

const facts: Online.Facts = { live: "listed", wants: "listed", waiting: 0, deletes: false, moved: false, scheduled: false }

describe("Online.of, the states of docs/spec.md", () => {
  test.each([
    [{ live: null }, "Entwurf, noch nicht online", "publish", true],
    [{ live: null, waiting: 3 }, "Entwurf, noch nicht online", "publish", true],
    [{ live: null, wants: "draft" }, "Entwurf, noch nicht online", "publish", true],
    [{}, "Online", "publish", false],
    [{ live: "unlisted", wants: "unlisted" }, "Online", "publish", false],
    [{ waiting: 1 }, "Online. 1 Änderung wartet", "publish", true],
    [{ waiting: 2, wants: "unlisted" }, "Online. 2 Änderungen warten", "publish", true],
    [{ waiting: 1, wants: "draft" }, "Online, soll von der Website", "offline", true],
    [{ waiting: 2, deletes: true }, "Online, soll gelöscht werden", "delete", true],
    [{ live: "draft", wants: "draft" }, "Nicht online", "publish", true],
    [{ live: "draft", wants: "unlisted" }, "Nicht online", "publish", true],
    [{ live: "draft", wants: "draft", waiting: 2 }, "Nicht online. 2 Änderungen warten", "publish", true],
    [{ live: "draft", wants: "draft", waiting: 2, deletes: true }, "Nicht online, soll gelöscht werden", "delete", true],
    [{ waiting: 1, moved: true }, "Online. 1 Änderung wartet, inzwischen online geändert", "publish", true],
    [{ scheduled: true }, "Online. Eine Änderung ist geplant", "publish", false],
  ] satisfies ReadonlyArray<readonly [Partial<Online.Facts>, string, Online.Act, boolean]>)("%o", (given, says, act, ready) => {
    expect(Online.of({ ...facts, ...given })).toMatchObject({ says, act, ready })
  })

  test("a Publish always leaves the Page where visitors see it", () => {
    expect(Online.published(null, "draft", null)).toBe("listed")
    expect(Online.published("draft", "draft", "unlisted")).toBe("unlisted")
    expect(Online.published("draft", "listed", "unlisted")).toBe("listed")
    expect(Online.published("listed", "unlisted", null)).toBe("unlisted")
    expect(Online.published("listed", "draft", null)).toBe("draft")
  })
})
