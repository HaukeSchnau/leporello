<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/** A passkey held by the test in place of a browser: it answers WebAuthn options as an authenticator that verified its person. */
final readonly class SoftwarePasskey
{
    private const string ID = 'software-passkey';

    private \OpenSSLAsymmetricKey $key;

    public function __construct(private string $host)
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        Assert::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
        $this->key = $key;
    }

    /** @return array<string, mixed> what `navigator.credentials.create()` answers */
    public function create(string $challenge): array
    {
        $ec = openssl_pkey_get_details($this->key)['ec'] ?? null;
        Assert::assertIsArray($ec);
        [$x, $y] = array_map(static fn (string $name): string => str_pad(is_string($ec[$name]) ? $ec[$name] : '', 32, "\0", STR_PAD_LEFT), ['x', 'y']);
        // CBOR by hand: the public key as COSE (EC2, ES256, P-256), and an attestation of format "none".
        $publicKey = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20$x\x22\x58\x20$y";
        $data = hash('sha256', $this->host, true) . "\x45" . pack('N', 0) . str_repeat("\0", 16) . pack('n', strlen(self::ID)) . self::ID . $publicKey;

        return $this->credential($challenge, 'webauthn.create', [
            'attestationObject' => self::base64url("\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x58" . chr(strlen($data)) . $data),
        ]);
    }

    /** @return array<string, mixed> what `navigator.credentials.get()` answers */
    public function get(string $challenge): array
    {
        $data = hash('sha256', $this->host, true) . "\x05" . pack('N', 0);
        openssl_sign($data . hash('sha256', $this->clientData($challenge, 'webauthn.get'), true), $signature, $this->key, OPENSSL_ALGO_SHA256);
        Assert::assertIsString($signature);

        return $this->credential($challenge, 'webauthn.get', ['authenticatorData' => self::base64url($data), 'signature' => self::base64url($signature)]);
    }

    /**
     * @param array<string, string> $response
     * @return array<string, mixed>
     */
    private function credential(string $challenge, string $type, array $response): array
    {
        return ['id' => self::base64url(self::ID), 'type' => 'public-key', 'response' => ['clientDataJSON' => self::base64url($this->clientData($challenge, $type)), ...$response]];
    }

    private function clientData(string $challenge, string $type): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => "https://$this->host"], JSON_THROW_ON_ERROR);
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
