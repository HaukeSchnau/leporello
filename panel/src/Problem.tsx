/** What went wrong, in the person's words. */
export function Problem({ problem }: { readonly problem: string | null }) {
  return (
    problem !== null && (
      <p className="problem" role="alert">
        <span className="problem-mk" aria-hidden="true">!</span> {problem}
      </p>
    )
  )
}
