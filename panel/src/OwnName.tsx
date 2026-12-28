import { RegistryContext } from "@effect/atom-react"
import { type FormEvent, useContext, useId, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { Panel } from "./Panel.ts"

/** Asks for the name colleagues see. */
export function NameField({ name }: { readonly name?: string | null }) {
  const id = useId()
  return (
    <div className="fld">
      <label className="fld-l" htmlFor={id}>
        Dein Name
      </label>
      <input className="in" id={id} name="name" autoComplete="name" maxLength={80} defaultValue={name ?? ""} aria-describedby={`${id}-hint`} />
      <span className="fld-l" id={`${id}-hint`}>
        So sehen dich die anderen im Panel.
      </span>
    </div>
  )
}

/** Where whoever is logged in changes their own name. */
export function OwnName({ session }: { readonly session: Api.Session }) {
  const registry = useContext(RegistryContext)
  const [busy, setBusy] = useState(false)
  const [said, setSaid] = useState<string | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const name = String(new FormData(event.currentTarget).get("name"))
    setBusy(true)
    setSaid(null)
    setProblem(null)
    await Attempt.run(
      Api.rename({ csrf: session.csrf, name }),
      (renamed) => {
        Panel.renamed(registry, renamed)
        setSaid(`Gespeichert. Du heißt hier jetzt „${renamed.account.displayName}“.`)
      },
      (shown) => (typeof shown === "string" ? setProblem(shown) : Panel.signedOut(registry, shown)),
    )
    setBusy(false)
  }
  return (
    <form className="own-name" onSubmit={submit}>
      <NameField name={session.account.name} />
      <button className="btn-sec" type="submit" disabled={busy}>
        Namen speichern
      </button>
      {said !== null && (
        <p className="card-lead" role="status">
          {said}
        </p>
      )}
      {problem !== null && (
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {problem}
        </p>
      )}
    </form>
  )
}
