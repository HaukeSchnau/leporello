import * as Predicate from "effect/Predicate"

// A new version on its way, kept by the browser until the server has it. The phone rings, the tab closes in the
// middle of the upload, and the next time the panel opens it goes on by itself: what comes of it is a draft, so
// nothing goes online that the person has not seen. Where the browser stores nothing, that upload is lost, as ever.

export interface Kept {
  /** What the server knows the upload by. */
  readonly key: string
  readonly account: string
  /** The file it is a new version of, and what that is called. */
  readonly file: string
  readonly title: string
  readonly upload: File
  readonly at: number
}

const STORE = "uploads"
const DAYS = 30

const opened = (): Promise<IDBDatabase> =>
  new Promise((resolve, reject) => {
    const request = indexedDB.open("leporello", 1)
    request.onupgradeneeded = () => request.result.createObjectStore(STORE, { keyPath: "key" })
    request.onsuccess = () => resolve(request.result)
    request.onerror = () => reject(request.error)
  })

/** Runs one request in a transaction of its own, and answers once that is written. */
const run = async <A>(mode: IDBTransactionMode, ask: (store: IDBObjectStore) => IDBRequest<A>): Promise<A> => {
  const db = await opened()
  try {
    return await new Promise((resolve, reject) => {
      const transaction = db.transaction(STORE, mode)
      const request = ask(transaction.objectStore(STORE))
      transaction.oncomplete = () => resolve(request.result)
      transaction.onabort = () => reject(transaction.error)
    })
  } finally {
    db.close()
  }
}

/** The uploads that survive the tab. */
const safe = new Set<string>()
export const isSafe = (key: string): boolean => safe.has(key)

export const put = (kept: Kept): Promise<void> =>
  run("readwrite", (store) => store.put(kept)).then(
    () => void safe.add(kept.key),
    () => undefined,
  )

export const drop = (key: string): Promise<void> => {
  safe.delete(key)
  return run("readwrite", (store) => store.delete(key)).catch(() => undefined)
}

const isKept = (value: unknown): value is Kept => Predicate.hasProperty(value, "upload") && value.upload instanceof File && Predicate.hasProperty(value, "account") && Predicate.hasProperty(value, "at")

/** What the account's tabs left on its way, the oldest first. */
export const of = async (account: string): Promise<ReadonlyArray<Kept>> => {
  const all: ReadonlyArray<unknown> = await run("readonly", (store) => store.getAll()).catch(() => [])
  const kept = all.filter(isKept)
  for (const { key, at } of kept) if (Date.now() - at > DAYS * 86_400_000) void drop(key)
  for (const { key } of kept) safe.add(key)
  return kept.filter((entry) => entry.account === account && Date.now() - entry.at <= DAYS * 86_400_000).toSorted((a, b) => a.at - b.at)
}

/** Drops what the account's tabs left, as a session ends on purpose. */
export const forget = async (account: string): Promise<void> => {
  for (const { key } of await of(account)) await drop(key)
}

const releases = new Map<string, () => void>()

/**
 * Has this tab be the one that sends the upload, until release(). While another tab is at it this waits, and takes
 * over when that one closes.
 */
export const hold = (key: string): Promise<void> =>
  new Promise((resolve) => {
    // Browsers have no locks on a page without HTTPS.
    if (!("locks" in navigator)) return resolve()
    void navigator.locks.request(`leporello.upload.${key}`, () => {
      resolve()
      return new Promise<void>((release) => releases.set(key, release))
    })
  })

export const release = (key: string) => {
  releases.get(key)?.()
  releases.delete(key)
}

export * as Kept from "./Kept.ts"
