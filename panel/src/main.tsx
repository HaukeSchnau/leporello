import "@fontsource-variable/instrument-sans/index.css"
import "./styles.css"
import "./files.css"
import "./people.css"
import "./page.css"
import "./leads.css"
import "./still.css"
import { RegistryContext, scheduleTask } from "@effect/atom-react"
import * as AtomRegistry from "effect/reactivity/AtomRegistry"
import { StrictMode } from "react"
import { createRoot } from "react-dom/client"
import { App } from "./App.tsx"
import { Panel } from "./Panel.ts"
import { OneTab } from "./OneTab.ts"
import { Sight } from "./Sight.ts"
import { Still } from "./Still.ts"
import { Unbroken } from "./Unbroken.tsx"

// One registry for the whole panel. The autosave runs outside React and reads and writes it too.
const registry = AtomRegistry.make({ scheduleTask })
void Panel.boot(registry)
OneTab.name()
Still.watch()
Sight.watch()

const root = document.getElementById("root")
if (root === null) throw new Error("index.html has no #root")
createRoot(root).render(
  <StrictMode>
    <RegistryContext.Provider value={registry}>
      <Unbroken at="">
        <App />
      </Unbroken>
    </RegistryContext.Provider>
  </StrictMode>,
)
