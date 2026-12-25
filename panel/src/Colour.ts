// A colour as people type or paste it: `#3A7BD5`, `3a7bd5` or `#abc`, with stray spaces. Text that reads as
// no colour stays as it is, so its problem shows and autosave leaves it out.

export const isHex = (value: unknown): value is string => typeof value === "string" && /^#[0-9a-f]{6}$/i.test(value)

export const parseColour = (text: string): string | null => {
  const trimmed = text.trim()
  if (trimmed === "") return null
  const digits = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(trimmed)?.[1]?.toLowerCase()
  return digits === undefined ? text : `#${digits.length === 3 ? [...digits].map((digit) => digit + digit).join("") : digits}`
}
