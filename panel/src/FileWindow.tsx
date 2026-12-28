import { type ReactNode, useState } from "react"
import type { Api } from "./Api.ts"
import { Modal } from "./RichTextInput.tsx"
import { Shelf, START } from "./Shelf.tsx"

/**
 * Choosing from the library, in a window of its own: the files are there to be seen at once, and scrolling moves
 * them and nothing else. `children` lists the files, and `action` is what several of them are taken with.
 */
export function FileWindow(props: { readonly photos: boolean; readonly files: ReadonlyArray<Api.MediaFile>; /** Said in place of the files. */ readonly note?: string | undefined; readonly action?: ReactNode; readonly onClose: () => void; readonly children: (shown: ReadonlyArray<Api.MediaFile>) => ReactNode }) {
  const [view, setView] = useState(START)
  return (
    <Modal title={props.photos ? "Aus den Fotos wählen" : "Aus den Dokumenten wählen"} className="dlg-files" onClose={props.onClose}>
      <div className="dlg-scroll">
        {props.note !== undefined && <p className="hint">{props.note}</p>}
        <Shelf files={props.files} view={view} onView={setView} startsWithSearch search={props.photos ? "Foto suchen" : "Dokument suchen"}>
          {props.children}
        </Shelf>
      </div>
      <div className="dlg-b">
        {props.action}
        <button className="btn-sm" type="button" onClick={props.onClose}>
          Abbrechen
        </button>
      </div>
    </Modal>
  )
}
