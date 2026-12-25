import { expect, test } from "vitest"
import { FieldPath } from "./FieldPath.ts"

const ITEM = "it_01JFQA0Z1T0000000000000000"
const LIST = "inhalt/se_01JFQA0ZTS0000000000000000/zeiten"

test("a Field in an item all languages share is a Translation of its own, one in a list of the language's own lies inside the list's", () => {
  expect(FieldPath.translation(`en:${LIST}/${ITEM}/tage`)).toEqual({ key: `en:${LIST}/${ITEM}/tage`, lang: "en", field: `${LIST}/${ITEM}/tage`, inner: "value" })
  expect(FieldPath.join(LIST, ITEM, "tage")).toBe(`${LIST}/${ITEM}/tage`)
  const own = FieldPath.join(`en:${LIST}`, ITEM, "tage")
  expect(FieldPath.translation(own)).toEqual({ key: `en:${LIST}`, lang: "en", field: LIST, inner: `value/${ITEM}/tage` })
  expect(FieldPath.inside(`en:${LIST}`, LIST, `${LIST}/${ITEM}/tage`)).toBe(own)
  expect(FieldPath.inside(`en:${LIST}`, LIST, LIST)).toBe(`en:${LIST}`)
})

test("an Embed in a rich text of such a list, and a list in such a list, stay inside the one Translation", () => {
  const text = FieldPath.join(`en:${LIST}`, ITEM, "text")
  expect(FieldPath.translation(FieldPath.join(text, "em_01JFQA0H1NWE1S000000000000", "ziel"))).toMatchObject({ key: `en:${LIST}`, inner: `value/${ITEM}/text/em_01JFQA0H1NWE1S000000000000/ziel` })
  expect(FieldPath.translation(FieldPath.join(text, ITEM, "name"))).toMatchObject({ key: `en:${LIST}`, inner: `value/${ITEM}/text/${ITEM}/name` })
})
