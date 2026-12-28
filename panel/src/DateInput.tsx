import { useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { type FocusEvent, type MouseEvent, type ReactNode, useRef, useState } from "react"
import { Day } from "./Day.ts"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { Icon } from "./Icon.tsx"

// Dates: a day, with a time of day where the Schema wants one, and the end of what another date begins.

/** The two boxes of a date, each "" while it is empty. A time may stand there before its day does. */
const dayAndTime = (value: unknown): { readonly day: string; readonly time: string } => {
  const text = Predicate.isString(value) ? value : ""
  const at = text.indexOf("T")
  return at === -1 ? { day: text, time: "" } : { day: text.slice(0, at), time: text.slice(at + 1) }
}

/** A day that is none stands there as it was typed, without the letter that parts it from the time. */
const joined = (day: string, time: string) => (time !== "" ? `${day.replaceAll("T", "t")}T${time}` : day === "" ? null : day.replaceAll("T", "t"))

/** Whether a time being typed may be all of it. "1" and "143" are on the way to more, and count once the person leaves. */
const mayBeWhole = (text: string) => /^\d\d$|^\d{4}$|^\d{1,2}[:.,]\d\d$/.test(text.trim())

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
      {...overwritten}
      className={`${props.box.className ?? "in"} time`}
      aria-label={props.label}
      value={typed}
      onChange={(event) => {
        const next = event.currentTarget.value
        setTyped(next)
        if (next.trim() === "") give("")
        else if (mayBeWhole(next)) give(Day.readTime(next) ?? props.value)
      }}
      onBlur={() => {
        // What is no time stays there to be mended, and the Field says so.
        const time = Day.readTime(typed) ?? typed.trim()
        setTyped(time)
        give(time)
        props.box.onBlur?.()
      }}
    />
  )
}

/** A box for a day, written the way people do, with the browser's own calendar behind the button in it. */
export function DayBox(props: { readonly box: Partial<BoxProps>; readonly value: string; readonly min?: string; readonly label?: string; readonly focused?: boolean; /** `time` is one that was written or pasted behind the day. */ readonly onChange: (day: string, time?: string) => void }) {
  const [typed, setTyped] = useState(() => Day.shown(props.value))
  const [shown, setShown] = useState(props.value)
  if (shown !== props.value) {
    setShown(props.value)
    setTyped(Day.shown(props.value))
  }
  const give = (day: string, time?: string) => {
    setShown(day)
    if (day !== props.value || time !== undefined) props.onChange(day, time)
  }
  const { read } = Day
  return (
    <span className="day-box">
      <input
        type="text"
        inputMode="decimal"
        autoComplete="off"
        placeholder="TT.MM.JJJJ"
        {...props.box}
        {...overwritten}
        className={props.box.className ?? "in"}
        aria-label={props.label}
        autoFocus={props.focused}
        value={typed}
        onKeyDown={(event) => {
          const by = event.key === "ArrowUp" ? 1 : event.key === "ArrowDown" ? -1 : 0
          const from = read(typed)?.day
          if (by === 0 || from === undefined) return
          event.preventDefault()
          setTyped(Day.shown(Day.after(from, by)))
          give(Day.after(from, by))
        }}
        onChange={(event) => {
          const next = event.currentTarget.value
          setTyped(next)
          const found = read(next)
          if (next.trim() === "") give("")
          else if (found?.isWhole === true) give(found.day, found.time)
        }}
        onBlur={() => {
          // What is no day stays there to be mended, and the Field says so.
          const day = read(typed)?.day ?? typed.trim()
          setTyped(Day.shown(day))
          give(day)
          props.box.onBlur?.()
        }}
      />
      <span className="day-cal">
        <Icon name="calendar" />
        <input
          type="date"
          tabIndex={-1}
          aria-label="Im Kalender wählen"
          title="Im Kalender wählen"
          value={read(props.value)?.day ?? ""}
          min={props.min}
          max="9999-12-31"
          onChange={(event) => {
            setTyped(Day.shown(event.currentTarget.value))
            give(event.currentTarget.value)
          }}
        />
      </span>
    </span>
  )
}

/** The first press takes all that stands there, to be written over, and the next one puts the cursor where it is. */
const overwritten = {
  onFocus: ({ currentTarget }: FocusEvent<HTMLInputElement>) => {
    currentTarget.select()
    currentTarget.dataset["fresh"] = ""
  },
  onClick: ({ currentTarget }: MouseEvent<HTMLInputElement>) => {
    if (currentTarget.dataset["fresh"] === undefined) return
    delete currentTarget.dataset["fresh"]
    if (currentTarget.selectionStart === currentTarget.selectionEnd) currentTarget.select()
  },
}

/** A day with a time, for a moment that needs both, such as when something goes online. "" while neither stands there. */
export function MomentBox(props: { readonly id: string; readonly timeLabel: string; readonly value: string; readonly focused?: boolean; readonly onChange: (value: string) => void }) {
  const { day, time } = dayAndTime(props.value)
  const write = (nextDay: string, nextTime: string) => props.onChange(joined(nextDay, nextTime) ?? "")
  return (
    <span className="day-time">
      <DayBox box={{ id: props.id }} value={day} focused={props.focused === true} onChange={(next, at) => write(next, at ?? time)} />
      <TimeBox box={{}} label={props.timeLabel} value={time} onChange={(next) => write(day, next)} />
    </span>
  )
}

/** What a `MomentBox` holds: a whole moment, none since it has no day, or undefined for one that is not all there. */
export const momentOf = (value: string): string | null | undefined => {
  const { day, time } = dayAndTime(value)
  return day === "" ? null : /^\d{4}-\d\d-\d\dT\d\d:\d\d$/.test(`${day}T${time}`) ? value : undefined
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
  if (field.withTime === undefined || field.withTime === false) return labeled(<DayBox box={box} value={Predicate.isString(value) ? value : ""} onChange={(next) => write(joined(next, ""))} />)
  const { day, time } = dayAndTime(value)
  const { id: _, ...unnamed } = box
  return labeled(
    <div className="day-time">
      <DayBox box={box} value={day} onChange={(next, at) => write(joined(next, at ?? time))} />
      {/* What is missing or wrong is the day. A time is not wrong for that. */}
      <TimeBox box={Day.read(day) === undefined && (time === "" || Day.readTime(time) !== undefined) ? { ...unnamed, className: "in", "aria-invalid": false } : unnamed} label={`Uhrzeit für „${field.label}“`} value={time} onChange={(next) => write(joined(day, next))} />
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
        <DayBox
          box={hasTimes ? unnamed : box}
          value={day}
          min={from}
          focused={opened}
          {...(hasTimes ? { label: `Tag für „${field.label}“` } : {})}
          onChange={(next, at) => write(joined(next, hasTimes ? (at ?? time) : ""))}
        />
      )}
    </>,
  )
}
