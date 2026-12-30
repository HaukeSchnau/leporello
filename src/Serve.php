<?php

declare(strict_types=1);

namespace Leporello;

use Leporello\Http\Front;
use Leporello\Media\Library;
use Leporello\Media\Upload;
use Leporello\Users\Accounts;
use Leporello\Users\Sessions;
use Leporello\Users\Stage;

/**
 * `leporello serve`: the Site in this repository on PHP's built-in server, for the person who builds
 * it. `.leporello/` stands in for the webspace, with the repository as its live release and its
 * `content/` and `media/`, so an edit in the panel changes the repository's files. A change to
 * `site/` or `assets/` is built before the next answer.
 */
final class Serve
{
    private const string FOLDER = '.leporello';
    private const string LOGIN = '/_leporello/serve/login/';

    /** Which files Apache would send itself. The rest go through PHP, as `.htaccess` sends them. */
    private const string STATIC = '~\A/(?:media/md_[0-9A-HJKMNP-TV-Z]{26}/[0-9a-f]{16}(?:-[1-9][0-9]{0,3})?\.(?:' . Upload::EXTENSION . ')|search/[a-z]+(?:-[a-z]+)*/(?:manifest\.json|[0-9a-f]{16}/(?:t/[0-9a-f]+|[mf]/[0-9]+)\.gz))\z~';

    /**
     * Prints where the Site is and serves it until the process is stopped.
     *
     * @param resource $stdout
     */
    public static function run(string $folder, int $port, $stdout): never
    {
        if (!function_exists('pcntl_exec')) {
            throw new UsageError('serve needs PHP\'s pcntl extension.');
        }
        $webspace = "$folder/" . self::FOLDER;
        foreach (['pointers', 'releases', 'cache', 'search'] as $name) {
            if (!is_dir("$webspace/$name") && !mkdir("$webspace/$name", 0777, true)) {
                throw new \RuntimeException('Could not create ' . self::FOLDER . "/$name/.");
            }
        }
        file_put_contents("$webspace/.gitignore", "*\n");
        touch("$webspace/pointers/00000001-local");
        foreach (['releases/local' => $folder, 'content' => "$folder/content", 'media' => "$folder/media"] as $link => $target) {
            if (!is_dir($target)) {
                mkdir($target);
            }
            if (!is_link("$webspace/$link")) {
                symlink($target, "$webspace/$link");
            }
        }
        $token = bin2hex(random_bytes(16));
        $url = "http://localhost:$port";
        fwrite($stdout, Json::encode(['site' => "$url/", 'panel' => $url . self::LOGIN . $token]));
        // From PHP 8.6 on, its server holds every body to post_max_size, an upload by PUT too. Web servers don't.
        $arguments = ['-d', 'opcache.revalidate_freq=0', '-d', 'post_max_size=' . (max(Upload::MAX_BYTES) >> 20) + 1 . 'M', '-S', "localhost:$port", '-t', $webspace, dirname(__DIR__) . '/webspace/serve.php'];
        $env = [
            'LEPORELLO_SERVE' => $token,
            'LEPORELLO_AUTOLOAD' => (string) realpath(is_string($GLOBALS['_composer_autoload_path'] ?? null) ? $GLOBALS['_composer_autoload_path'] : dirname(__DIR__) . '/vendor/autoload.php'),
            'PHP_CLI_SERVER_WORKERS' => '4',
        ] + getenv();
        // The server takes this process over, so whatever stops the command stops the server.
        pcntl_exec(PHP_BINARY, $arguments, $env);
        throw new \RuntimeException('Could not start PHP\'s built-in server.');
    }

    /** Answers one request of the built-in server, which `webspace/serve.php` hands on. */
    public static function answer(string $folder, string $token): void
    {
        // First: another website can point its own name at this machine, and its scripts then read what this answers.
        if (preg_replace('/:\d+\z/', '', is_string($_SERVER['HTTP_HOST'] ?? null) ? $_SERVER['HTTP_HOST'] : '') !== 'localhost') {
            http_response_code(421);

            return;
        }
        $webspace = "$folder/" . self::FOLDER;
        $path = parse_url(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
        $path = is_string($path) ? $path : '/';
        if (preg_match(self::STATIC, $path) === 1 && is_file($webspace . $path) && !Library::isOld($webspace . $path) && (!str_starts_with($path, '/media/') || is_file(dirname($webspace . $path) . '/media.json'))) {
            self::send($webspace . $path);

            return;
        }
        if (str_starts_with($path, self::LOGIN)) {
            self::logIn(SiteFiles::release($webspace, $folder), hash_equals($token, substr($path, strlen(self::LOGIN))));

            return;
        }
        $problems = self::rebuild($folder);
        if ($problems !== null && !str_starts_with($path, '/panel')) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo "leporello build\n\n$problems";

            return;
        }
        // Every Page renders again, so a hand edit to a template or a page.json shows at once.
        @unlink("$webspace/cache/.seq");
        Front::serve(webspace: $webspace, release: $folder);
    }

    /** Sends a file as Apache does, or the one range of it the request asks for, without which Safari plays no film. */
    public static function send(string $file): void
    {
        $extension = pathinfo($file, PATHINFO_EXTENSION);
        $size = (int) filesize($file);
        [$from, $to] = [0, $size - 1];
        header('Content-Type: ' . (array_flip(Upload::EXTENSIONS)[$extension] ?? ($extension === 'gz' ? 'application/gzip' : 'application/json')));
        header('X-Content-Type-Options: nosniff');
        header('Accept-Ranges: bytes');
        $range = is_string($_SERVER['HTTP_RANGE'] ?? null) ? $_SERVER['HTTP_RANGE'] : '';
        if (preg_match('/\Abytes=(\d*)-(\d*)\z/', $range, $match) === 1 && "$match[1]$match[2]" !== '') {
            [$from, $to] = $match[1] === '' ? [max(0, $size - (int) $match[2]), $to] : [(int) $match[1], $match[2] === '' ? $to : min($to, (int) $match[2])];
            if ($from > $to) {
                http_response_code(416);
                header("Content-Range: bytes */$size");

                return;
            }
            http_response_code(206);
            header("Content-Range: bytes $from-$to/$size");
        }
        header('Content-Length: ' . ($to - $from + 1));
        $stream = fopen($file, 'r');
        if ($stream !== false) {
            fseek($stream, $from);
            for ($left = $to - $from + 1; $left > 0 && !feof($stream); $left -= 1 << 16) {
                echo fread($stream, max(1, min($left, 1 << 16)));
            }
        }
    }

    /** Whether requests for this host are for `leporello serve`, whatever hosts the Site's config names. */
    public static function takes(string $host): bool
    {
        return PHP_SAPI === 'cli-server' && getenv('LEPORELLO_SERVE') !== false && $host === 'localhost';
    }

    /** Opens the panel as an admin without a password: whoever has the link started the server. */
    private static function logIn(SiteFiles $site, bool $allowed): void
    {
        if (!$allowed) {
            http_response_code(404);

            return;
        }
        $accounts = Accounts::of($site);
        $admins = array_filter($accounts->list(), static fn ($entry): bool => $entry->account->role === 'admin' && $entry->status === 'active');
        $admin = $admins === [] ? $accounts->createFirstAdmin($accounts->mintSetupSecret(), 'lokal@leporello.test', bin2hex(random_bytes(16))) : reset($admins)->account;
        [$id] = Sessions::of($site)->start($admin, Stage::Full);
        // Without Secure, since Safari keeps no such cookie from http://localhost.
        header("Set-Cookie: leporello_session=$id; Path=/panel/; HttpOnly; SameSite=Lax");
        header('Location: /panel/', response_code: 302);
    }

    /** Builds when `site/` or `assets/` changed since the last build. What went wrong, or null. */
    private static function rebuild(string $folder): ?string
    {
        $built = (int) @filemtime("$folder/build/schema.json");
        $changed = false;
        foreach (['site', 'assets'] as $name) {
            if (is_dir("$folder/$name")) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$folder/$name", \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $file) {
                    $changed = $changed || ($file instanceof \SplFileInfo && $file->getMTime() >= $built);
                }
            }
        }
        if (!$changed) {
            return null;
        }
        $answer = fopen('php://memory', 'w+');
        if ($answer === false) {
            throw new \RuntimeException('Could not open memory for the answer of build.');
        }
        chdir($folder);
        if (Cli::run(['build'], $answer, $answer) === 0) {
            // `build` leaves a file alone whose bytes stay the same.
            touch("$folder/build/schema.json");

            return null;
        }
        rewind($answer);

        return (string) stream_get_contents($answer);
    }
}
