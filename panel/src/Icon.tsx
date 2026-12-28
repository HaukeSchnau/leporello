// The panel's icons, each a few strokes on a 24-pixel square. An icon never stands alone: the word beside it,
// or the control's name, says what it is.

const paths = {
  home: "M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z",
  news: "M4 5h13v14H5a1 1 0 0 1-1-1zM17 9h3v9a1 1 0 0 1-1 1h-2M7 9h7M7 12.5h7M7 16h4",
  calendar: "M4 6h16v14H4zM4 10.5h16M8.5 3.5V8M15.5 3.5V8",
  people: "M9 11a3.500 3.500 0 1 0 0-7 3.500 3.500 0 0 0 0 7M2.500 20a6.500 6.500 0 0 1 13 0M16 4.500a3.500 3.500 0 0 1 0 6.500M18 14.500a6.500 6.500 0 0 1 3.500 5.500",
  book: "M12 6.500C10 5 7 4.500 4 5v13.500c3-.5 6 0 8 1.500 2-1.500 5-2 8-1.500V5c-3-.5-6 0-8 1.500zM12 6.500V20",
  star: "m12 4 2.400 5 5.600.700-4.100 3.800 1.100 5.500-5-2.800-5 2.800 1.100-5.500L4 9.700 9.600 9z",
  tag: "M4 4h8l8 8-8 8-8-8zM8 8h.01",
  place: "M12 21c4-4.500 6.500-7.800 6.500-11a6.500 6.500 0 0 0-13 0c0 3.200 2.500 6.500 6.500 11zM12 12.500a2.500 2.500 0 1 0 0-5 2.500 2.500 0 0 0 0 5",
  list: "M9 6h11M9 12h11M9 18h11M4.500 6h.01M4.500 12h.01M4.500 18h.01",
  page: "M6 3h8l4 4v14H6zM14 3v4h4",
  document: "M4 4h6l2 2.500h8V20H4z",
  photo: "M4 5h16v14H4zM4 16l5-5 4 4 3-3 4 4M15.500 9.500h.01",
  contact: "M6 3h3l2 5-2.500 1.500a11 11 0 0 0 6 6L16 13l5 2v3a3 3 0 0 1-3 3A15 15 0 0 1 3 6a3 3 0 0 1 3-3z",
  mail: "M4 6h16v12H4zM4 7l8 6 8-6",
  find: "M10.500 4a6.500 6.500 0 1 1 0 13 6.500 6.500 0 0 1 0-13M15.500 15.500 21 21",
  website: "M14 4h6v6M20 4l-9 9M18 14v6H4V6h6",
  swap: "M12 16V4M7.500 8.500 12 4l4.500 4.500M4 15v5h16v-5",
  pen: "m4 20 1-4L16 5l3 3L8 19zM14 7l3 3",
  clock: "M12 20a8 8 0 1 0 0-16 8 8 0 0 0 0 16M12 8v4.500l3 1.500",
  plus: "M12 5v14M5 12h14",
  key: "M15 10a4 4 0 1 0-4 4 4 4 0 0 0 4-4M14 13l6 6M17.500 16.500 16 18",
  trash: "M5 7h14M9 7V4h6v3M7 7l1 13h8l1-13M10.5 11v5M13.5 11v5",
  check: "M4.5 12.500 9.500 17.500 19.500 7",
  alert: "M12 4 2.500 20h19zM12 10v4.500M12 17.300h.01",
  leave: "M10 4H4v16h6M15 8l4 4-4 4M19 12H9",
} as const

export type IconName = keyof typeof paths

export function Icon({ name }: { readonly name: IconName }) {
  return (
    <svg className="ico" viewBox="0 0 24 24" aria-hidden="true">
      <path d={paths[name]} />
    </svg>
  )
}
