// One tab for the panel and one for the website, however often someone goes from one to the other. A browser finds a
// tab by its name only among those that opened one another, so a link to either has no `noopener`: both are this origin.

/** The tab every link to the website opens in. */
export const WEBSITE = "leporello-website"
/** The website with "Seite bearbeiten" large and with a word about it, for whoever goes there to change something (src/Http/EditButton.php). */
export const TO_CLICK = "/_leporello/bearbeiten/zeigen"
/** The panel's own, which "Seite bearbeiten" on the website names (src/Http/EditButton.php). */
const PANEL = "leporello-panel"

/** Names this tab, and the one of the website that opened it, so that the way back leads there. */
export const name = () => {
  window.name = PANEL
  try {
    const opener: Window | null = window.opener
    if (opener !== null && !opener.closed && !opener.location.pathname.startsWith("/panel")) opener.name = WEBSITE
  } catch {
    // Another website opened this tab, and is none of the panel's business.
  }
}

export * as OneTab from "./OneTab.ts"
