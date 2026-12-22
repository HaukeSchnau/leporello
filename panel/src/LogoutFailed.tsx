import { RegistryContext } from "@effect/atom-react"
import { useContext, useState } from "react"
import { Panel } from "./Panel.ts"

/** Shown when the server did not hear of a logout: whoever uses this browser next could still get in. */
export function LogoutFailed() {
  const registry = useContext(RegistryContext)
  const [busy, setBusy] = useState(false)
  const [again, setAgain] = useState(false)
  const retry = () => {
    setBusy(true)
    void Panel.boot(registry).then(() => {
      setBusy(false)
      setAgain(true)
    })
  }
  return (
    <main className="mat mat-login">
      <section className="card login" aria-labelledby="leaving-h">
        <h1 className="card-t" id="leaving-h">
          Du bist noch angemeldet
        </h1>
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {again ? "Der Server ist immer noch nicht erreichbar." : "Das Abmelden hat den Server nicht erreicht."}
        </p>
        <p>Teilst du diesen Computer mit anderen, versuch es noch einmal, bevor du gehst.</p>
        <button className="btn-pri" type="button" disabled={busy} onClick={retry}>
          Noch einmal abmelden
        </button>
      </section>
    </main>
  )
}
