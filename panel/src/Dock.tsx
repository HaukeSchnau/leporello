import { useSyncExternalStore } from "react"

// Where the fields card sits (spec: Panel, Layout): beside the page, and below about 900 px in the flow, under its Section.

const NARROW = "(max-width: 899px)"

const subscribeNarrow = (onChange: () => void) => {
  const query = window.matchMedia(NARROW)
  query.addEventListener("change", onChange)
  return () => query.removeEventListener("change", onChange)
}
export const useNarrow = () => useSyncExternalStore(subscribeNarrow, () => window.matchMedia(NARROW).matches)
