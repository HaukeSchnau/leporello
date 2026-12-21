import { defineConfig, devices } from "@playwright/test"

export default defineConfig({
  testDir: "tests",
  fullyParallel: true,
  forbidOnly: true,
  reporter: [["list"]],
  // Several Formular tests take 20 to 26 s alone; under a full parallel `nix flake check` the default 30 s
  // limit fails them without anything being wrong.
  timeout: 60_000,
  // An autosave round trip can pass 5 s while the whole flake check builds in parallel.
  expect: { timeout: 10_000 },
  use: {
    ...devices["Desktop Chrome"],
    viewport: { width: 1440, height: 900 },
    locale: "de-DE",
    trace: "retain-on-failure",
  },
})
