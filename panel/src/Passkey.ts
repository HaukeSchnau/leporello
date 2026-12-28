import * as Data from "effect/Data"
import * as Effect from "effect/Effect"
import type { Api } from "./Api.ts"

// The browser's half of a passkey ceremony. The server sends WebAuthn's JSON options and takes the
// credential's `toJSON()` back, so no bytes are converted here.

/** The person closed the dialog, the time ran out, or the device has no passkey for this Site. */
export class Cancelled extends Data.TaggedError("Passkey.Cancelled")<{ readonly cause: unknown }> {}

/** Browsers since 2025 read WebAuthn's JSON options; an older one offers no passkey. */
export const supported = () => "PublicKeyCredential" in window && "parseRequestOptionsFromJSON" in PublicKeyCredential

/** Whether this device itself can stand in for its person, by face, fingerprint or PIN. */
export const onThisDevice = async (): Promise<boolean> => {
  try {
    return supported() && (await PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable())
  } catch {
    return false
  }
}

/** The word on a button that asks for a passkey, which hardly anyone knows by that name. */
export const CONFIRM = "Mit Gesicht, Fingerabdruck oder PIN"

const answer = (credential: Credential | null) =>
  credential instanceof PublicKeyCredential ? Effect.succeed<unknown>(credential.toJSON()) : Effect.fail(new Cancelled({ cause: credential }))

export const create = (options: Api.CreationOptions) =>
  Effect.tryPromise({
    try: () =>
      navigator.credentials.create({
        publicKey: PublicKeyCredential.parseCreationOptionsFromJSON({
          ...options,
          pubKeyCredParams: [...options.pubKeyCredParams],
          authenticatorSelection: { ...options.authenticatorSelection },
          excludeCredentials: [...options.excludeCredentials],
        }),
      }),
    catch: (cause) => new Cancelled({ cause }),
  }).pipe(Effect.flatMap(answer))

export const get = (options: Api.RequestOptions) =>
  Effect.tryPromise({
    try: () => navigator.credentials.get({ publicKey: PublicKeyCredential.parseRequestOptionsFromJSON({ ...options }) }),
    catch: (cause) => new Cancelled({ cause }),
  }).pipe(Effect.flatMap(answer))

export * as Passkey from "./Passkey.ts"
