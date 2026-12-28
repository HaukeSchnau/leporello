import { useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { type ReactNode, useRef, useState } from "react"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"

// Dates: a day, with a time of day where the Schema wants one, and the end of what another date begins.

/** The two boxes of a date, each "" while it is empty. A time may stand there before its day does. */
const dayAndTime = (value: unknown): { readonly day: string; readonly time: string } => {
  const text = Predicate.isString(value) ? value : ""
  const at = text.indexOf("T")
  return at === -1 ? { day: text, time: "" } : { day: text.slice(0, at), time: text.slice(at + 1) }
}

const joined = (day: string, time: string) => (time !== "" ? `${day}T${time}` : day === "" ? null : day)

/** The time someone wrote as "14", "14:30", "14.30", "1430" or "14 Uhr", or undefined for what is none. */
const readTime = (text: string): string | undefined => {
  const match = /^(\d{1,2})(?:\s*(?:[:.,h]|uhr)?\s*(\d{2}))?\s*(?:uhr|h)?$/i.exec(text.trim())
  return match === null || Number(match[1]) > 23 || Number(match[2] ?? 0) > 59 ? undefined : `${match[1]?.padStart(2, "0")}:${match[2] ?? "00"}`
}

/** Whether a time being typed may be all of it. "1" and "143" are on the way to more, and count once the person leaves. */
const mayBeWhole = (text: string) => /^\d\d$|^\d{4}$|^\d{1,2}[:.,]\d\d$/.test(text.trim())

/** What a browser gives while someone types a year: 2027 goes through 0002, 0020 and 0202. None of them is meant. */
const isTyping = (value: string) => value.startsWith("0")

/** The date someone leaves with a year of two digits or three: "27" is 2027. */
const wholeYear = (value: string) => (value.startsWith("00") ? `20${value.slice(2)}` : value)

interface BoxProps {
  readonly id?: string
  readonly className: string
  readonly "aria-invalid": boolean
  readonly "aria-describedby": string
  readonly onBlur: () => void
}

/** A box for a time of day, written the way people do. A browser's own box takes no time without its minutes, and Tab stays in it. */
function TimeBox(props: { readonly box: Partial<BoxProps>; readonly label?: string; readonly value: string; readonly onChange: (time: string) => void }) {
  const [typed, setTyped] = useState(props.value)
  const [shown, setShown] = useState(props.value)
  if (shown !== props.value) {
    setShown(props.value)
    setTyped(props.value)
  }
  const give = (time: string) => {
    setShown(time)
    if (time !== props.value) props.onChange(time)
  }
  return (
    <input
      type="text"
      inputMode="decimal"
      autoComplete="off"
      placeholder="Uhrzeit"
      {...props.box}
      className={`${props.box.className ?? "in"} time`}
      aria-label={props.label}
      value={typed}
      onChange={(event) => {
        const next = event.currentTarget.value
        setTyped(next)
        if (next.trim() === "") give("")
        else if (mayBeWhole(next)) give(readTime(next) ?? props.value)
      }}
      onBlur={() => {
        // What is no time stays there to be mended, and the Field says so.
        const time = readTime(typed) ?? typed.trim()
        setTyped(time)
        give(time)
        props.box.onBlur?.()
      }}
    />
  )
}

/** A browser's own box for a date. It gives the date on once its year is one. */
function DateBox(props: { readonly type: "date" | "datetime-local"; readonly box: BoxProps; readonly value: string; readonly min?: string; readonly label?: string; readonly focused?: boolean; readonly onChange: (value: string) => void }) {
  const [typed, setTyped] = useState(props.value)
  const [shown, setShown] = useState(props.value)
  if (shown !== props.value) {
    setShown(props.value)
    setTyped(props.value)
  }
  const give = (value: string) => {
    setShown(value)
    props.onChange(value)
  }
  return (
    <input
      type={props.type}
      {...props.box}
      value={typed}
      min={props.min}
      // Four digits for the year, where a browser would take six.
      max={props.type === "date" ? "9999-12-31" : "9999-12-31T23:59"}
      aria-label={props.label}
      autoFocus={props.focused}
      onChange={(event) => {
        const next = event.currentTarget.value
        setTyped(next)
        if (!isTyping(next)) give(next)
      }}
      onBlur={() => {
        if (isTyping(typed)) {
          setTyped(wholeYear(typed))
          give(wholeYear(typed))
        }
        props.box.onBlur()
      }}
    />
  )
}

interface DateProps {
  readonly field: Dump.DateField
  readonly path: string
  readonly controller: Editor.Controller
  readonly box: BoxProps
  /** Puts the label, the problem and the help around the boxes. */
  readonly labeled: (boxes: ReactNode) => ReactNode
}

/** A date Field. One that ends what another begins asks for no more than the time, and for a day only when it is another one. */
export function DateInput(props: DateProps) {
  const start = useAtomValue(Editor.startAtom(props.path))
  return start === null ? <OwnDate {...props} /> : <EndDate {...props} start={start} />
}

/** The last value that had a day: while one is typed anew there is none for a moment. */
const useLastDay = (value: unknown) => {
  const last = useRef(value)
  if (dayAndTime(value).day !== "") last.current = value
  return last.current
}

function OwnDate({ field, path, controller, box, labeled }: DateProps) {
  const value = useAtomValue(Editor.valueAtom(path))
  // The day the ends beside it were read against.
  const last = useLastDay(value)
  const write = (next: string | null) => controller.writeDate(path, next, last)
  if (field.withTime !== "optional")
    return labeled(<DateBox type={field.withTime === true ? "datetime-local" : "date"} box={box} value={Predicate.isString(value) ? value : ""} onChange={(next) => write(next === "" ? null : next)} />)
  const { day, time } = dayAndTime(value)
  const { id: _, ...unnamed } = box
  return labeled(
    <div className="day-time">
      <DateBox type="date" box={box} value={day} onChange={(next) => write(joined(next, time))} />
      {/* What is missing is the day. A time nobody has to give is not wrong for that. */}
      <TimeBox box={day === "" && time === "" ? { ...unnamed, className: "in", "aria-invalid": false } : unnamed} label={`Uhrzeit für „${field.label}“`} value={time} onChange={(next) => write(joined(day, next))} />
    </div>,
  )
}

/**
 * The end of what `start` begins, `start` being "" while there is none. It looks the same whatever stands in the start,
 * so nothing moves while someone types that: a time, where the Field has one, and a tick for an end on another day,
 * which brings the box for it. That day starts from the start's, so nobody types the date twice.
 */
function EndDate({ field, path, controller, box, labeled, start }: DateProps & { readonly start: string }) {
  const value = useAtomValue(Editor.valueAtom(path))
  const from = dayAndTime(useLastDay(start)).day
  const { day, time } = dayAndTime(value)
  const [opened, setOpened] = useState(false)
  // An undo that takes the end's day away takes the tick along. A day being typed anew is only gone for a moment.
  const [shown, setShown] = useState(value)
  if (shown !== value) {
    setShown(value)
    if (day === "") setOpened(false)
  }
  const hasTimes = field.withTime !== undefined && field.withTime !== false
  const isElsewhere = opened || (day !== "" && day !== from)
  const write = (next: string | null) => {
    setShown(next)
    controller.writeDate(path, next, value)
  }
  const along = useAtomValue(Editor.alongAtom(path))
  const { id, ...unnamed } = box
  return labeled(
    <>
      <div className="end">
        {hasTimes && <TimeBox box={box} value={time} onChange={(next) => write(isElsewhere ? joined(day, next) : next === "" ? null : joined(from, next))} />}
        <label className="chk">
          <input
            type="checkbox"
            id={hasTimes || isElsewhere ? undefined : id}
            checked={isElsewhere}
            onChange={(event) => {
              const elsewhere = event.currentTarget.checked
              setOpened(elsewhere)
              write(elsewhere || time !== "" ? joined(from, time) : null)
              controller.settle()
            }}
          />
          {hasTimes ? "An einem anderen Tag" : "Dauert mehrere Tage"}
        </label>
        {/* On the line of the label, where it moves nothing. */}
        {along && <small className="end-along" role="status">mit dem Beginn verschoben</small>}
      </div>
      {isElsewhere && (
        <DateBox
          type="date"
          box={hasTimes ? unnamed : box}
          value={day}
          min={from}
          focused={opened}
          {...(hasTimes ? { label: `Tag für „${field.label}“` } : {})}
          onChange={(next) => write(joined(next, time))}
        />
      )}
    </>,
  )
}
