<?php

declare(strict_types=1);

namespace Leporello;

use Leporello\Changes\SiteLock;
use Leporello\Http\Request;
use Leporello\Media\ImagePipeline;
use Leporello\Media\Library;
use Leporello\Media\MediaFile;
use Leporello\Media\Upload;
use Leporello\OAuth\ClientMetadata;
use Leporello\Render\HtmlCache;

/**
 * The doctor check: what the host can do, tested from inside a web request, because the web's PHP
 * is the one whose limits and extensions count, and many shared hosts have no shell. Where a
 * capability is missing, the Site degrades instead of breaking, and the report says how.
 *
 * The probes that need a second request go to this server under PROBES: to the address it answered at,
 * or to the Site's own host name where that address is missing or refuses the connection. They answer
 * only to the one-time key a run keeps in `storage/doctor/probe` while it lasts. The report is kept
 * in `storage/doctor/report.json`, and its `lock` is the mode of the Site lock.
 *
 * @phpstan-type HostCheck array<string, mixed>
 * @phpstan-type DoctorReport array{checkedAt: string, lock: 'flock'|'mkdir', checks: array<string, HostCheck>}
 */
final readonly class Doctor
{
    public const string PROBES = '/_leporello/doctor/';

    /** The file `.htaccess` serves for the `%{TIME}` probe while the host ignores its long-past deadline. */
    public const string TIME_PROBE_FILE = 'cache/.time-probe';

    /** The page the HTML cache probe asks for. No Page's slug starts with a hyphen. */
    private const string CACHE_PROBE = '/-doctor/';

    /** The extensions Leporello needs. A preflight refuses a release where one is missing. */
    public const array EXTENSIONS = ['mbstring', 'json', 'zlib', 'ctype', 'tokenizer', 'zip'];
    private const int MEMORY_FLOOR_MB = 128;
    private const int TIMEOUT = 5;

    /** How long the upload probe waits for the server to take in a body as large as the largest film. */
    private const int UPLOAD_TIMEOUT = 20;

    /** A probe key older than this opens nothing, even if a run died before deleting it. */
    private const int KEY_LIFETIME = 60;

    /** What a host without a `.htaccess` in front of PHP passes with. */
    private const array FROM_PHP = ['ok' => true, 'servedBy' => 'php'];

    private const string UNREACHABLE = 'Der Server hat sich unter seiner eigenen Adresse nicht erreicht, deshalb ist das unbekannt.';

    /**
     * @param string $server where the probes go, as a socket URL
     * @param string $host the Host header this server answered to
     */
    private function __construct(
        private SiteFiles $site,
        private string $key,
        private string $server,
        private string $host,
    ) {}

    /**
     * Checks the host from within $request, keeps the report and returns it. The lock switches to
     * `mkdir` when `flock` does not exclude, and never back, since a later probe may just have
     * landed on the same web node.
     *
     * @return DoctorReport
     */
    public static function run(SiteFiles $site, Request $request): array
    {
        $files = new AtomicFiles($site->storage('tmp'));
        $keyFile = $site->storage('doctor') . '/probe';
        $doctor = new self($site, bin2hex(random_bytes(16)), self::reachable($request->server, $request->header('Host')), $request->header('Host'));
        $files->replace($keyFile, $doctor->key);
        try {
            $checks = $doctor->checks();
        } finally {
            @unlink($keyFile);
        }
        $report = [
            'checkedAt' => TestHooks::now(),
            'lock' => self::lockMode($site) === 'mkdir' || $checks['flock']['ok'] === false ? 'mkdir' : 'flock',
            'checks' => $checks,
        ];
        self::keep($site, $report);

        return $report;
    }

    /** @return array<string, mixed>|null the last run's report */
    public static function report(SiteFiles $site): ?array
    {
        $json = @file_get_contents(self::reportFile($site));
        $report = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($report)) {
            return null;
        }

        /** @var array<string, mixed> $report the file only ever holds what run() wrote */
        return $report;
    }

    /** Writes the kept report's PDF titles again as the library has them now, so it holds none that `redact` erased. */
    public static function refreshPdfTitles(SiteFiles $site): void
    {
        $report = self::report($site);
        if (is_array($report['checks'] ?? null) && isset($report['checks']['pdfText'])) {
            $report['checks']['pdfText'] = self::pdfText($site);
            self::keep($site, $report);
        }
    }

    /** @param array<string, mixed> $report */
    private static function keep(SiteFiles $site, array $report): void
    {
        (new AtomicFiles($site->storage('tmp')))->replace(self::reportFile($site), json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @return 'flock'|'mkdir' the Site lock's mode the doctor check chose, `flock` until it ran */
    public static function lockMode(SiteFiles $site): string
    {
        return (self::report($site)['lock'] ?? null) === 'mkdir' ? 'mkdir' : 'flock';
    }

    /**
     * What a probe answers, or null for a request without the running check's key. Answered before
     * anything takes the Site lock, which the check holds while it waits for the `flock` probe.
     *
     * @param bool $apacheTime whether Apache's `%{TIME}` arrived with the request
     * @param bool $rewritten whether Apache rewrote the request before PHP got it, as `.htaccess` does
     * @return array<string, bool|int>|null
     */
    public static function answerProbe(SiteFiles $site, string $path, Request $request, bool $apacheTime, bool $rewritten): ?array
    {
        $keyFile = $site->storagePath('doctor/probe');
        $key = @file_get_contents($keyFile);
        $age = time() - (int) @filemtime($keyFile);
        if (!is_string($key) || $key === '' || $age > self::KEY_LIFETIME || !hash_equals($key, $request->header('X-Leporello-Probe'))) {
            return null;
        }

        return match (substr($path, strlen(self::PROBES))) {
            'flock' => ['excluded' => SiteLock::flock("$site->content/.changes")->holdIfFree(static fn (): bool => true) === null],
            'time' => ['apacheTime' => $apacheTime, 'htaccess' => $apacheTime || $rewritten],
            'authorization' => ['authorization' => hash_equals("Bearer $key", $request->header('Authorization'))],
            'upload' => ['bytes' => self::length(Request::upload())],
            default => null,
        };
    }

    /** @return array<string, HostCheck> */
    private function checks(): array
    {
        [$time, $apacheTime] = $this->time();
        $flock = $this->flock();

        return [
            'php' => self::php(),
            'extensions' => self::extensions(),
            'memory' => self::memory(),
            'webp' => self::webp(),
            // A server that answered no small request would only make a large one wait.
            'upload' => $flock['ok'] === null ? self::unknown(self::UNREACHABLE) : $this->upload(),
            'flock' => $flock,
            'link' => $this->link(),
            'htaccessDeny' => $this->htaccessDeny(),
            'cache' => $this->cache($apacheTime !== null),
            'time' => $time,
            'apacheZone' => $time['ok'] === null ? self::unknown(self::UNREACHABLE) : $this->apacheZone($apacheTime),
            'authorization' => $this->authorization(),
            'outboundHttps' => self::outboundHttps(),
            'pdfText' => self::pdfText($this->site),
        ];
    }

    /**
     * The PDFs whose text could not be read when they were uploaded, so search finds them only by
     * their title and caption.
     *
     * @return HostCheck
     */
    private static function pdfText(SiteFiles $site): array
    {
        $fallback = array_map(static fn (MediaFile $file) => ['id' => $file->id, 'title' => $file->field('title')], Library::of($site)->withoutText());
        $names = implode(', ', array_map(static fn (array $file) => is_string($file['title']) ? "{$file['title']} ({$file['id']})" : $file['id'], $fallback));

        return self::check($fallback === [], ['fallback' => $fallback], count($fallback) === 1
            ? "Aus einer PDF-Datei ließ sich kein Text lesen, deshalb findet die Suche sie nur über Titel und Bildunterschrift: $names."
            : 'Aus ' . count($fallback) . " PDF-Dateien ließ sich kein Text lesen, deshalb findet die Suche sie nur über Titel und Bildunterschrift: $names.");
    }

    /**
     * Leporello's code does not even load on PHP before 8.3, so a run proves the floor.
     *
     * @return HostCheck
     */
    private static function php(): array
    {
        return ['ok' => true, 'version' => PHP_VERSION];
    }

    /** @return HostCheck */
    private static function extensions(): array
    {
        $missing = array_values(array_filter(self::EXTENSIONS, static fn (string $name): bool => !extension_loaded($name)));
        $images = array_values(array_filter(['gd', 'imagick'], extension_loaded(...)));
        $problems = [];
        if ($missing !== []) {
            $problems[] = 'Es fehlen die PHP-Erweiterungen ' . implode(', ', $missing) . '.';
        }
        if ($images === []) {
            $problems[] = 'Weder GD noch Imagick ist installiert, deshalb lassen sich keine Bilder hochladen.';
        }

        return self::check($problems === [], ['missing' => $missing, 'images' => $images, 'intl' => extension_loaded('intl')], implode(' ', $problems));
    }

    /** @return HostCheck */
    private static function memory(): array
    {
        $limit = ImagePipeline::memoryLimit();
        $budget = ImagePipeline::budget();
        $megabytes = $limit === null ? null : intdiv($limit, 1 << 20);
        $pixels = $budget === null ? null : round($budget, 1);

        return self::check(
            $megabytes === null || $megabytes >= self::MEMORY_FLOOR_MB,
            ['memoryLimitMb' => $megabytes, 'pixelBudgetMp' => $pixels],
            sprintf('memory_limit ist %d MB, weniger als %d MB. Bilder dürfen deshalb höchstens %s Megapixel haben.', $megabytes, self::MEMORY_FLOOR_MB, number_format((float) $pixels, 1, ',', '.')),
        );
    }

    /** @return HostCheck */
    private static function webp(): array
    {
        return self::check(extension_loaded('gd') && (imagetypes() & IMG_WEBP) !== 0, [], 'GD kann kein WebP schreiben. Bilder werden nur als JPEG oder PNG ausgeliefert.');
    }

    /**
     * How large a body reaches PHP. A host may cap it in the web server, which PHP cannot read, so a
     * request as large as the largest film goes out, then half as large, until one arrives.
     *
     * @return HostCheck
     */
    private function upload(): array
    {
        $most = max(Upload::MAX_BYTES);
        for ($bytes = $most; $bytes >= 1 << 20; $bytes >>= 1) {
            $answer = $this->send($bytes);
            if ($answer === null) {
                return self::unknown(self::UNREACHABLE);
            }
            if (($answer['bytes'] ?? null) === $bytes) {
                return self::check($bytes === $most, ['maxBytes' => $bytes], sprintf('Der Webserver nimmt keine Datei an, die größer als %d MB ist. Leporello nimmt Filme und Tonaufnahmen bis %d MB, wenn der Hoster es erlaubt.', $bytes >> 20, $most >> 20));
            }
        }

        return self::check(false, ['maxBytes' => 1 << 20], 'Der Webserver nimmt nicht einmal eine Datei von 1 MB an, deshalb schlägt das Hochladen fehl.');
    }

    /** @return array<string, int> the most bytes an upload of each kind may have: what Leporello takes, or less where the last check found that the host takes less */
    public static function uploadLimits(SiteFiles $site): array
    {
        $checks = self::report($site)['checks'] ?? null;
        $upload = is_array($checks) ? $checks['upload'] ?? null : null;
        $host = is_array($upload) && is_int($upload['maxBytes'] ?? null) ? $upload['maxBytes'] : PHP_INT_MAX;

        return array_map(static fn (int $bytes): int => min($bytes, $host), Upload::MAX_BYTES);
    }

    /**
     * Sends the upload probe a body of $bytes zeros.
     *
     * @return array<string, mixed>|null what PHP answered, empty when the server refused the body, null when it can't be reached or takes too long
     */
    private function send(int $bytes): ?array
    {
        $socket = self::connect($this->server, $this->host);
        if ($socket === false) {
            return null;
        }
        stream_set_timeout($socket, self::UPLOAD_TIMEOUT);
        $deadline = microtime(true) + self::UPLOAD_TIMEOUT;
        fwrite($socket, 'PUT ' . self::PROBES . "upload HTTP/1.0\r\nHost: $this->host\r\nX-Leporello-Probe: $this->key\r\nContent-Type: application/octet-stream\r\nContent-Length: $bytes\r\n\r\n");
        $block = str_repeat("\0", 1 << 16);
        // Without blocking, since a server that stops reading but stays connected would hold the check for ever.
        stream_set_blocking($socket, false);
        for ($sent = 0; $sent < $bytes; $sent += $written) {
            [$read, $write, $except] = [null, [$socket], null];
            if (stream_select($read, $write, $except, self::UPLOAD_TIMEOUT) !== 1 || microtime(true) > $deadline) {
                fclose($socket);

                return null;
            }
            // A server that refuses the body closes the connection, and then a write fails.
            $written = @fwrite($socket, $block, max(0, $bytes - $sent));
            if ($written === false) {
                break;
            }
        }
        stream_set_blocking($socket, true);
        $response = @stream_get_contents($socket);
        $timedOut = stream_get_meta_data($socket)['timed_out'];
        fclose($socket);
        if ($timedOut) {
            return null;
        }

        return self::answer(self::parsed($response) ?? [0, '']) ?? [];
    }

    /** @param resource $stream */
    private static function length($stream): int
    {
        for ($length = 0; !feof($stream); $length += strlen((string) fread($stream, 1 << 16)));

        return $length;
    }

    /**
     * Whether a second request is refused the `flock` this one holds on the Site lock's file.
     *
     * @return HostCheck
     */
    private function flock(): array
    {
        $answer = SiteLock::flock("{$this->site->content}/.changes")->hold(fn (): ?array => $this->probe('flock'));
        $excluded = $answer['excluded'] ?? null;

        return !is_bool($excluded)
            ? self::unknown(self::UNREACHABLE)
            : self::check($excluded, $excluded ? [] : ['fallback' => 'mkdir'], 'flock sperrt auf diesem Host nicht über Anfragen hinweg. Leporello sperrt die Website deshalb mit mkdir.');
    }

    /**
     * Whether `link()` works where the Change log commits, and refuses a name that exists.
     *
     * @return HostCheck
     */
    private function link(): array
    {
        if (!function_exists('link')) {
            return self::check(false, ['fallback' => 'fopen'], 'link() ist abgeschaltet. Leporello legt Einträge im Änderungsprotokoll deshalb mit fopen im Modus x an.');
        }
        $tmp = "{$this->site->content}/.changes/tmp";
        if (!is_dir($tmp)) {
            @mkdir($tmp);
        }
        $name = "$tmp/doctor-" . bin2hex(random_bytes(8));
        touch("$name.source");
        $exclusive = @link("$name.source", "$name.link") && !@link("$name.source", "$name.link");
        @unlink("$name.link");
        @unlink("$name.source");

        return self::check($exclusive, [], 'link() legt im Ordner content/ keine exklusiven Namen an. Veröffentlichen ist auf diesem Host nicht sicher.');
    }

    /**
     * Whether the web server refuses the probe key's own file in `storage/`.
     *
     * @return HostCheck
     */
    private function htaccessDeny(): array
    {
        $response = $this->get('/storage/doctor/probe');

        return $response === null
            ? self::unknown(self::UNREACHABLE)
            : self::check($response[0] !== 200 || !str_contains($response[1], $this->key), [], 'Der Webserver liefert Dateien aus storage/ aus. Konten, Sitzungen und Tokens sind nicht geschützt.');
    }

    /**
     * Whether the web server answers a cached page itself. Where it doesn't, visitors still get every
     * page, only slower, so nothing else would show it. Without a `.htaccess` in front of PHP, as on
     * nginx, nobody expects it to: every page comes from PHP, and that is no fault.
     *
     * @return HostCheck
     */
    private function cache(bool $throughHtaccess): array
    {
        if ($this->site->webspace === null) {
            return self::FROM_PHP;
        }
        $folder = "{$this->site->webspace}/cache" . rtrim(self::CACHE_PROBE, '/');
        $page = hash('sha256', $this->key);
        // Under the Site lock, because clearing the cache deletes folders. Not during the request, whose PHP may take it.
        $lock = SiteLock::of($this->site);
        $lock->hold(static function () use ($folder, $page): void {
            is_dir($folder) || mkdir($folder, 0777, true);
            file_put_contents("$folder/index.html", $page);
        });
        try {
            $response = $this->get(self::CACHE_PROBE);
        } finally {
            $lock->hold(static function () use ($folder): void {
                @unlink("$folder/index.html");
                @rmdir($folder);
            });
        }

        return match (true) {
            $response === null => self::unknown(self::UNREACHABLE),
            !$throughHtaccess => self::FROM_PHP,
            default => self::check($response === [200, $page], [], 'Der Webserver liefert keine Seiten aus dem HTML-Cache. Jeder Aufruf läuft über PHP, deshalb laden die Seiten langsamer.'),
        };
    }

    /**
     * Whether a cache rule whose deadline has passed hands the request to PHP, as the wake-up needs. Without
     * a `.htaccess` every visit reaches PHP, so what is due goes live with the next one.
     *
     * @return array{HostCheck, ?bool} the check, and whether Apache's clock reaches PHP: null without a `.htaccess` in front of PHP
     */
    private function time(): array
    {
        if ($this->site->webspace !== null) {
            file_put_contents("{$this->site->webspace}/" . self::TIME_PROBE_FILE, "cache\n");
        }
        $response = $this->get(self::PROBES . 'time', ['X-Leporello-Probe' => $this->key]);
        if ($response === null) {
            return [self::unknown(self::UNREACHABLE), null];
        }
        $answer = self::answer($response);
        if ($answer !== null && ($answer['htaccess'] ?? null) !== true) {
            return [self::FROM_PHP, null];
        }
        $check = self::check($answer !== null, [], 'Der Webserver beachtet %{TIME} nicht und liefert Seiten nach ihrer Frist weiter aus dem Cache. Geplante Änderungen gehen erst beim nächsten Aufruf über PHP live, etwa durch einen Cron-Aufruf von /_leporello/tick.');

        // An answer from the cache went through `.htaccess` too, and says nothing against the clock.
        return [$check, $answer === null || ($answer['apacheTime'] ?? null) === true];
    }

    /**
     * The zone PHP learned from Apache's `%{TIME}`, and whether it is the Site's zone or UTC. Without a
     * `.htaccess` only PHP's clock counts, so no other zone can be wrong.
     *
     * @param ?bool $apacheTime whether Apache's clock reaches PHP, from time(), null without a `.htaccess`
     * @return HostCheck
     */
    private function apacheZone(?bool $apacheTime): array
    {
        $zone = HtmlCache::of($this->site)?->apacheZone();
        if ($apacheTime === null || $zone === null) {
            return self::FROM_PHP;
        }
        if (!$apacheTime) {
            $name = $zone->zone->getName();

            return self::check(false, ['zone' => $name], "Der Webserver gibt seine Uhrzeit nicht an PHP weiter. Leporello nimmt deshalb an, dass er in der Zeitzone $name läuft. Stimmt das nicht, gehen geplante Änderungen zu früh oder zu spät live.");
        }
        $warning = $zone->warning($this->site->config()->zone);
        if ($warning === null) {
            return ['ok' => true, 'zone' => $zone->zone->getName()];
        }

        return ['ok' => false, 'zone' => $zone->zone->getName(), 'offset' => $warning['offset'], 'siteZone' => $warning['siteZone'], 'message' => $warning['message']];
    }

    /** @return HostCheck */
    private function authorization(): array
    {
        $arrived = $this->probe('authorization', ['Authorization' => "Bearer $this->key"])['authorization'] ?? null;
        if (!is_bool($arrived)) {
            return self::unknown(self::UNREACHABLE);
        }

        return $arrived
            ? ['ok' => true]
            : ['ok' => false, 'fallback' => 'X-Api-Key', 'message' => 'Apache gibt den Authorization-Header nicht an PHP weiter. Assistenten senden ihr Token deshalb im Header X-Api-Key.'];
    }

    /**
     * Whether the connection the OAuth metadata fetch opens, to the first allowlisted host, verifies
     * and gets an HTTP answer, whatever its status.
     *
     * @return HostCheck
     */
    private static function outboundHttps(): array
    {
        $host = ClientMetadata::HOSTS[0];
        $socket = ClientMetadata::connect($host);
        $answered = false;
        if ($socket !== false) {
            stream_set_timeout($socket, self::TIMEOUT);
            fwrite($socket, "HEAD / HTTP/1.0\r\nHost: $host\r\nUser-Agent: Leporello\r\n\r\n");
            $answered = preg_match('~\AHTTP/1\.[01] \d{3}\b~', (string) fgets($socket)) === 1;
            fclose($socket);
        }

        return self::check($answered, [], 'Ausgehende HTTPS-Verbindungen schlagen fehl. Claude und ChatGPT können sich nicht per OAuth anmelden; persönliche Tokens funktionieren weiter.');
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, mixed>|null what PHP answered the probe, or null when PHP did not answer it
     */
    private function probe(string $name, array $headers = []): ?array
    {
        $response = $this->get(self::PROBES . $name, ['X-Leporello-Probe' => $this->key] + $headers);

        return $response === null ? null : self::answer($response);
    }

    /**
     * @param array{int, string} $response
     * @return array<string, mixed>|null
     */
    private static function answer(array $response): ?array
    {
        $answer = $response[0] === 200 ? json_decode($response[1], true) : null;
        if (!is_array($answer)) {
            return null;
        }

        /** @var array<string, mixed> $answer answerProbe() answers with a JSON object */
        return $answer;
    }

    /**
     * Where the probes reach this server: $server, or the same port at the Site's host name. Some shared
     * hosts tell PHP no address, and their loopback refuses the connection.
     *
     * @param string $host the Host header, which the front controller checked against the config
     */
    private static function reachable(string $server, string $host): string
    {
        $byName = (string) preg_replace('~//.*(?=:\d+\z)~', '//' . preg_replace('/:\d+\z/', '', $host), $server);
        foreach ([$server, $byName] as $candidate) {
            $socket = self::connect($candidate, $host);
            if ($socket !== false) {
                fclose($socket);

                return $candidate;
            }
        }

        return $server;
    }

    /**
     * Over TLS the certificate is not checked: the address came from the server or the config, and the
     * requests carry nothing but this run's key. The handshake names the Site, since a server with many
     * Sites picks the one that answers by that name before it reads the Host header.
     *
     * @return resource|false
     */
    private static function connect(string $server, string $host): mixed
    {
        $name = (string) preg_replace('/:\d+\z/', '', $host);
        $context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'peer_name' => $name]]);

        return @stream_socket_client($server, $errorCode, $error, self::TIMEOUT, STREAM_CLIENT_CONNECT, $context);
    }

    /**
     * A GET to this server.
     *
     * @param array<string, string> $headers
     * @return array{int, string}|null the status and body, or null without an answer
     */
    private function get(string $path, array $headers = []): ?array
    {
        $socket = self::connect($this->server, $this->host);
        if ($socket === false) {
            return null;
        }
        stream_set_timeout($socket, self::TIMEOUT);
        $request = "GET $path HTTP/1.0\r\nHost: $this->host\r\n";
        foreach ($headers as $name => $value) {
            $request .= "$name: $value\r\n";
        }
        fwrite($socket, "$request\r\n");
        $response = stream_get_contents($socket);
        fclose($socket);

        return self::parsed($response);
    }

    /** @return array{int, string}|null the status and body */
    private static function parsed(string|false $response): ?array
    {
        return $response !== false && preg_match('~\AHTTP/1\.[01] (\d{3})[^\r\n]*\r\n.*?\r\n\r\n(.*)\z~s', $response, $match) === 1 ? [(int) $match[1], $match[2]] : null;
    }

    /**
     * @param array<string, mixed> $facts
     * @return HostCheck
     */
    private static function check(bool $ok, array $facts, string $message): array
    {
        return ['ok' => $ok, ...$facts, ...($ok ? [] : ['message' => $message])];
    }

    /** @return HostCheck */
    private static function unknown(string $message): array
    {
        return ['ok' => null, 'message' => $message];
    }

    private static function reportFile(SiteFiles $site): string
    {
        return $site->storagePath('doctor/report.json');
    }
}
