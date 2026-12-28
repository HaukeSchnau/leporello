import type { TiptapEditorHTMLElement } from "@tiptap/core"
import { Words } from "./Words.ts"

/** The tick of several that stands for the words someone clicked on the page, or else the first one set. */
export const tick = (box: HTMLElement, shown: string | null): HTMLElement | null => {
  const ticks = [...box.querySelectorAll<HTMLInputElement>("input[type=checkbox], input[type=radio]")]
  return ticks.find((input) => input.closest("label")?.textContent?.trim() === shown?.trim()) ?? ticks.find((input) => input.checked) ?? null
}

/** Puts the cursor into a Field of the form at the words someone clicked on the page. A number is there to be written over. */
export const put = (input: HTMLElement, words: { readonly shown: string; readonly offset: number }) => {
  if (input instanceof HTMLInputElement && ["numeric", "decimal"].includes(input.inputMode)) return input.select()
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
    if (left <= length) {
      // The editor keeps a selection of its own, which it puts back right after it has the focus.
      const editor = (input as TiptapEditorHTMLElement).editor
      if (editor === undefined) document.getSelection()?.collapse(walk.currentNode, left)
      else editor.commands.setTextSelection(editor.view.posAtDOM(walk.currentNode, left))
      return
    }
    left -= length
  }
}

export * as Caret from "./Caret.ts"
