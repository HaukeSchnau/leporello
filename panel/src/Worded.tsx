import { Api } from "./Api.ts"

/** A problem as the person reads it, with the server's own reason small below it where it has one for whoever looks after the website. */
export function Worded({ text }: { readonly text: string }) {
  const [words, ...reasons] = text.split(Api.REASON)
  return (
    <>
      {words}
      {reasons.map((reason) => (
        <small key={reason} className="problem-why">
          {Api.REASON}
          <span lang="en">{reason}</span>
        </small>
      ))}
    </>
  )
}
