// The lines the server says a change in (src/Changes/ChangeWords.php), where a list has room for only a few.

/** The first `most` lines as one sentence each, and how many more there are. */
export const short = (lines: ReadonlyArray<string>, most = 1): string => {
  const rest = lines.length - most
  return `${lines.slice(0, most).join(". ")}${rest > 0 ? ` und ${rest} weitere` : ""}`
}

export * as Said from "./Said.ts"
