import { Kind } from "./Kind.ts"

/** Plays a sound or a film from the library, and shows nothing for any other file. In a list it fetches nothing until someone presses play. */
export function Player(props: { readonly type: string; readonly url: string; readonly name: string; readonly inList?: boolean }) {
  const { url, name } = props
  const preload = props.inList === true ? "none" : "metadata"
  switch (Kind.of(props.type)) {
    case "audio":
      return <audio className="player" controls preload={preload} src={url} aria-label={name} />
    case "video":
      return <video className="player" controls playsInline preload={preload} src={url} aria-label={name} />
    default:
      return null
  }
}

/** A file's picture in a list: the image itself, or the name of its type. */
export function Thumb(props: { readonly type: string; readonly src: string | null }) {
  return Kind.of(props.type) === "image" && props.src !== null ? (
    <img className="lib-thumb" data-type={props.type} src={props.src} alt="" loading="lazy" />
  ) : (
    <span className="lib-thumb lib-type" aria-hidden="true">
      {Kind.short(props.type)}
    </span>
  )
}
