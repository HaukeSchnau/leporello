import { expect, test } from "vitest"
import { Marks } from "./Marks.ts"

const told = (then: string, now: string) =>
  Marks.steps(then.split(" "), now.split(" "))
    .map(({ kind, word }) => (kind === "same" ? word : kind === "then" ? `+${word}` : `-${word}`))
    .join(" ")

test("words are told as in both, only then or only now", () => {
  expect(told("Der Kurs ist am Montag", "Der Kurs ist am Freitag")).toBe("Der Kurs ist am -Freitag +Montag")
  expect(told("Brot und Kuchen", "Brot")).toBe("Brot +und +Kuchen")
  expect(told("Brot", "Frisches Brot")).toBe("-Frisches Brot")
  expect(told("a b c d", "a x c y")).toBe("a -x +b c -y +d")
  expect(told("gleich", "gleich")).toBe("gleich")
})

test("two long texts without a word in common are not compared word by word", () => {
  const row = Marks.steps(Array.from({ length: 2000 }, (_, i) => `a${i}`), Array.from({ length: 2000 }, (_, i) => `b${i}`))
  expect(row.filter(({ kind }) => kind === "then")).toHaveLength(2000)
  expect(row.filter(({ kind }) => kind === "now")).toHaveLength(2000)
})

test("a sentence that was replaced stays in one piece, though its spaces are the same", () => {
  const row = Marks.steps(["Am", " ", "Montag", " ", "zu", "."], ["Am", " ", "Freitag", " ", "auf", "."])
  expect(row.map(({ kind, word }) => `${kind}:${word}`)).toEqual(["same:Am", "same: ", "now:Freitag", "now: ", "now:auf", "then:Montag", "then: ", "then:zu", "same:."])
})
