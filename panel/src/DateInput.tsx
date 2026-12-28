import { useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { type ReactNode, useRef, useState } from "react"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"

// Dates: a day, with a time of day where the Schema wants one, and the end of what another date begins.

/** The two boxes of a date. The time is null while none is wanted. */
const dayAndTime = (value: unknown): { readonly day: string; readonly time: string | null } => {
  const [day = "", time = null] = Predicate.isString(value) ? value.split("T") : []
  return { day, time }
}

const joined = (day: string, time: string | null) => (day === "" ? null : time ? `${day}T${time}` : day)

/** What a browser gives while someone types a year: 2027 goes through 0002, 0020 and 0202. None of them is meant. */
const isTyping = (value: string) => value.startsWith("0")

/** The date someone leaves with a year of two digits or three: "27" is 2027. */
const wholeYear = (value: string) => (value.startsWith("00") ? `20${value.slice(2)}` : value)

interface BoxProps {
  readonly id: string
  readonly className: string
  readonly "aria-invalid": boolean
  readonly "aria-describedby": string
  readonly onBlur: () => void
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

/** A date Field. One that ends what another begins asks for no more than what the start leaves open. */
export function DateInput(props: DateProps) {
  const start = useAtomValue(Editor.startAtom(props.path))
  // While the start is typed anew it is none for a moment, and the end stays what it is.
  const last = useRef(start)
  if (start !== null) last.current = start
  return last.current === null ? <OwnDate {...props} /> : <EndDate {...props} start={last.current} />
}

function OwnDate({ field, path, controller, box, labeled }: DateProps) {
  const value = useAtomValue(Editor.valueAtom(path))
  // The day the ends beside it were read against, also while the box is empty for a moment.
  const last = useRef(value)
  if (value !== null) last.current = value
  const write = (next: string | null) => controller.writeDate(path, next, last.current)
  if (field.withTime !== "optional")
    return labeled(<DateBox type={field.withTime === true ? "datetime-local" : "date"} box={box} value={Predicate.isString(value) ? value : ""} onChange={(next) => write(next === "" ? null : next)} />)
  return labeled(<DayAndTime field={field} box={box} value={value} controller={controller} onChange={write} />)
}

/** A day with a time only when the person wants one: a browser's own box for both can't leave the time out. */
function DayAndTime(props: { readonly field: Dump.DateField; readonly box: BoxProps; readonly value: unknown; readonly min?: string; readonly focused?: boolean; readonly controller: Editor.Controller; readonly onChange: (value: string | null) => void }) {
  const { box, value, controller } = props
  // What the boxes hold is more than the value: a day that is being typed anew is none for a moment, and keeps its time.
  const [typed, setTyped] = useState(() => dayAndTime(value))
  const [shown, setShown] = useState(value)
  if (shown !== value) {
    setShown(value)
    setTyped(dayAndTime(value))
  }
  const write = (next: typeof typed) => {
    setTyped(next)
    setShown(joined(next.day, next.time))
    props.onChange(joined(next.day, next.time))
  }
  const { id: _, ...unnamed } = box
  return (
    <>
      <DateBox type="date" box={box} value={typed.day} {...(props.min === undefined ? {} : { min: props.min })} focused={props.focused === true} onChange={(day) => write({ ...typed, day })} />
      <div className="day-time" role="group" aria-label={`Uhrzeit für „${props.field.label}“`}>
        <label className="chk">
          <input
            type="checkbox"
            checked={typed.time !== null}
            onChange={(event) => {
              write({ ...typed, time: event.currentTarget.checked ? "" : null })
              controller.settle()
            }}
          />
          Mit Uhrzeit
        </label>
        {typed.time !== null && <input type="time" {...unnamed} aria-label="Uhrzeit" value={typed.time} onChange={(event) => write({ ...typed, time: event.currentTarget.value })} />}
      </div>
    </>
  )
}

/**
 * The end of what `start` begins. On the start's own day a time is all it takes, and where there are no times,
 * nothing. Another day starts from the start's, so nobody types the date twice.
 */
function EndDate({ field, path, controller, box, labeled, start }: DateProps & { readonly start: string }) {
  const value = useAtomValue(Editor.valueAtom(path))
  const from = dayAndTime(start)
  const own = dayAndTime(value)
  const isElsewhere = value !== null && own.day !== from.day
  const [opened, setOpened] = useState(false)
  const hasTimes = field.withTime !== undefined && field.withTime !== false && from.time !== null
  const write = (next: string | null) => {
    controller.writeDate(path, next, value)
  }

  if (isElsewhere || opened)
    return labeled(
      <>
        {field.withTime === "optional" ? (
          <DayAndTime field={field} box={box} value={value} min={from.day} focused={opened} controller={controller} onChange={write} />
        ) : (
          <DateBox
            type={field.withTime === true ? "datetime-local" : "date"}
            box={box}
            value={Predicate.isString(value) ? value : ""}
            min={field.withTime === true ? start : from.day}
            focused={opened}
            onChange={(next) => write(next === "" ? null : next)}
          />
        )}
        <button
          className="chipbtn end-day"
          type="button"
          onClick={() => {
            setOpened(false)
            write(hasTimes && own.time ? `${from.day}T${own.time}` : null)
            controller.settle()
          }}
        >
          Am selben Tag
        </button>
      </>,
    )
  return labeled(
    <div className="end">
      {hasTimes ? <input type="time" {...box} className={`${box.className} end-time`} value={own.time ?? ""} onChange={(event) => write(event.currentTarget.value === "" ? null : `${from.day}T${event.currentTarget.value}`)} /> : <span id={box.id}>Am selben Tag</span>}
      <button
        className="chipbtn end-day"
        type="button"
        onClick={() => {
          setOpened(true)
          write(joined(from.day, own.time))
          controller.settle()
        }}
      >
        {hasTimes ? "An einem anderen Tag" : "Dauert mehrere Tage"}
      </button>
    </div>,
  )
}
