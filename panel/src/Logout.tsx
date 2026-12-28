import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { useContext, useState } from "react"
import { Api } from "./Api.ts"
import type { Editor } from "./Editor.ts"
import { Icon } from "./Icon.tsx"
import { Library } from "./Library.ts"
import { Panel } from "./Panel.ts"
import { Modal } from "./RichTextInput.tsx"
import { Typed } from "./Typed.ts"
import { Uploads } from "./Uploads.ts"

/** Ends the session once everything is saved. What the server lacks would be gone with it, so then the person is asked first. */
export function Logout(props: { readonly csrf: string; readonly pages: ReadonlyArray<Api.PageSummary>; readonly controller: Editor.Controller }) {
  const { controller } = props
  const registry = useContext(RegistryContext)
  const library = useAtomValue(Library.libraryAtom)
  const [busy, setBusy] = useState(false)
  const [lost, setLost] = useState<{ readonly records: ReadonlyArray<Editor.Unsaved>; readonly files: number } | null>(null)

  const leave = () => {
    controller.forget()
    // A form that closes until the server has answered would still leave its text.
    void Panel.logOut(registry, props.csrf).then(Typed.forget)
  }
  const ask = async () => {
    setBusy(true)
    const records = await controller.saveBeforeLeaving()
    const files = registry.get(Uploads.uploadsAtom).filter((upload) => Uploads.isPending(upload) || (upload.state.kind === "failed" && upload.state.again)).length
    setBusy(false)
    if (records.length === 0 && files === 0) return leave()
    setLost({ records, files })
  }
  /** Where a record opens and what it is called in the list of Pages, or as far as the panel knows it. */
  const known = ({ page, title }: Editor.Unsaved): { readonly href?: string; readonly name: string } => {
    if (page.startsWith("md_")) return { href: `#/medien/${page}`, name: title ?? (library.kind === "loaded" ? library.files.find((file) => file.id === page)?.title : null) ?? "Eine Datei in der Mediathek" }
    const summary = props.pages.find((candidate) => candidate.id === page)
    if (summary === undefined && page !== Api.SITE) return { name: title ?? "Eine Seite, die es nicht mehr gibt" }
    return { href: `#/seiten/${page}`, name: summary?.title ?? title ?? "Auf allen Seiten" }
  }

  return (
    <>
      <button className="ri ri-out" type="button" title="Abmelden" disabled={busy} onClick={() => void ask()}>
        <Icon name="leave" />
        <span className="ri-l">{busy ? "Wird gespeichert …" : "Abmelden"}</span>
      </button>
      {lost !== null && (
        <Modal title="Noch nicht alles gespeichert" onClose={() => setLost(null)}>
          <p className="rg-p">Das hier hat der Server noch nicht. Meldest du dich jetzt ab, ist es weg:</p>
          <ul className="rg-list" aria-label="Was verloren geht">
            {lost.records.map((record) => {
              const { href, name } = known(record)
              return (
                <li key={record.page}>
                  Änderungen an{" "}
                  {href === undefined ? (
                    name
                  ) : (
                    <a href={href} onClick={() => setLost(null)}>
                      {name}
                    </a>
                  )}
                </li>
              )
            })}
            {lost.files > 0 && (
              <li>
                <a href="#/medien" onClick={() => setLost(null)}>
                  {lost.files === 1 ? "1 Datei" : `${lost.files} Dateien`}
                </a>{" "}
                beim Hochladen
              </li>
            )}
          </ul>
          <div className="dlg-b">
            <button className="btn-pri" type="button" onClick={() => setLost(null)}>
              Angemeldet bleiben
            </button>
            <button className="btn-sm" type="button" onClick={leave}>
              Trotzdem abmelden
            </button>
          </div>
        </Modal>
      )}
    </>
  )
}
