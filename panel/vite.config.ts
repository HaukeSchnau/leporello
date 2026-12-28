import react from "@vitejs/plugin-react"
import { defineConfig } from "vitest/config"

export default defineConfig({
  // The Site serves the bundle under /panel/ (src/Http/PanelBundle.php).
  base: "/panel/",
  plugins: [react()],
  worker: { format: "es" },
  build: {
    target: "es2023",
    outDir: "dist",
    emptyOutDir: true,
    // The panel's Content-Security-Policy allows no data: fonts or scripts, so every asset is a file.
    assetsInlineLimit: 0,
    modulePreload: { polyfill: false }
  },
  test: { include: ["src/**/*.test.ts"] }
})
