import { useMemo } from "react"
import { renderSVG } from "uqr"

/** A QR code, black on white in every appearance, since a camera reads no other. */
export function QrCode({ content, label }: { readonly content: string; readonly label: string }) {
  const src = useMemo(() => `data:image/svg+xml,${encodeURIComponent(renderSVG(content))}`, [content])
  return <img className="qr" src={src} alt={label} width={200} height={200} />
}
