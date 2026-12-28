import { expect, test } from "vitest"
import { Day } from "./Day.ts"

test("a day reads in every way a person writes it", () => {
  for (const text of ["11.2.2027", "11.02.2027", " 11. 2. 2027 ", "11.02.27", "11.2.27", "11,2,27", "11/2/2027", "11-02-2027", "11 2 2027", "11022027", "110227", "11. Februar 2027", "11.Feb.2027", "11 feb 27", "Do 11.2.2027", "Donnerstag, 11. Februar 2027", "2027-02-11"])
    expect(Day.read(text)?.day, text).toBe("2027-02-11")
  expect(Day.read("1.2.2027")?.day).toBe("2027-02-01")
  expect(Day.read("3. März 2027")?.day).toBe("2027-03-03")
  expect(Day.read("29.2.2028")?.day).toBe("2028-02-29")
})

test("a time behind it is taken along", () => {
  for (const text of ["11.2.2027, 14 Uhr", "11.2.2027 14:00", "11. Februar 2027 um 14 Uhr", "2027-02-11T14:00"]) expect(Day.read(text), text).toMatchObject({ day: "2027-02-11", time: "14:00" })
})

test("what is no day, or not all of one, is none", () => {
  for (const text of ["", "11", "11.2.", "11.2.202", "31.2.2027", "29.2.2027", "11.13.2027", "0.2.2027", "11. Februar", "11. Foo 2027", "morgen", "11.2.2027 abends"]) expect(Day.read(text), text).toBeUndefined()
  expect(Day.read("11.2.20")?.isWhole, "On the way to 2027.").toBe(false)
})
