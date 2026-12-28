<?php

declare(strict_types=1);

namespace Leporello;

use Leporello\Mail\Smtp;

/**
 * The Site's host-facing settings, which `site/config.php` returns as an array. Unlike the Schema,
 * they describe where and how the Site runs, not its Content, and the panel never edits them. No
 * secret is a setting: the SMTP password lives in `storage/`.
 *
 * @phpstan-type ConfigProblem array{path: string, message: string}
 */
final readonly class Config
{
    /** A host name: lower-case labels of letters, digits and inner hyphens, joined by dots. */
    private const string HOST = '/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*\z/';

    private const array KEYS = ['hosts', 'zone', 'smtp', 'trustedProxies', 'limits', 'indexNow'];
    private const array SMTP_KEYS = ['host', 'port', 'user', 'from', 'encryption'];

    /**
     * Below every host cap the host survey found: netcup allows 250 an hour per domain. A Site that
     * mails more, such as one with a busy form, raises it in the config.
     */
    private const int MAILS_PER_HOUR = 50;

    /**
     * @param non-empty-list<string> $hosts the host names the Site answers on, the canonical one first
     * @param list<string> $trustedProxies the IP addresses whose forwarded headers name the client
     * @param ?string $indexNow the key by which search engines know the Site's messages; it is public
     */
    private function __construct(
        public array $hosts,
        public \DateTimeZone $zone,
        public ?Smtp $smtp,
        public array $trustedProxies,
        public int $mailsPerHour,
        public ?string $indexNow,
    ) {}

    /**
     * The settings $config holds, or its problems, at least one.
     *
     * @return self|list<ConfigProblem>
     */
    public static function parse(mixed $config): self|array
    {
        if (!is_array($config)) {
            return [['path' => '', 'message' => 'site/config.php must return an array of settings']];
        }
        $problems = [];
        foreach (array_diff(array_keys($config), self::KEYS) as $key) {
            $problems[] = ['path' => (string) $key, 'message' => 'is not a setting; the settings are hosts, zone, smtp, trustedProxies, limits and indexNow'];
        }

        $hosts = [];
        $listed = $config['hosts'] ?? [];
        if (!is_array($listed) || !array_is_list($listed) || $listed === []) {
            $problems[] = ['path' => 'hosts', 'message' => 'names no host: list the host names the Site answers on, the canonical one first'];
            $listed = [];
        }
        foreach ($listed as $host) {
            if (is_string($host) && preg_match(self::HOST, $host) === 1) {
                $hosts[] = $host;
            } else {
                $problems[] = ['path' => 'hosts', 'message' => sprintf('the host %s must be a lower-case host name without a scheme or port', self::show($host))];
            }
        }

        $zone = $config['zone'] ?? 'UTC';
        if (!is_string($zone) || (!in_array($zone, \DateTimeZone::listIdentifiers(), true) && $zone !== 'UTC')) {
            $problems[] = ['path' => 'zone', 'message' => sprintf('the zone %s is not an IANA time zone name such as Europe/Berlin', self::show($zone))];
            $zone = null;
        }

        $smtp = isset($config['smtp']) ? self::smtp($config['smtp'], $problems) : null;

        $proxies = [];
        $listed = $config['trustedProxies'] ?? [];
        if (!is_array($listed) || !array_is_list($listed)) {
            $problems[] = ['path' => 'trustedProxies', 'message' => 'must be a list of IP addresses'];
            $listed = [];
        }
        foreach ($listed as $proxy) {
            if (is_string($proxy) && filter_var($proxy, FILTER_VALIDATE_IP) !== false) {
                $proxies[] = $proxy;
            } else {
                $problems[] = ['path' => 'trustedProxies', 'message' => sprintf('%s is not an IP address', self::show($proxy))];
            }
        }

        $limits = $config['limits'] ?? [];
        if (!is_array($limits)) {
            $problems[] = ['path' => 'limits', 'message' => 'must be an array such as [\'mailsPerHour\' => 50]'];
            $limits = [];
        }
        foreach (array_diff(array_keys($limits), ['mailsPerHour']) as $key) {
            $problems[] = ['path' => "limits/$key", 'message' => 'is not a limit; the limits are mailsPerHour'];
        }
        $mailsPerHour = $limits['mailsPerHour'] ?? self::MAILS_PER_HOUR;
        if (!is_int($mailsPerHour) || $mailsPerHour < 1) {
            $problems[] = ['path' => 'limits/mailsPerHour', 'message' => 'must be a whole number of at least 1'];
            $mailsPerHour = null;
        }

        $indexNow = $config['indexNow'] ?? null;
        if ($indexNow !== null && (!is_string($indexNow) || preg_match('/\A[a-zA-Z0-9-]{8,128}\z/', $indexNow) !== 1)) {
            $problems[] = ['path' => 'indexNow', 'message' => 'must be a key of 8 to 128 letters, digits and hyphens'];
            $indexNow = null;
        }

        return $problems === [] && $hosts !== [] && $zone !== null && $mailsPerHour !== null
            ? new self($hosts, new \DateTimeZone($zone), $smtp, $proxies, $mailsPerHour, $indexNow)
            : $problems;
    }

    /** Where the Site lives: the canonical host over HTTPS. Every link the Site sends out starts here. */
    public function origin(): string
    {
        return "https://{$this->hosts[0]}";
    }

    /**
     * @param list<ConfigProblem> $problems
     */
    private static function smtp(mixed $smtp, array &$problems): ?Smtp
    {
        if (!is_array($smtp)) {
            $problems[] = ['path' => 'smtp', 'message' => 'must be an array with host, port, user and from'];

            return null;
        }
        $before = count($problems);
        foreach (array_diff(array_keys($smtp), self::SMTP_KEYS) as $key) {
            $problems[] = ['path' => "smtp/$key", 'message' => $key === 'password'
                ? 'is not a setting: the password never goes into the Site\'s repository. Set it with leporello smtp:password'
                : 'is not a setting; the SMTP settings are host, port, user, from and encryption'];
        }
        [$host, $port, $user, $from] = [$smtp['host'] ?? null, $smtp['port'] ?? null, $smtp['user'] ?? null, $smtp['from'] ?? null];
        if (!is_string($host) || (preg_match(self::HOST, $host) !== 1 && filter_var($host, FILTER_VALIDATE_IP) === false)) {
            $problems[] = ['path' => 'smtp/host', 'message' => 'must be the mail server\'s host name, such as smtp.strato.de'];
        }
        if (!is_int($port) || $port < 1 || $port > 65535) {
            $problems[] = ['path' => 'smtp/port', 'message' => 'must be a port number from 1 to 65535'];
        }
        if (!is_string($user) || $user === '' || preg_match('/[\r\n]/', $user) === 1) {
            $problems[] = ['path' => 'smtp/user', 'message' => 'must be the mailbox\'s login'];
        }
        if (!is_string($from) || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            $problems[] = ['path' => 'smtp/from', 'message' => 'must be an email address'];
        }
        // Port 465 speaks TLS from the first byte (RFC 8314); every other port upgrades with STARTTLS.
        $encryption = $smtp['encryption'] ?? ($port === 465 ? 'tls' : 'starttls');
        if ($encryption !== 'starttls' && $encryption !== 'tls') {
            $problems[] = ['path' => 'smtp/encryption', 'message' => 'must be starttls or tls: the password never travels unencrypted'];
        }
        if (count($problems) > $before || !is_string($host) || !is_int($port) || !is_string($user) || !is_string($from) || ($encryption !== 'starttls' && $encryption !== 'tls')) {
            return null;
        }

        return new Smtp($host, $port, $user, $from, $encryption);
    }

    private static function show(mixed $value): string
    {
        return is_string($value) ? $value : (string) json_encode($value);
    }
}
