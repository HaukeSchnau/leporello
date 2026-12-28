// The lines the server says a change in (src/Changes/ChangeWords.php), where a list has room for only a few.

/** The first `most` lines, the weightiest first as the server gives them, and how many more changes there are. */
export const short = (lines: ReadonlyArray<string>, most = 1): string => {
  const rest = lines.length - most
  return `${lines.slice(0, most).join(". ")}${rest > 0 ? ` · ${rest === 1 ? "1 weitere Änderung" : `${rest} weitere Änderungen`}` : ""}`
}

export * as Said from "./Said.ts"
