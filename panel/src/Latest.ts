/** Counts what is asked for one place, so that only the newest answer shows there. Asking tells whether that answer still is the newest. */
export const make = () => {
  let asked = 0
  return () => {
    const mine = ++asked
    return () => mine === asked
  }
}

export * as Latest from "./Latest.ts"
