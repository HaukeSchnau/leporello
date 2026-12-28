import { useEffect, useRef, useState } from "react"

// The first page of a PDF, drawn by the panel itself: a browser on a phone shows none inside a page. The library
// that draws it loads with the first PDF someone opens. A PDF it can't draw keeps the plain tile.

const WIDTH = 640

const load = async () => {
  const [{ getDocument, PDFWorker }, { default: Work }] = await Promise.all([import("pdfjs-dist/legacy/build/pdf.mjs"), import("pdfjs-dist/legacy/build/pdf.worker.mjs?worker")])
  // One for all: a document given no worker takes its own along as it ends.
  return { getDocument, worker: PDFWorker.create({ port: new Work() }) }
}
let loaded: ReturnType<typeof load> | undefined

export function PdfPage({ url }: { readonly url: string }) {
  const canvas = useRef<HTMLCanvasElement>(null)
  const [state, setState] = useState<"coming" | "shown" | "failed">("coming")
  useEffect(() => {
    let end: (() => void) | undefined
    let here = true
    setState("coming")
    const draw = async () => {
      const { getDocument, worker } = await (loaded ??= load())
      // The panel's policy lets nothing compile, so no WebAssembly, and it draws in the page itself.
      const task = getDocument({ url, worker, useWasm: false, disableWorkerRendering: true, disableAutoFetch: true })
      end = () => void task.destroy()
      const page = await (await task.promise).getPage(1)
      const viewport = page.getViewport({ scale: WIDTH / page.getViewport({ scale: 1 }).width })
      if (!here || canvas.current === null) return
      canvas.current.width = viewport.width
      canvas.current.height = viewport.height
      await page.render({ canvas: canvas.current, viewport }).promise
      if (here) setState("shown")
    }
    draw().catch(() => here && setState("failed"))
    return () => {
      here = false
      end?.()
    }
  }, [url])
  return (
    <span className="pdf-1" data-shown={state === "shown" ? "" : undefined} aria-hidden="true">
      <canvas ref={canvas} />
      {state !== "shown" && <span>{state === "coming" ? "Wird geladen …" : "PDF"}</span>}
    </span>
  )
}
