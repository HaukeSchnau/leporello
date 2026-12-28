import { useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { type CSSProperties, type KeyboardEvent, useEffect, useState } from "react"
import type { Api } from "./Api.ts"
import { Dump } from "./Dump.ts"
import { Panel } from "./Panel.ts"

// What of a photo must stay visible: one press on it, or all of it, and beside it the shapes the Site cuts it to, as
// they come out with that. A photo that is cut nowhere has nothing to choose. The website shows it by the same
// object-position, or whole with the same colours around it (src/Media/Focus.php, Surround.php).

interface Point {
  readonly x: number
  readonly y: number
}

interface Whole {
  readonly whole: true
}

const WHOLE: Whole = { whole: true }
const isWhole = (value: unknown): value is Whole => Predicate.hasProperty(value, "whole") && value.whole === true

const MIDDLE: Point = { x: 50, y: 50 }
/** Every shape is as high as the others, in pixels, so that they are compared by what they show. */
const CUT_HEIGHT = 84
/** How far an arrow key moves the point, in percent. */
const STEP = 5

const pointOf = (value: unknown): Point | null =>
  Predicate.hasProperty(value, "x") && Predicate.hasProperty(value, "y") && Predicate.isNumber(value.x) && Predicate.isNumber(value.y) ? { x: value.x, y: value.y } : null

/** How much of the photo counts as its edge, and the size of the image made of its colours, as in src/Media/Surround.php. */
const EDGE = 0.04
const SIZE = 15

/** The colours of a photo's edges going on, as the website puts them around one that shows whole, or null for a photo that lets through what is behind it. */
const surround = async (src: string): Promise<string | null> => {
  const photo = new Image()
  photo.src = src
  await photo.decode()
  const canvas = document.createElement("canvas")
  canvas.width = canvas.height = 3
  const context = canvas.getContext("2d")
  if (context === null) return null
  context.imageSmoothingQuality = "high"
  const parts = [[0, EDGE], [EDGE, 1 - 2 * EDGE], [1 - EDGE, EDGE]] as const
  const { naturalWidth: width, naturalHeight: height } = photo
  parts.forEach(([left, across], x) => parts.forEach(([top, down], y) => context.drawImage(photo, left * width, top * height, across * width, down * height, x, y, 1, 1)))
  const isClear = context.getImageData(0, 0, 3, 3).data.some((value, i) => i % 4 === 3 && value < 255)
  const smooth = document.createElement("canvas")
  smooth.width = smooth.height = SIZE
  smooth.getContext("2d")?.drawImage(canvas, 0, 0, SIZE, SIZE)
  return isClear ? null : smooth.toDataURL()
}

const useSurround = (src: string, wanted: boolean): string | null => {
  const [made, setMade] = useState<{ readonly src: string; readonly around: string | null } | null>(null)
  useEffect(() => {
    if (!wanted || src === "") return
    let isHere = true
    // A photo that doesn't load shows nothing to put colours around.
    surround(src).then((around) => isHere && setMade({ src, around }), () => {})
    return () => void (isHere = false)
  }, [src, wanted])
  return made?.src === src ? made.around : null
}

/** What of a photo stays visible, in words, as where two versions of a Page are compared. */
export const said = (value: unknown): string => {
  const point = pointOf(value)
  return isWhole(value) ? "Das ganze Foto" : point === null ? "Die Mitte" : `Eine Stelle, ${point.x} % von links und ${point.y} % von oben`
}

const within = (value: number) => Math.min(100, Math.max(0, Math.round(value)))

const ARROWS: Readonly<Record<string, readonly [number, number]>> = { ArrowLeft: [-STEP, 0], ArrowRight: [STEP, 0], ArrowUp: [0, -STEP], ArrowDown: [0, STEP] }

export function PhotoPoint(props: { readonly file: Api.MediaFile; readonly shapes: ReadonlyArray<string>; readonly value: unknown; readonly onChange: (value: Point | Whole | null) => void }) {
  const auth = useAtomValue(Panel.authAtom)
  const cuts = auth.kind === "in" ? Dump.cuts(auth.dump, props.shapes) : []
  const { file } = props
  const set = pointOf(props.value)
  const point = set ?? MIDDLE
  const src = file.thumbnail ?? file.url ?? ""
  const whole = isWhole(props.value)
  const around = useSurround(src, whole)
  const shown: CSSProperties = whole ? { objectFit: "contain", ...(around === null ? {} : { background: `url(${around}) center / 100% 100%` }) } : { objectPosition: `${point.x}% ${point.y}%` }
  const change = (x: number, y: number) => props.onChange({ x: within(x), y: within(y) })
  const onKeyDown = (event: KeyboardEvent) => {
    const by = ARROWS[event.key]
    if (by === undefined) return
    event.preventDefault()
    change(point.x + by[0], point.y + by[1])
  }
  if (cuts.length === 0)
    return (
      <div className="pt">
        <img className="nv-photo" src={src} alt="" />
      </div>
    )
  return (
    <div className="pt">
      <p className="hint">Klick auf das, was immer zu sehen sein soll.</p>
      <button
        className="pt-photo"
        type="button"
        aria-label={`Was immer zu sehen sein soll: ${whole ? "das ganze Foto" : `${point.x} % von links, ${point.y} % von oben`}. Pfeiltasten verschieben die Stelle.`}
        onKeyDown={onKeyDown}
        onClick={(event) => {
          // A press by keyboard has no place on the photo.
          if (event.detail === 0) return
          const box = event.currentTarget.getBoundingClientRect()
          change(((event.clientX - box.left) / box.width) * 100, ((event.clientY - box.top) / box.height) * 100)
        }}
      >
        <img src={src} alt="" draggable={false} />
        {!whole && <i className="pt-mark" data-set={set === null ? undefined : ""} style={{ left: `${point.x}%`, top: `${point.y}%` }} aria-hidden="true" />}
      </button>
      <div className="img-acts">
        <button className="btn-sm" type="button" aria-pressed={whole} onClick={() => props.onChange(whole ? null : WHOLE)}>
          Ganzes Foto zeigen
        </button>
        <button className="btn-sm" type="button" disabled={set === null} onClick={() => props.onChange(null)}>
          Zurück zur Mitte
        </button>
      </div>
      <ul className="pt-cuts" aria-label="So schneidet die Website zu">
        {cuts.map(({ label, ratio: [width, height] }) => (
          <li key={label} style={{ width: (width / height) * CUT_HEIGHT }}>
            <img src={src} alt="" style={{ aspectRatio: `${width} / ${height}`, ...shown }} />
            <small>{label}</small>
          </li>
        ))}
      </ul>
    </div>
  )
}
