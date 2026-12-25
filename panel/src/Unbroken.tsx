import { Component, type ReactNode } from "react"

interface Props {
  /** What is shown. Another one is tried afresh. */
  readonly at: string
  readonly children: ReactNode
}

/**
 * Keeps the panel standing when something in it can't be shown, whatever a hand edit or an import left in the
 * Content. Without it React takes the whole panel off the screen. The error itself goes to the browser's console.
 */
export class Unbroken extends Component<Props, { readonly broken: boolean }> {
  override state = { broken: false }

  static getDerivedStateFromError() {
    return { broken: true }
  }

  override componentDidUpdate(before: Props) {
    if (this.state.broken && before.at !== this.props.at) this.setState({ broken: false })
  }

  override render() {
    if (!this.state.broken) return this.props.children
    return (
      <section className="card" role="alert">
        <h1 className="card-t">Das lässt sich gerade nicht anzeigen</h1>
        <p>Was du geschrieben hast, ist nicht weg: Es ist gespeichert oder wartet in diesem Browser. Lade das Panel neu, oder mach an einer anderen Stelle weiter. Passiert es wieder, sag bitte Bescheid, wer eure Website betreut.</p>
        <button className="btn-pri" type="button" onClick={() => window.location.reload()}>
          Neu laden
        </button>
      </section>
    )
  }
}
