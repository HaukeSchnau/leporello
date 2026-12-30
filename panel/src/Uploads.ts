import * as Data from "effect/Data"
import * as Effect from "effect/Effect"
import * as Exit from "effect/Exit"
import * as Result from "effect/Result"
import * as Schema from "effect/Schema"
import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import { Api } from "./Api.ts"
import { Downscale } from "./Downscale.ts"
import { FieldPath } from "./FieldPath.ts"
import { Kept } from "./Kept.ts"
import { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"
import { Newer } from "./Newer.ts"

// The files on their way to the server, from the library and from every Field. They go up one after the
// other, the next while the server resizes the last, and go on wherever the person works in the panel. One
// that is refused or breaks off doesn't stop the rest. Those on their way together go online together, once
// the last is there; the person has each in the library, and in a draft, as soon as it is stored.

export type State =
  | { readonly kind: "waiting" }
  /** Nothing is sent before the person has said whether it is the new version of `older`, which the website has. */
  | { readonly kind: "asking"; readonly upload: File; readonly older: Api.MediaFile }
  /** The browser shrinks a photo. */
  | { readonly kind: "preparing" }
  | { readonly kind: "sending"; readonly percent: number }
  /** The server has all of it and checks, resizes and stores it, which nothing can take back. */
  | { readonly kind: "storing" }
  /** In the library, for a list on a Page that is not open. It goes into the list once the Page is. */
  | { readonly kind: "held"; readonly file: string; readonly note: string | null }
  | { readonly kind: "done"; readonly file: string; readonly note: string | null }
  /** `again`: sending the same file again may work. */
  | { readonly kind: "failed"; readonly message: string; readonly again: boolean }

export interface Upload {
  readonly id: number
  /** The file's name on the person's device. */
  readonly name: string
  /** Where it was chosen: LIBRARY, or a Field by at(). */
  readonly place: string
  /** The list that gets an entry for it, with its Page and the files chosen with it. */
  readonly list?: List | undefined
  /** The file it is a new version of, with what that is called, when it is no file of its own. */
  readonly exchanges?: Exchanged | undefined
  /** What the server knows it by, however often it is sent. */
  readonly key: string
  readonly state: State
}

export interface Exchanged {
  readonly file: string
  readonly title: string
}

/** What follows once the server has a new version, until the person sees it. */
type Arrived = (stored: Api.NewVersion) => Promise<void>

interface List {
  readonly record: string
  /** What the Page is called. */
  readonly title: string
  readonly batch: string
}

export const uploadsAtom = Atom.make<ReadonlyArray<Upload>>([]).pipe(Atom.keepAlive)

/** The library as the place an upload was started from. */
export const LIBRARY = "library"

/** A Field as the place an upload was started from: the same path may be on every Page. */
export const at = (record: string | null, path: string) => `${record} ${path}`

/** The record an upload was started from, or null for the library. */
export const recordOf = (upload: Upload): string | null => (upload.place === LIBRARY ? null : (upload.place.split(" ")[0] ?? null))

/** Whether the file still goes up. */
export const isActive = ({ state }: Upload) => state.kind !== "done" && state.kind !== "failed" && state.kind !== "held" && state.kind !== "asking"

/** Whether a new version of the file goes up. */
export const exchangingAtom = Atom.family((file: string) => Atom.make((get) => get(uploadsAtom).some((upload) => upload.exchanges?.file === file && isActive(upload))))

/** Whether something still happens to the file, by itself or once the person has answered. */
export const isPending = (upload: Upload) => isActive(upload) || upload.state.kind === "held" || upload.state.kind === "asking"

/** Whether files are stored that go online with the rest of their upload. */
export const waitingAtom = Atom.make(false).pipe(Atom.keepAlive)

/** Whether the panel knows what the browser kept from the visit before. Until then nobody can say that nothing is on its way. */
export const knownAtom = Atom.make(false).pipe(Atom.keepAlive)

/** New versions another tab of this browser is sending, as far as this one knows. */
export const elsewhereAtom = Atom.make<ReadonlyArray<Exchanged & { readonly key: string }>>([]).pipe(Atom.keepAlive)

/** Where an upload is shown: the file it is a new version of, the Page it was started from, or the library. */
export const hrefOf = (upload: Upload): string => {
  const record = recordOf(upload)
  return upload.exchanges !== undefined ? `#/medien/${upload.exchanges.file}` : record !== null ? `#/seiten/${record}` : "#/medien"
}

/** What the last session left undone, a sentence each, until the person has read it. Empty while the panel still asks the server. */
export const leftAtom = Atom.make<ReadonlyArray<string>>([]).pipe(Atom.keepAlive)

/**
 * A file the last session didn't finish with. `fate` is what the panel knew as the session ended: whether the
 * server has the file, or `unsure` when its answer never came. The panel says nothing of it before it has asked.
 */
const LeftFile = Schema.Struct({
  key: Schema.String,
  name: Schema.String,
  /** When the session ended, in milliseconds. */
  at: Schema.Number,
  fate: Schema.Literals(["missing", "stored", "unsure"]),
  /** Where it was to go: the library alone, a list on a Page, or another Field. A new version of a file goes on by itself (Kept.ts), and counts as one for the library when it can't. */
  into: Schema.Literals(["library", "list", "field"]),
  /** What the list's Page is called. */
  title: Schema.NullOr(Schema.String),
})
interface LeftFile extends Schema.Schema.Type<typeof LeftFile> {}
const Left = Schema.fromJsonString(Schema.Array(LeftFile))

/** How long the server can say what became of an upload (src/Media/Receipts.php). */
const KNOWN_DAYS = 30

const names = (some: ReadonlyArray<LeftFile>) => some.map(({ name }) => `„${name}“`).join(", ")
const countOf = (some: ReadonlyArray<LeftFile>, verb: readonly [string, string]) => (some.length === 1 ? `1 Datei ${verb[0]}` : `${some.length} Dateien ${verb[1]}`)

/** What a session that ended left undone, a sentence each. */
const told = (files: ReadonlyArray<LeftFile>): ReadonlyArray<string> => {
  const missing = files.filter(({ fate }) => fate === "missing")
  const unsure = files.filter(({ fate }) => fate === "unsure")
  const stored = files.filter(({ fate }) => fate === "stored")
  const loose = stored.filter(({ into }) => into === "field")
  const listed = stored.filter(({ into }) => into === "list")
  return [
    ...(missing.length === 0 ? [] : [`Beim letzten Mal ${missing.length === 1 ? "war 1 Datei" : `waren ${missing.length} Dateien`} noch nicht hochgeladen: ${names(missing)}.`]),
    ...[...new Set(listed.map(({ title }) => title))].map((title) => {
      const some = listed.filter((file) => file.title === title)
      return `${countOf(some, ["ist", "sind"])} hochgeladen, aber noch nicht auf der Seite „${title}“: ${names(some)}.`
    }),
    ...(loose.length === 0 ? [] : [`${countOf(loose, ["ist", "sind"])} hochgeladen, aber noch nicht eingesetzt: ${names(loose)}.`]),
    ...(unsure.length === 0 ? [] : [`Ob ${names(unsure)} noch hochgeladen ${unsure.length === 1 ? "wurde" : "wurden"}, lässt sich nicht mehr sagen. Schau bitte bei den Fotos und Dokumenten nach.`]),
  ]
}

/** What the library's list says of a file it has already. A Field simply takes that one. */
export const KNOWN = "Schon da"

/** What the person is told about a PDF whose text Leporello could not read. */
export const PDF_UNREAD = "Den Text dieser PDF konnte Leporello nicht lesen. Die Suche findet sie über ihren Titel."

/** A file larger than the host takes, which is not sent. */
class TooLarge extends Data.TaggedError("Uploads.TooLarge")<{ readonly bytes: number; readonly most: number; readonly wav: boolean }> {}

/** A file of a kind its Field doesn't take, which is not sent. */
class WrongKind extends Data.TaggedError("Uploads.WrongKind")<{ readonly kinds: ReadonlyArray<Kind.Kind> }> {}

type Refusal = Api.Unauthorized | Api.Refused | Api.Invalid | Api.Stale | Api.Conflicted | Api.Offline

interface Ready {
  readonly bytes: Blob
  readonly name: string
}
type Transmit<A> = (file: Ready, onProgress: (sent: number) => void, key: string) => Effect.Effect<A, Refusal>

/** One being sent, and one the server has. More would each hold a PHP process of the host while they wait. */
const AT_ONCE = 2

/** How long until the panel tries again to put stored files online. */
const RETRY_MS = 5000

/** Why a file could not be sent, in the person's words. */
const failed = (failure: TooLarge | WrongKind | Downscale.Unreadable | Refusal): State & { readonly kind: "failed" } => {
  const say = (message: string, again = false) => ({ kind: "failed", message, again }) as const
  switch (failure._tag) {
    case "Uploads.TooLarge":
      return say(`Diese Datei hat ${Kind.size(failure.bytes)}. Der Server nimmt solche Dateien nur bis ${Kind.limit(failure.most)}.${failure.wav ? ` ${Kind.WAV_IS_LARGE}` : ""}`)
    case "Uploads.WrongKind":
      return say(`Diese Art von Datei passt nicht in dieses Feld. Es nimmt: ${failure.kinds.map((kind) => Kind.PLURAL[kind]).join(", ")}.`)
    case "Downscale.Unreadable":
      return say("Diese Datei ist kein Bild, das dein Browser öffnen kann, und keine PDF-, MP3-, M4A-, WAV- oder MP4-Datei.")
    case "Api.Unauthorized":
      return say("Deine Sitzung ist abgelaufen.", true)
    case "Api.Refused":
      // A gateway that gave up, or a file that did not arrive whole.
      return say(failure.message, failure.status === 400 || failure.status >= 500)
    case "Api.Offline":
      return say("Die Verbindung ist abgebrochen.", true)
    case "Api.Invalid":
    case "Api.Stale":
    case "Api.Conflicted":
      return say("Der Server konnte die Datei nicht aufnehmen.", true)
  }
}

export const make = (options: { readonly registry: AtomRegistry.AtomRegistry; readonly csrf: string; readonly account: string; readonly onUnauthorized: (failure: Api.Unauthorized) => void; /** Saves what the person typed, before the server writes a new version into the same draft. */ readonly save: () => Promise<unknown> }) => {
  const { registry, csrf } = options
  /** What sends each file that is not settled, or failed and may be sent again. */
  const jobs = new Map<number, (signal: AbortSignal) => Promise<State>>()
  /** Puts each held file into its list, and says whether it could. */
  const takers = new Map<number, () => boolean>()
  let ids = 0
  /** What breaks each file off that is on its way. */
  const running = new Map<number, AbortController>()
  /** Counts the files that wait to go online, or may, so that one stored while others go is not taken for one of them. */
  let stored = 0
  let retry: ReturnType<typeof setTimeout> | undefined
  /** The files the server may have though no answer says so: on their way, or their answer got lost. */
  const unsure = new Set<number>()
  // Such a file may wait on the server for the rest of its upload, so going online asks for it too.
  let mayWait = false
  let isOver = false
  let asking: ReturnType<typeof setTimeout> | undefined

  const change = (id: number, state: State) => registry.update(uploadsAtom, (uploads) => uploads.map((upload) => (upload.id === id ? { ...upload, state } : upload)))
  /** The browser keeps an upload no longer: it arrived, or the person gave it up. */
  const settled = (key: string) => {
    void Kept.drop(key)
    Kept.release(key)
  }
  const drop = (gone: (upload: Upload) => boolean) =>
    registry.update(uploadsAtom, (uploads) => {
      for (const { id, key, exchanges } of uploads.filter(gone)) {
        jobs.delete(id)
        takers.delete(id)
        if (exchanges === undefined) continue
        if (isOver) Kept.release(key)
        else settled(key)
      }
      return uploads.filter((upload) => !gone(upload))
    })

  /** Takes every settled file off the list, at one place or everywhere. */
  const clear = (place?: string) => drop((upload) => !isPending(upload) && (place === undefined || upload.place === place))

  /** Takes what a Field shows itself off its list once all its files are there. The library's list leads to each of them, so it stays. */
  const tidy = () => {
    const uploads = registry.get(uploadsAtom)
    const open = new Set(uploads.filter((upload) => isPending(upload) || upload.state.kind === "failed").map((upload) => upload.place))
    drop((upload) => upload.place !== LIBRARY && !open.has(upload.place) && upload.state.kind === "done" && upload.state.note === null)
  }

  /** The files the person was told of that lost their bytes. The server names each until it hears that they have read it. */
  const named = new Set<string>()
  const tellLost = (lost: ReadonlyArray<{ readonly id: string; readonly title: string }>) => {
    const titles = lost.filter(({ id }) => !named.has(id)).map(({ title }) => title)
    if (titles.length === 0) return
    for (const { id } of lost) named.add(id)
    const names = titles.map((title) => `„${title}“`).join(", ")
    const sentence = `${names} ${titles.length === 1 ? "ist" : "sind"} auf dem Server nicht mehr vollständig und konnte${titles.length === 1 ? "" : "n"} nicht online gehen. Lade ${titles.length === 1 ? "die Datei" : "die Dateien"} bitte noch einmal hoch.`
    registry.update(leftAtom, (left) => [...left, sentence])
    Library.refresh(registry)
  }

  /** Puts every stored file online that waits, as one Change set, and tries again while the server can't be reached. */
  const publishWaiting = async (): Promise<void> => {
    clearTimeout(retry)
    if (!registry.get(waitingAtom) && !mayWait) return
    const upTo = stored
    const result = await Effect.runPromise(Effect.result(Api.publishFiles({ csrf })))
    if (isOver) return
    if (Result.isSuccess(result)) {
      tellLost(result.success)
      if (upTo !== stored) return
      registry.set(waitingAtom, false)
      mayWait = false
      return
    }
    const failure = result.failure
    if (failure._tag === "Api.Unauthorized") return options.onUnauthorized(failure)
    if (failure._tag === "Api.Offline" || (failure._tag === "Api.Refused" && failure.status >= 500)) {
      retry = setTimeout(goOnline, RETRY_MS)
      return
    }
    registry.set(waitingAtom, false)
    mayWait = false
    registry.update(leftAtom, (left) => [...left, `Deine Dateien sind hochgeladen, aber noch nicht online. ${failure._tag === "Api.Refused" ? failure.message : "Lade die Seite neu, um es noch einmal zu versuchen."}`])
  }

  /** The same once no file is on its way any more. */
  const goOnline = () => {
    if (!registry.get(uploadsAtom).some(isActive)) void publishWaiting()
  }

  /** Whether other files go up beside the one that is about to, or wait for it already, as far as the panel knows. */
  const isOneOfSeveral = () => registry.get(waitingAtom) || mayWait || registry.get(uploadsAtom).filter(isActive).length > 1

  const waits = () => {
    stored++
    registry.set(waitingAtom, true)
  }

  /** Sends the next file, unless one is being sent. */
  const work = (): void => {
    const uploads = registry.get(uploadsAtom)
    const next = uploads.find((upload) => upload.state.kind === "waiting")
    const job = next === undefined ? undefined : jobs.get(next.id)
    if (next === undefined || job === undefined || running.size >= AT_ONCE || uploads.some((upload) => running.has(upload.id) && upload.state.kind !== "storing")) return
    const stop = new AbortController()
    running.set(next.id, stop)
    void job(stop.signal).then((state) => {
      running.delete(next.id)
      if (!stop.signal.aborted) change(next.id, state)
      // One that was refused stays too: what became of it is there to read until the person closes that.
      if (next.exchanges !== undefined && !stop.signal.aborted && state.kind === "done") settled(next.key)
      tidy()
      work()
      goOnline()
    })
  }

  /** Breaks files off. The server may have one of them already, which then goes online with the others. */
  const breakOff = (gone: (id: number) => boolean) => {
    for (const [id, stop] of running) {
      if (!gone(id)) continue
      stop.abort()
      stored++
      mayWait = true
    }
  }

  /** A photo shrunk in the browser, or another file as it is, unless its place or the host doesn't take it: then nothing is sent. */
  const prepared = (file: File, kinds: ReadonlyArray<Kind.Kind>) =>
    Effect.gen(function* () {
      const asItIs = yield* Kind.asItIs(file)
      const kind = asItIs ?? "image"
      if (!kinds.includes(kind)) return yield* new WrongKind({ kinds })
      const ready = asItIs === null ? yield* Downscale.shrink(file) : { bytes: file, name: file.name }
      const library = registry.get(Library.libraryAtom)
      const most = library.kind === "loaded" ? library.maxBytes[kind] : Number.POSITIVE_INFINITY
      return ready.bytes.size > most ? yield* new TooLarge({ bytes: ready.bytes.size, most, wav: /\.wav$/i.test(file.name) }) : ready
    })

  // Kept past the tab, whose files may have been on their way as it closed.
  const leftKey = `leporello.unsent.${options.account}`
  const readLeft = (): ReadonlyArray<LeftFile> => {
    try {
      return Schema.decodeUnknownSync(Left)(localStorage.getItem(leftKey) ?? "[]").filter(({ at }) => Date.now() - at < KNOWN_DAYS * 86_400_000)
    } catch {
      return []
    }
  }
  const writeLeft = (left: ReadonlyArray<LeftFile>) => {
    try {
      if (left.length === 0) localStorage.removeItem(leftKey)
      else localStorage.setItem(leftKey, JSON.stringify(left))
    } catch {
      // Without storage the next login hears nothing of it.
    }
  }

  /** The files that only unsaved edits put on a Page, once those went with a session that was ended; null while the browser keeps them. */
  let forgotten: ReadonlySet<string> | null = null

  /**
   * What becomes of the files as the session ends. A refused one was told as it was refused, and one that is where it
   * belongs needs no word. A new version goes on by itself, unless the session was ended and the browser keeps nothing.
   */
  const leftNow = (): ReadonlyArray<LeftFile> =>
    registry.get(uploadsAtom).flatMap((upload) => {
      const { id, key, name, place, list, exchanges, state } = upload
      const isLoose = state.kind === "done" && exchanges === undefined && forgotten?.has(state.file) === true
      if ((exchanges !== undefined && forgotten === null) || (state.kind === "done" && !isLoose) || (state.kind === "failed" && !state.again)) return []
      const fate = state.kind === "held" || isLoose ? "stored" : unsure.has(id) ? "unsure" : "missing"
      return [{ key, name, at: Date.now(), fate, into: list !== undefined ? "list" : place === LIBRARY || exchanges !== undefined ? "library" : "field", title: list?.title ?? null } as const]
    })

  /** Says what the last session left undone, once the server said which files it has. */
  const tell = async (): Promise<void> => {
    const left = readLeft()
    const keys = left.filter(({ fate }) => fate === "unsure").map(({ key }) => key)
    const answer = keys.length === 0 ? Result.succeed<ReadonlyArray<string>>([]) : await Effect.runPromise(Effect.result(Api.storedUploads({ csrf, keys })))
    if (isOver) return
    if (Result.isFailure(answer)) {
      const failure = answer.failure
      if (failure._tag === "Api.Unauthorized") return options.onUnauthorized(failure)
      if (failure._tag === "Api.Offline" || (failure._tag === "Api.Refused" && failure.status >= 500)) {
        asking = setTimeout(() => void tell(), RETRY_MS)
        return
      }
    }
    const settled = Result.isFailure(answer) ? left : left.map((file) => (keys.includes(file.key) ? { ...file, fate: answer.success.includes(file.key) ? ("stored" as const) : ("missing" as const) } : file))
    writeLeft(settled.filter((file) => told([file]).length > 0))
    registry.update(leftAtom, (now) => [...told(settled), ...now])
  }

  /** Queues the files. `done` gets each answer as it comes, with the file's place among `files`, and says what became of it. */
  const add = <A>(
    files: ReadonlyArray<File>,
    place: string,
    kinds: ReadonlyArray<Kind.Kind>,
    transmit: Transmit<A>,
    done: (answer: A, index: number, id: number) => State | Promise<State>,
    more: { readonly list?: List | undefined; readonly exchanges?: Exchanged; readonly key?: string; readonly older?: (file: File) => Api.MediaFile | null },
  ) => {
    clear(place)
    const added = files.map((file, index): Upload => {
      const id = ++ids
      const key = more.key ?? FieldPath.ulid()
      const onProgress = (sent: number) => {
        change(id, sent === 1 ? { kind: "storing" } : { kind: "sending", percent: Math.floor(sent * 100) })
        work()
      }
      jobs.set(id, async (signal) => {
        change(id, { kind: "preparing" })
        const wasSent = unsure.has(id)
        const sending = (ready: Ready) => {
          unsure.add(id)
          return transmit(ready, onProgress, key)
        }
        const exit = await Effect.runPromiseExit(Effect.result(prepared(file, kinds).pipe(Effect.flatMap(sending))), { signal })
        if (Exit.isFailure(exit)) return failed(new Api.Offline({ cause: exit.cause }))
        if (Result.isSuccess(exit.value)) return done(exit.value.success, index, id)
        const failure = exit.value.failure
        // A gateway that gave up, or an answer the panel can't read, says nothing of the file.
        const isHeard = failure._tag !== "Api.Offline" && !(failure._tag === "Api.Refused" && (failure.status < 400 || failure.status >= 500))
        // An answer that says no counts for this time alone: one sent before may have arrived.
        if (isHeard && !wasSent) unsure.delete(id)
        if (!isHeard && unsure.has(id)) {
          stored++
          mayWait = true
        }
        if (failure._tag === "Api.Unauthorized") options.onUnauthorized(failure)
        return failed(failure)
      })
      const older = more.older?.(file) ?? null
      return { id, key, name: file.name, place, list: more.list, exchanges: more.exchanges, state: older === null ? { kind: "waiting" } : { kind: "asking", upload: file, older } }
    })
    registry.update(uploadsAtom, (uploads) => [...uploads, ...added])
    work()
    return added
  }

  // It is on its way until the file shows it, so that the old version stands nowhere as if nothing had happened.
  const toVersion = (file: File, exchanges: Exchanged, done: Arrived, key?: string) =>
    add([file], at(exchanges.file, "$file"), Kind.ALL, (ready, onProgress, key) => Effect.promise(options.save).pipe(Effect.andThen(Api.newVersion({ csrf, id: exchanges.file, file: ready, onProgress, key }))), async (answer) => {
      await done(answer)
      return { kind: "done", file: exchanges.file, note: answer.text === false ? PDF_UNREAD : null }
    }, { exchanges, ...(key === undefined ? {} : { key }) })

  return {
    /**
     * Adds files to the library, which go online together. For one the library has, `done` gets that one. For the
     * files of a list it says whether the list took it, and gets the file again once deliver() is called. One that is
     * likely the new version of a document on the website waits for the person to say so (answer()).
     */
    toLibrary: (
      files: ReadonlyArray<File>,
      from: {
        readonly place: string
        readonly kinds?: ReadonlyArray<Kind.Kind>
        readonly list?: List
        readonly done: (file: Api.MediaFile, note: string | null, index: number) => boolean | void
      },
    ) =>
      add(
        files,
        from.place,
        from.kinds ?? Kind.ALL,
        (file, onProgress, key) => Api.upload({ csrf, file, onProgress, key, more: isOneOfSeveral() }),
        (answer, index, id) => {
          if (answer.waits === true) waits()
          Library.added(registry, answer.media, answer.known === true)
          const note = answer.known === true ? (from.place === LIBRARY ? KNOWN : null) : answer.text === false ? PDF_UNREAD : null
          const take = () => from.done(answer.media, note, index) !== false
          if (take()) return { kind: "done", file: answer.media.id, note }
          takers.set(id, take)
          return { kind: "held", file: answer.media.id, note }
        },
        {
          list: from.list,
          older: (file) => {
            const library = registry.get(Library.libraryAtom)
            return library.kind === "loaded" ? Newer.olderOf(file, library.files) : null
          },
        },
      ),
    /** The person wants both, so the file they were asked about goes up as one of its own. */
    keepBoth: (id: number) => {
      change(id, { kind: "waiting" })
      work()
    },
    /** A Page opened: its lists take the files that waited for it, in the order chosen. */
    deliver: () => {
      for (const { id, state } of registry.get(uploadsAtom)) if (state.kind === "held" && takers.get(id)?.() === true) change(id, { ...state, kind: "done" })
      tidy()
    },
    /** Ends a batch whose entries were taken back: nothing more of it comes. The answer is how many files that stops. */
    giveUp: (batch: string): number => {
      const left = registry.get(uploadsAtom).filter((upload) => upload.list?.batch === batch && upload.state.kind !== "done")
      breakOff((id) => left.some((upload) => upload.id === id))
      drop((upload) => left.includes(upload))
      tidy()
      goOnline()
      return left.filter(isPending).length
    },
    /** Puts a new version of a file into the person's draft of it, of the kind it is. */
    toVersion: (file: File, exchanges: Exchanged, done: Arrived) => {
      // One dropped while another is still on its way takes its place.
      const before = registry.get(uploadsAtom).filter((upload) => upload.exchanges?.file === exchanges.file && isActive(upload))
      breakOff((id) => before.some((upload) => upload.id === id))
      drop((upload) => before.includes(upload))
      for (const { key } of toVersion(file, exchanges, done)) {
        void Kept.hold(key)
        void Kept.put({ key, account: options.account, ...exchanges, upload: file, at: Date.now() })
      }
    },
    /**
     * Goes on with the new versions that a closed tab left on their way. `arrived` hears of one the server had whole
     * already as the tab closed: it is in the draft.
     */
    resume: async (done: (exchanged: Exchanged) => Arrived, arrived: (file: string) => void) => {
      const here = new Set(registry.get(uploadsAtom).map(({ key }) => key))
      const left = (await Kept.of(options.account)).filter(({ key }) => !here.has(key))
      if (isOver) return
      registry.set(elsewhereAtom, left.map(({ key, file, title }) => ({ key, file, title })))
      registry.set(knownAtom, true)
      const goOn = async ({ key, file, title, upload }: Kept.Kept) => {
        await Kept.hold(key)
        // Another tab may have brought it to its end while this one waited.
        const isLeft = (await Kept.of(options.account)).some((kept) => kept.key === key)
        const stored = isLeft ? await Effect.runPromise(Effect.result(Api.storedUploads({ csrf, keys: [key] }))) : undefined
        if (isOver || stored === undefined) return Kept.release(key)
        if (Result.isFailure(stored) || !stored.success.includes(key)) return void toVersion(upload, { file, title }, done({ file, title }), key)
        settled(key)
        arrived(file)
      }
      for (const kept of left) void goOn(kept).then(() => registry.update(elsewhereAtom, (waiting) => waiting.filter(({ key }) => key !== kept.key)))
    },
    /** The session was ended, so the browser keeps nothing of it: neither new versions on their way nor the edits that put `files` on their Pages. */
    forget: (files: ReadonlySet<string>) => {
      forgotten = files
      void Kept.forget(options.account)
    },
    /** Breaks off a file, or takes one that is settled off the list. */
    remove: (id: number) => {
      breakOff((other) => other === id)
      drop((upload) => upload.id === id)
      tidy()
      goOnline()
    },
    clear,
    /** Sends files again that broke off. */
    again: (ids: ReadonlyArray<number>) => {
      for (const id of ids) change(id, { kind: "waiting" })
      work()
    },
    publishWaiting,
    /** The tab goes away: what is stored goes online without the rest. The request outlives the tab, and what never got there is named at the next visit. */
    publishOnExit: (event: PageTransitionEvent) => {
      if (!event.persisted && !isOver) writeLeft([...readLeft(), ...leftNow()])
      if (registry.get(waitingAtom) || mayWait || running.size > 0) void Effect.runPromise(Effect.result(Api.publishFiles({ csrf, keepalive: true })))
    },
    /** Shows what the account's last session in this tab left undone, and puts online what any of its visits left stored. */
    start: () => {
      isOver = false
      forgotten = null
      named.clear()
      registry.set(leftAtom, [])
      void tell()
      mayWait = true
      void publishWaiting()
    },
    /** The person has read what the last session left undone. */
    read: () => {
      writeLeft([])
      registry.set(leftAtom, [])
      // When the server doesn't hear it, the next visit names them again.
      if (named.size > 0) void Effect.runPromise(Effect.result(Api.forgetLost({ csrf, files: [...named] })))
    },
    /** The session is over: nothing more goes up. The same person hears of it at the next login, and another one sees none of it. */
    stop: () => {
      isOver = true
      writeLeft([...readLeft(), ...leftNow()])
      breakOff(() => true)
      clearTimeout(retry)
      clearTimeout(asking)
      registry.set(waitingAtom, false)
      mayWait = false
      registry.set(leftAtom, [])
      registry.set(knownAtom, false)
      registry.set(elsewhereAtom, [])
      drop(() => true)
    },
  }
}

export type Controller = ReturnType<typeof make>

export * as Uploads from "./Uploads.ts"
