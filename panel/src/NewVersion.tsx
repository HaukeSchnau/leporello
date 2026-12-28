import { useAtomValue } from "@effect/atom-react"
import type { Editor } from "./Editor.ts"
import { Kind } from "./Kind.ts"
import { Uploads } from "./Uploads.ts"

/** What a new version does, said where one chooses it. */
export const WHAT_IT_DOES = "Mit einer neuen Fassung bleiben Adresse und Seiten gleich. Online geht sie mit „Veröffentlichen“."

/** One press and a file, and the new version shows beside the one online, until the person publishes it for every Page. */
export function NewVersion(props: { readonly file: string; readonly type: string; readonly name: string; readonly label?: string; readonly controller: Editor.Controller }) {
  const busy = useAtomValue(Uploads.exchangingAtom(props.file))
  return (
    <label className="btn-sm img-up dk-new" data-busy={busy ? "" : undefined}>
      <input
        type="file"
        aria-label={`Neue Fassung für ${props.name}`}
        accept={Kind.ACCEPT[Kind.of(props.type)]}
        disabled={busy}
        onChange={(event) => {
          const chosen = event.currentTarget.files?.[0]
          event.currentTarget.value = ""
          if (chosen !== undefined) props.controller.files.replace(chosen, { file: props.file, title: props.name })
        }}
      />
      {props.label ?? "Neue Fassung"}
    </label>
  )
}
