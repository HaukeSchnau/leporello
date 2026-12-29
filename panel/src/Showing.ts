import type { Api } from "./Api.ts"

// The link that lets someone read a draft without logging in: which one is handed out, until when that holds, and how it
// gets into the clipboard.

const DAY = 86_400_000

/** The living link to hand out again, so that what someone was sent before stays the same. One that ends within two days is of little use to whoever gets it now. */
export const reusable = (links: ReadonlyArray<Api.PreviewLink>, now: number): Api.PreviewLink | undefined => links.findLast((link) => link.url !== null && Date.parse(link.expiresAt) - now > 2 * DAY)

const day = new Intl.DateTimeFormat("de-DE", { day: "numeric", month: "long" })

/** The last day on which the link works from morning to night. It ends in the middle of the next one. */
export const lastDay = (link: Api.PreviewLink): string => day.format(new Date(Date.parse(link.expiresAt) - DAY))

/**
 * Puts what is still being asked for into the clipboard, and tells whether the browser let it. Safari allows that within
 * the press alone, so the clipboard is given the promise and not its answer.
 */
export const copy = async (text: Promise<string>): Promise<boolean> => {
  try {
    if (typeof ClipboardItem === "undefined") await navigator.clipboard.writeText(await text)
    else await navigator.clipboard.write([new ClipboardItem({ "text/plain": text.then((words) => new Blob([words], { type: "text/plain" })) })])
    return true
  } catch {
    return false
  }
}

export * as Showing from "./Showing.ts"
