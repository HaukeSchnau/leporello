// The search client's bundle, js/search.min.js: it mounts every search box on the page, and exports
// the index reader for tests/searchclient.mjs.
import { mount } from "./ui.js"

export { searchIndex } from "./index.js"

if (typeof document !== "undefined") {
  for (const form of document.querySelectorAll("form[data-search]")) mount(form)
}
