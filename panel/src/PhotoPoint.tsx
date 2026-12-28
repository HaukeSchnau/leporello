import { useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import type { KeyboardEvent } from "react"
import type { Api } from "./Api.ts"
import { Dump } from "./Dump.ts"
import { Panel } from "./Panel.ts"

// What of a photo must stay visible: one press on it, and beside it the shapes the Site cuts it to, as they come
// out with that point. A photo that is cut nowhere has nothing to choose. The website's CSS cuts by the same object-position (src/Media/Focus.php).

interface Point {
  readonly x: number
  readonly y: number
}

const MIDDLE: Point = { x: 50, y: 50 }
/** Every shape is as high as the others, in pixels, so that they are compared by what they show. */
const CUT_HEIGHT = 84
/** How far an arrow key moves the point, in percent. */
const STEP = 5

const pointOf = (value: unknown): Point | null =>
  Predicate.hasProperty(value, "x") && Predicate.hasProperty(value, "y") && Predicate.isNumber(value.x) && Predicate.isNumber(value.y) ? { x: value.x, y: value.y } : null

const within = (value: number) => Math.min(100, Math.max(0, Math.round(value)))

const ARROWS: Readonly<Record<string, readonly [number, number]>> = { ArrowLeft: [-STEP, 0], ArrowRight: [STEP, 0], ArrowUp: [0, -STEP], ArrowDown: [0, STEP] }

export function PhotoPoint(props: { readonly file: Api.MediaFile; readonly shapes: ReadonlyArray<string>; readonly value: unknown; readonly onChange: (point: Point | null) => void }) {
  const auth = useAtomValue(Panel.authAtom)
  const cuts = auth.kind === "in" ? Dump.cuts(auth.dump, props.shapes) : []
  const { file } = props
  const set = pointOf(props.value)
  const point = set ?? MIDDLE
  const src = file.thumbnail ?? file.url ?? ""
  const change = (x: number, y: number) => props.onChange({ x: within(x), y: within(y) })
  const onKeyDown = (event: KeyboardEvent) => {
    const by = ARROWS[event.key]
    if (by === undefined) return
    event.preventDefault()
    change(point.x + by[0], point.y + by[1])
  }
  if (cuts.length === 0 && set === null)
    return (
      <div className="pt">
        <img className="nv-photo" src={src} alt="" />
      </div>
    )
  return (
    <div className="pt">
      <button
        className="pt-photo"
        type="button"
        aria-label={`Was immer zu sehen sein soll: ${point.x} % von links, ${point.y} % von oben. Pfeiltasten verschieben die Stelle.`}
        onKeyDown={onKeyDown}
        onClick={(event) => {
          // A press by keyboard has no place on the photo.
          if (event.detail === 0) return
          const box = event.currentTarget.getBoundingClientRect()
          change(((event.clientX - box.left) / box.width) * 100, ((event.clientY - box.top) / box.height) * 100)
        }}
      >
        <img src={src} alt="" draggable={false} />
        <i className="pt-mark" data-set={set === null ? undefined : ""} style={{ left: `${point.x}%`, top: `${point.y}%` }} aria-hidden="true" />
      </button>
      {cuts.length > 0 && (
        <ul className="pt-cuts" aria-label="So schneidet die Website zu">
          {cuts.map(({ label, ratio: [width, height] }) => (
            <li key={label} style={{ width: (width / height) * CUT_HEIGHT }}>
              <img src={src} alt="" style={{ aspectRatio: `${width} / ${height}`, objectPosition: `${point.x}% ${point.y}%` }} />
              <small>{label}</small>
            </li>
          ))}
        </ul>
      )}
      <p className="hint">
        Klick auf das, was immer zu sehen sein soll.{" "}
        {set !== null && (
          <button className="chipbtn" type="button" onClick={() => props.onChange(null)}>
            Zurück zur Mitte
          </button>
        )}
      </p>
    </div>
  )
}
