import { type ComponentPropsWithoutRef, useState } from "react"

type Props = Omit<ComponentPropsWithoutRef<"button">, "onClick"> & {
  /** What the press does. The button says that it runs until this is done. */
  readonly onPress?: () => unknown
  /** Whether it runs, where somebody else knows: a form that is being sent, for one. */
  readonly running?: boolean
}

/**
 * A button that asks the server. It says so with the next frame, whatever the server needs, keeps its size and the
 * cursor, and takes no second press meanwhile.
 */
export function Press({ onPress, running = false, disabled = false, children, ...rest }: Props) {
  const [pressed, setPressed] = useState(false)
  const runs = running || pressed
  return (
    <button
      type="button"
      {...rest}
      // Whoever waits for several buttons turns them all off, and the one that was pressed says why.
      disabled={disabled && !runs}
      aria-busy={runs || undefined}
      aria-disabled={runs || undefined}
      onClick={(event) => {
        // A form is not sent twice either: Enter in a box presses its button.
        if (runs) return event.preventDefault()
        const done = onPress?.()
        if (!(done instanceof Promise)) return
        setPressed(true)
        void done.finally(() => setPressed(false))
      }}
    >
      {runs ? (
        <>
          <span className="press-l" aria-hidden="true">
            {children}
          </span>
          <span className="press-r">Läuft …</span>
        </>
      ) : (
        children
      )}
    </button>
  )
}
