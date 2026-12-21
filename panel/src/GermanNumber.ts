import * as Predicate from "effect/Predicate"

// A number as people type it in German, with a decimal comma. Text that reads as no number stays a
// string, so its problem shows and autosave leaves it out.
export const parseNumber = (text: string): unknown => {
  const trimmed = text.trim()
  if (trimmed === "") return null
  return /^-?\d+(?:[.,]\d*)?$/.test(trimmed) ? Number(trimmed.replace(",", ".")) : text
}

export const showNumber = (value: unknown, decimals: number | undefined) =>
  Predicate.isNumber(value) ? (decimals === undefined ? String(value) : value.toFixed(decimals)).replace(".", ",") : Predicate.isString(value) ? value : ""
