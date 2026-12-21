import { describe, expect, it } from "vitest"
import { Api } from "./Api.ts"

describe("Api.problemText", () => {
  it("shows a message the server worded as it is, words a code the panel knows, and keeps the English detail otherwise", () => {
    expect(Api.problemText({ field: "$path", code: "taken", message: "Unter dieser Adresse liegt schon eine Seite." })).toBe(
      "Unter dieser Adresse liegt schon eine Seite.",
    )
    expect(Api.problemText({ field: "farbe", code: "unknownField", message: "is not on the Page" })).toBe("Dieses Feld gibt es auf der Seite nicht mehr.")
    expect(Api.problemText({ field: "email", code: "invalidValue", message: "must be an email address" })).toBe(
      "Der Server nimmt das nicht an: must be an email address",
    )
  })
})
