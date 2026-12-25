import { describe, expect, it } from "vitest"
import { Api } from "./Api.ts"

describe("Api.problemText", () => {
  it("shows a message the server worded as it is, words a code or a reason the panel knows, and says whom to tell otherwise", () => {
    expect(Api.problemText({ field: "$path", code: "taken", message: "Unter dieser Adresse liegt schon eine Seite." })).toBe(
      "Unter dieser Adresse liegt schon eine Seite.",
    )
    expect(Api.problemText({ field: "farbe", code: "unknownField", message: "is not on the Page" })).toBe("Dieses Feld gibt es auf der Seite nicht mehr.")
    expect(Api.problemText({ field: "titel", code: "invalidValue", message: "is required" })).toBe("Bitte füll dieses Feld aus.")
    const odd = { field: "text", code: "invalidValue", message: "content[0]: must be a node with a type" }
    expect(Api.problemText(odd)).toBe("Das lässt sich so nicht speichern. Sag bitte Bescheid, wer eure Website betreut. Grund: content[0]: must be a node with a type")
    expect(Api.problemText({ ...odd, message: "Das Ende liegt vor dem Anfang." }, true), "The Site's own rule speaks for itself.").toBe("Der Server nimmt das nicht an: Das Ende liegt vor dem Anfang.")
  })
})
