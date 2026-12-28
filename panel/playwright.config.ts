import { defineConfig, devices } from "@playwright/test"

export default defineConfig({
  testDir: "tests",
  fullyParallel: true,
  forbidOnly: true,
  reporter: [["list"]],
  // Only there to stop a test that hangs, since each expectation has its own limit below. Several tests run
  // `leporello check`, whose PHPStan takes a minute when a slow CI machine builds every check at once.
  timeout: 180_000,
  // An autosave round trip can pass 10 s on a CI machine that builds for other projects as well.
  expect: { timeout: 30_000 },
  use: {
    ...devices["Desktop Chrome"],
    viewport: { width: 1440, height: 900 },
    locale: "de-DE",
    // The parts of a date box stand in the order of the browser's own language, which it takes from here.
    launchOptions: { env: { ...process.env, LANG: "de_DE.UTF-8", LANGUAGE: "de", LC_ALL: "de_DE.UTF-8" } },
    trace: "retain-on-failure",
  },
})
