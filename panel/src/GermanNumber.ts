import * as Predicate from "effect/Predicate"

// A number as people type it in German, with a decimal comma. Text that reads as no number, or as one
// JavaScript would round, stays a string, so its problem shows and autosave leaves it out.
export const parseNumber = (text: string): unknown => {
  const trimmed = text.trim()
  if (trimmed === "") return null
  if (!/^-?\d+(?:[.,]\d*)?$/.test(trimmed)) return text
  const value = Number(trimmed.replace(",", "."))
  return Math.abs(value) <= Number.MAX_SAFE_INTEGER ? value : text
}

export const showNumber = (value: unknown, decimals: number | undefined) =>
  Predicate.isNumber(value) ? (decimals === undefined ? String(value) : value.toFixed(decimals)).replace(".", ",") : Predicate.isString(value) ? value : ""
