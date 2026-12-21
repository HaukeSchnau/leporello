<?php

declare(strict_types=1);

namespace Leporello\Users;

/**
 * Time-based one-time passwords as RFC 6238 defines them, with the settings every authenticator app
 * reads from an `otpauth://` link: HMAC-SHA1, 30-second steps, six digits. The secret is 160 random
 * bits, written in base32 the way the apps take it.
 */
final class Totp
{
    private const int STEP_SECONDS = 30;
    private const int DIGITS = 6;

    /** A phone's clock may be half a minute off either way, so the steps before and after count too. */
    private const int WINDOW = 1;

    private const string BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function mintSecret(): string
    {
        $bits = '';
        foreach (str_split(random_bytes(20)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(static fn (string $five): string => self::BASE32[(int) bindec($five)], str_split($bits, 5)));
    }

    /** The link an authenticator app reads from the QR code. */
    public static function uri(string $secret, string $issuer, string $email): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($email)
            . '?' . http_build_query(['secret' => $secret, 'issuer' => $issuer, 'algorithm' => 'SHA1', 'digits' => self::DIGITS, 'period' => self::STEP_SECONDS], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The step whose code $code is, among the steps around $time and after $lastStep, or null. Every
     * step in the window is compared in constant time, whether an earlier one matched or not.
     */
    public static function match(string $secret, string $code, int $time, ?int $lastStep): ?int
    {
        $now = intdiv($time, self::STEP_SECONDS);
        $key = self::decode($secret);
        // A code of another length or with other characters is compared as well, and matches no step.
        $given = str_pad(substr(preg_replace('/\s+/', '', $code) ?? '', 0, 16), self::DIGITS, ' ');
        $matched = null;
        for ($step = $now - self::WINDOW; $step <= $now + self::WINDOW; $step++) {
            if (hash_equals(self::code($key, $step), $given) && ($lastStep === null || $step > $lastStep)) {
                $matched = $step;
            }
        }

        return $matched;
    }

    private static function code(string $key, int $step): string
    {
        $hmac = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hmac[19]) & 0x0f;
        $value = ((ord($hmac[$offset]) & 0x7f) << 24) | (ord($hmac[$offset + 1]) << 16) | (ord($hmac[$offset + 2]) << 8) | ord($hmac[$offset + 3]);

        return str_pad((string) ($value % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    private static function decode(string $secret): string
    {
        $bits = '';
        foreach (str_split(strtoupper(rtrim($secret, '='))) as $char) {
            $value = strpos(self::BASE32, $char);
            $bits .= $value === false ? '' : str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(static fn (string $eight): string => chr((int) bindec($eight)), str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8)));
    }
}
