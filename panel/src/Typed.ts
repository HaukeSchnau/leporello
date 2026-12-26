import { RegistryContext } from "@effect/atom-react"
import { useContext, useEffect, useRef, useState } from "react"
import { Panel } from "./Panel.ts"

// What someone typed in a form that has no draft on the server, such as "Neue Seite". When the session
// runs out, the login takes the form's place, so the tab keeps it until the same person is back.

/** By account, form and input. */
const typed = new Map<string, unknown>()

/** Forgets everything, as the person logs out. */
export const forget = () => typed.clear()

/** The state of an input that outlives a session that ran out and the login after it. `name` is the form's and the input's. */
export const useTyped = <A,>(name: string, initial: A) => {
  const registry = useContext(RegistryContext)
  const [key] = useState(() => {
    const auth = registry.get(Panel.authAtom)
    return `${auth.kind === "in" ? auth.session.account.id : ""} ${name}`
  })
  const [value, setValue] = useState<A>(() => (typed.has(key) ? (typed.get(key) as A) : initial))
  const last = useRef(value)
  useEffect(() => {
    last.current = value
  }, [value])
  useEffect(() => {
    typed.delete(key)
    return () => {
      const auth = registry.get(Panel.authAtom)
      if (auth.kind === "out" && auth.ranOut === true) typed.set(key, last.current)
    }
  }, [registry, key])
  return [value, setValue] as const
}

export * as Typed from "./Typed.ts"
