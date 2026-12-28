import { useAtom } from "@effect/atom-react"
import { useState } from "react"
import { Files } from "./Files.ts"

/** What the last press on a file did, with "Rückgängig" beside it. It stays until the person closes it. */
export function Toast() {
  const [done, setDone] = useAtom(Files.doneAtom)
  const [busy, setBusy] = useState(false)
  return (
    <div className="ts-at" role="status">
      {done !== null && (
        <div className="ts">
          <span>{done.text}</span>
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
