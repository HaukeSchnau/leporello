// The records someone opened last, in this browser: the search offers them before anything is typed, and the
// list of Pages stands open on the way to the newest.

const MOST = 6
const key = (account: string) => `leporello.last.${account}`

/** The IDs of the Pages and files, the one opened last first. */
export const read = (account: string): ReadonlyArray<string> => {
  try {
    const stored: unknown = JSON.parse(localStorage.getItem(key(account)) ?? "[]")
    return Array.isArray(stored) ? stored.filter((id) => typeof id === "string") : []
  } catch {
    return []
  }
}

export const note = (account: string, id: string) => {
  try {
    localStorage.setItem(key(account), JSON.stringify([id, ...read(account).filter((other) => other !== id)].slice(0, MOST)))
  } catch {
    // The search then starts without them.
  }
}

export * as Recent from "./Recent.ts"
