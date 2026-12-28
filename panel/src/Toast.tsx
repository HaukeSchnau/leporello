import { useAtom } from "@effect/atom-react"
import { useEffect, useState } from "react"
import { Files } from "./Files.ts"

/**
 * What the last press on a file did, with "Rückgängig" beside it. It stays until the person closes it or goes
 * elsewhere, where it would seem to be about what is there. The way back is in the trash and the history as well.
 */
export function Toast() {
  const [done, setDone] = useAtom(Files.doneAtom)
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    if (done === null) return
    const moved = () => window.location.hash !== done.at && setDone(null)
    window.addEventListener("hashchange", moved)
    return () => window.removeEventListener("hashchange", moved)
  }, [done, setDone])
  return (
    <div className="ts-at" role="status">
      {done !== null && (
        <div className="ts">
          <span>{done.text}</span>
          {done.href !== undefined && (
            <a className="ts-b" href={done.href}>
              Ansehen
            </a>
          )}
          {done.undo !== null && (
            <button
              className="ts-b"
              type="button"
              disabled={busy}
              onClick={() => {
                setBusy(true)
                void done.undo?.().finally(() => setBusy(false))
              }}
            >
              Rückgängig
            </button>
          )}
          <button className="ts-b" type="button" aria-label="Meldung schließen" onClick={() => setDone(null)}>
            ×
          </button>
        </div>
      )}
    </div>
  )
}
