import { defineConfig, devices } from "@playwright/test"

export default defineConfig({
  testDir: "tests",
  fullyParallel: true,
  forbidOnly: true,
  reporter: [["list"]],
  // Only there to stop a test that hangs, since each expectation has its own limit below. Several tests run
  // `leporello check`, whose PHPStan takes a minute when a slow CI machine builds every check at once.
  timeout: 180_000,
  // An autosave round trip can pass 5 s while the whole flake check builds in parallel.
  expect: { timeout: 10_000 },
  use: {
    ...devices["Desktop Chrome"],
    viewport: { width: 1440, height: 900 },
    locale: "de-DE",
    trace: "retain-on-failure",
  },
})
