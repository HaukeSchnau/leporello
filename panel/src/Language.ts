// The languages a Site may use, as the panel names them in German.

const NAMES: Readonly<Record<string, string>> = { de: "Deutsch", en: "Englisch", fr: "Französisch", nl: "Niederländisch", da: "Dänisch", pl: "Polnisch" }

export const name = (lang: string): string => NAMES[lang] ?? lang

export * as Language from "./Language.ts"
