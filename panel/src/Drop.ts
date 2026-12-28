import { useEffect, useRef, useState } from "react"

/** Files dropped anywhere on the window go to `send`, with what they were dropped on. The answer is whether some are held over it now. */
export const useDrop = (send: (files: ReadonlyArray<File>, on: Element | null) => void): boolean => {
  const [over, setOver] = useState(false)
  const latest = useRef(send)
  useEffect(() => {
    latest.current = send
  })
  useEffect(() => {
    // A picture dragged out of the panel itself counts as a file too.
    let own = false
    const holds = (event: DragEvent) => !own && event.dataTransfer?.types.includes("Files") === true
    const stop = new AbortController()
    const on = <K extends keyof WindowEventMap>(type: K, listener: (event: WindowEventMap[K]) => void) => window.addEventListener(type, listener, { signal: stop.signal })
    on("dragstart", () => void (own = true))
    on("dragend", () => void (own = false))
    on("dragover", (event) => {
      if (!holds(event)) return
      event.preventDefault()
      setOver(true)
    })
    on("dragleave", (event) => event.relatedTarget === null && setOver(false))
    on("drop", (event) => {
      if (!holds(event)) return
      event.preventDefault()
      setOver(false)
      latest.current([...(event.dataTransfer?.files ?? [])], event.target instanceof Element ? event.target : null)
    })
    return () => stop.abort()
  }, [])
  return over
}
