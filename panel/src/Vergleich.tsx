import { useEffect, useRef } from "react"
import { Canvas } from "./Canvas.ts"
import { Marks } from "./Marks.ts"

/**
 * A page in a frame like that of the preview, to look at: as it was, or as a colleague's draft would make it. What
 * differs from `online` is marked in it.
 */
export function Vergleich(props: {
  readonly src: string
  /** The page as visitors see it now, or null when nothing is to be marked. */
  readonly online: string | null
  /** What a Section says that is only on this page. */
  readonly only: string
  /** What a Section or an entry says that is only on the page online. */
  readonly gone: string
  readonly title: string
}) {
  const { src, online, only, gone } = props
  const frame = useRef<HTMLIFrameElement>(null)
  useEffect(() => {
    let next = 0
    let here = true
    let observer: ResizeObserver | undefined
    const fit = () => frame.current !== null && Canvas.fit(frame.current)
    const inert = (event: Event) => event.preventDefault()
    const look = () => {
      const page = frame.current?.contentDocument
      if (page === null || page === undefined || page.readyState === "loading" || !page.URL.endsWith(src) || page.head === null) {
        next = requestAnimationFrame(look)
        return
      }
      // Links and forms stay inert: this is not the live Site.
      page.addEventListener("click", inert, { capture: true })
      fit()
      observer = new ResizeObserver(fit)
      for (const element of Canvas.measured(page)) observer.observe(element)
      if (online === null) return
      void fetch(online, { credentials: "same-origin" }).then(async (answer) => {
        if (!answer.ok || !here) return
        Marks.draw(page, new DOMParser().parseFromString(await answer.text(), "text/html"), only, gone)
        fit()
      })
    }
    look()
    window.addEventListener("resize", fit)
    return () => {
      here = false
      cancelAnimationFrame(next)
      observer?.disconnect()
      window.removeEventListener("resize", fit)
    }
  }, [src, online, only, gone])
  return (
    <div className="seite">
      <iframe ref={frame} className="seite-frame" title={props.title} src={src} sandbox={Canvas.sandbox()} />
    </div>
  )
}
