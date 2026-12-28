import { Words } from "./Words.ts"

/** Puts the cursor into a Field of the form at the words someone clicked on the page. */
export const put = (input: HTMLElement, words: { readonly shown: string; readonly offset: number }) => {
  if (input instanceof HTMLTextAreaElement || (input instanceof HTMLInputElement && ["text", "tel", "search", "url"].includes(input.type))) {
    const place = Words.placeIn(input.value, words.shown, words.offset)
    input.setSelectionRange(place, place)
    return
  }
  if (!input.isContentEditable) return
  const lines = [...input.querySelectorAll("p, h1, h2, h3, h4, h5, h6")].map((line) => ({ line, text: line.textContent ?? "" }))
  const value = lines.map(({ text }) => text).join("\n")
  let left = Words.placeIn(value, words.shown, words.offset)
  const line = lines.find(({ text }) => {
    if (left <= text.length) return true
    left -= text.length + 1
    return false
  })
  if (line === undefined) return
  const walk = document.createTreeWalker(line.line, NodeFilter.SHOW_TEXT)
  while (walk.nextNode()) {
    const { length } = walk.currentNode as Text
    if (left <= length) return document.getSelection()?.collapse(walk.currentNode, left)
    left -= length
  }
}

export * as Caret from "./Caret.ts"
