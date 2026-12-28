import type { Api } from "./Api.ts"

// Link targets as Link.php stores them: an external http, https, mailto or tel link, or a Page or media
// file by its ID with an optional fragment. A person never reads or types the stored form.

const ULID = "[0-9A-HJKMNP-TV-Z]{26}"
const EXTERNAL = /^(?:(?:https?:\/\/[^\s/?#]+|mailto:[^\s@]+@)[^\s\x00-\x1f\x7f]*|tel:\+?[0-9][0-9().-]{2,29})$/i
const REFERENCE = new RegExp(`^((?:pg|md)_${ULID})(?:#([A-Za-z0-9._~=-]+))?$`)

/** Whether the server takes `href` as a link's target. */
export const isHref = (href: string): boolean => EXTERNAL.test(href) || REFERENCE.test(href)

/** The Page or media file `href` refers to, or null for an external link. */
export const reference = (href: string): string | null => REFERENCE.exec(href)?.[1] ?? null

/** The place on the Page or in the file that `href` leads to, or null for all of it. */
export const fragment = (href: string): string | null => REFERENCE.exec(href)?.[2] ?? null

/** Whether a place on a Page is a Section rather than an anchor the Site's templates set. */
export const isSection = (fragment: string | null): fragment is string => fragment !== null && fragment.startsWith("se_")

/** What a link leads to. The external kinds are typed, the others picked. */
export type Kind = "page" | "file" | "email" | "tel" | "web"

export const kindOf = (href: string): Kind => {
  if (/^pg_/.test(href)) return "page"
  if (/^md_/.test(href)) return "file"
  return /^mailto:/i.test(href) ? "email" : /^tel:/i.test(href) ? "tel" : "web"
}

/** What a person reads of an external link: an address or a number without its scheme. */
export const textOf = (href: string): string => {
  const kind = kindOf(href)
  return kind === "email" ? (href.slice("mailto:".length).split("?")[0] ?? "") : kind === "tel" ? href.slice("tel:".length) : href
}

/**
 * The target for what a person typed, or null when they typed nothing. `before` is the target so far,
 * whose subject line an email link keeps. Text that is no address of its kind gives a target the server refuses.
 */
export const hrefFor = (kind: "email" | "tel" | "web", typed: string, before: string | null): string | null => {
  const text = typed.trim()
  if (text === "") return null
  switch (kind) {
    case "email": {
      const query = before !== null && kindOf(before) === "email" ? before.indexOf("?") : -1
      return `mailto:${text.replace(/^mailto:/i, "")}${query === -1 ? "" : before?.slice(query)}`
    }
    case "tel": {
      const number = text.replace(/^tel:/i, "")
      // In "+49 (0)4651" the zero is only dialled at home.
      return `tel:${/^[\d\s+()./-]+$/.test(number) ? number.replace(/^(\+.*?)\(0\)/, "$1").replace(/[^\d+]/g, "") : number}`
    }
    case "web":
      if (/^[a-z][a-z0-9+-]*:(?!\d)/i.test(text)) return text
      // A word or an email address is no website, though a browser would take either behind https://.
      return text.includes(".") && !text.includes("@") ? `https://${text}` : text
  }
}

/** What a person is told when what they typed is no target of its kind. */
export const NOT_A_TARGET: Readonly<Record<"email" | "tel" | "web", string>> = {
  email: "Bitte gib eine E-Mail-Adresse wie name@beispiel.de ein.",
  tel: "Bitte gib eine Telefonnummer wie 04651 12345 ein.",
  web: "Bitte gib eine Adresse wie www.beispiel.de ein.",
}

/** How the panel names a file: by its title, else its alt text. */
export const fileName = (file: Pick<Api.MediaFile, "title" | "alt">): string => file.title ?? file.alt ?? "Datei ohne Titel"

/** The words for a link set where no text is selected. `section` names the Section it leads to, if any. */
export const wordsFor = (href: string, pages: ReadonlyArray<Api.PageSummary>, files: ReadonlyArray<Api.MediaFile>, section: string | undefined): string => {
  const id = reference(href)
  if (id === null) return textOf(href)
  if (section !== undefined) return section
  const file = files.find((candidate) => candidate.id === id)
  return pages.find((page) => page.id === id)?.title ?? (file === undefined ? "Link" : fileName(file))
}

export * as Link from "./Link.ts"
