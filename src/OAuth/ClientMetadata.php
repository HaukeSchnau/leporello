<?php

declare(strict_types=1);

namespace Leporello\OAuth;

use Leporello\AtomicFiles;
use Leporello\Json;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * Client ID Metadata Documents, fetched only from the hosts of known clients. This is the one
 * outbound fetch Leporello makes from a URL it was given (security baseline item 10), so a client ID
 * off the allowlist is refused before anything connects anywhere.
 *
 * Documents are kept in `storage/oauth-clients/<sha256 of the client ID>.json` for five minutes,
 * which is what both clients' `Cache-Control` asks for.
 */
final readonly class ClientMetadata
{
    /** Claude's and ChatGPT's. ChatGPT may use a client ID per connection, so the list names hosts, not URLs. */
    public const array HOSTS = ['claude.ai', 'chatgpt.com'];

    private const int CACHE_SECONDS = 300;
    private const int TIMEOUT_SECONDS = 5;
    private const int MAX_BYTES = 65536;

    private function __construct(
        private string $folder,
        private AtomicFiles $files,
    ) {}

    public static function of(SiteFiles $site): self
    {
        return new self($site->storage('oauth-clients'), new AtomicFiles($site->storage('tmp')));
    }

    /** Whether $clientId is an HTTPS URL on an allowlisted host, with a path and nothing else: no port, user, query or fragment. */
    public static function allows(string $clientId): bool
    {
        $hosts = implode('|', array_map(static fn (string $host): string => preg_quote($host, '#'), self::HOSTS));

        return preg_match("#\\Ahttps://(?:$hosts)/[A-Za-z0-9._~!$&'()*+,;=:@%/-]+\\z#", $clientId) === 1;
    }

    /** The client $clientId names, or null when it is off the allowlist or its document does not describe a client this server can serve. */
    public function client(string $clientId): ?Client
    {
        if (!self::allows($clientId)) {
            return null;
        }
        $file = "$this->folder/" . hash('sha256', $clientId) . '.json';
        $cached = json_decode((string) @file_get_contents($file), true);
        if (is_array($cached) && is_int($cached['fetchedAt'] ?? null) && $cached['fetchedAt'] > time() - self::CACHE_SECONDS) {
            return Client::fromDocument($clientId, $cached['document'] ?? null);
        }
        $document = self::fetch($clientId);
        $client = Client::fromDocument($clientId, $document);
        if ($client !== null) {
            $this->files->replace($file, Json::encode(['fetchedAt' => time(), 'document' => $document]));
        }

        return $client;
    }

    /**
     * A TLS connection to port 443 of an allowlisted $host, with its certificate verified. The doctor
     * check opens the same one, so it tests what the fetch needs.
     *
     * @return resource|false
     */
    public static function connect(string $host): mixed
    {
        if (!in_array($host, self::HOSTS, true)) {
            throw new \LogicException("$host is not on the allowlist.");
        }
        $ca = TestHooks::outboundCa();
        $context = stream_context_create(['ssl' => ['peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true, ...($ca === null ? [] : ['cafile' => $ca])]]);

        return @stream_socket_client('ssl://' . (TestHooks::outboundAddress() ?? "$host:443"), $errorCode, $error, self::TIMEOUT_SECONDS, STREAM_CLIENT_CONNECT, $context);
    }

    /**
     * GETs the document over HTTPS with a verified certificate. No redirect is followed, the whole
     * fetch has five seconds, and a document over 64 KiB is refused.
     *
     * @return mixed the decoded JSON, or null when the fetch failed
     */
    private static function fetch(string $clientId): mixed
    {
        $host = (string) parse_url($clientId, PHP_URL_HOST);
        $path = (string) parse_url($clientId, PHP_URL_PATH);
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;
        $socket = self::connect($host);
        if ($socket === false) {
            return null;
        }
        // HTTP/1.0, so the answer is never chunked and ends when the server closes.
        fwrite($socket, "GET $path HTTP/1.0\r\nHost: $host\r\nAccept: application/json\r\nUser-Agent: Leporello\r\n\r\n");
        $response = '';
        while (!feof($socket) && strlen($response) <= self::MAX_BYTES + 8192 && ($left = $deadline - microtime(true)) > 0) {
            stream_set_timeout($socket, (int) $left, (int) (fmod($left, 1) * 1e6));
            $chunk = fread($socket, 8192);
            if ($chunk === false || ($chunk === '' && stream_get_meta_data($socket)['timed_out'])) {
                break;
            }
            $response .= $chunk;
        }
        $complete = feof($socket);
        fclose($socket);
        [$head, $body] = explode("\r\n\r\n", $response, 2) + [1 => ''];
        if (!$complete || preg_match('~\AHTTP/1\.[01] 200 ~', $head) !== 1 || strlen($body) > self::MAX_BYTES) {
            return null;
        }
        return json_decode($body, true);
    }
}
