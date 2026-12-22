<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 on Apache: sessions stay out of the HTML cache, and the storage folder is denied. */
#[Group('apache')]
final class LoginApacheTest extends TestCase
{
    use FirstAdmin;
    use ApacheWebspace {
        setUp as private setUpWebspace;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';

    private string $accountId;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->accountId = $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
    }

    public function testTheApiIsNeverServedFromOrWrittenToTheCache(): void
    {
        $login = $this->login();
        self::assertSame(200, $login['status'], $login['body']);
        self::assertSame('index.php', $this->lastServed());
        self::assertStringContainsString('Secure', $login['headers']['set-cookie']);
        $cookie = explode(';', $login['headers']['set-cookie'])[0];

        foreach ([200 => ['Cookie' => $cookie], 401 => []] as $status => $headers) {
            foreach (['/panel/api/session', '/panel/api/session/'] as $path) {
                for ($i = 0; $i < 2; $i++) {
                    self::assertSame($path === '/panel/api/session' ? $status : 404, $this->get($path, $headers)['status'], $path);
                    self::assertSame('index.php', $this->lastServed(), $path);
                }
            }
        }

        self::assertDirectoryDoesNotExist("$this->site/cache/panel");
        $this->get('/');
        $cached = '';
        foreach (self::filesIn("$this->site/cache") as $file) {
            $cached .= file_get_contents($file);
        }
        self::assertStringContainsString('Backstube', $cached);
        self::assertStringNotContainsString(substr($cookie, strpos($cookie, '=') + 1), $cached);
    }

    public function testALoginThatFailsInTheServerKeepsThePasswordOutOfItsLog(): void
    {
        file_put_contents("$this->site/storage/accounts/$this->accountId.json", '{');

        self::assertSame(500, $this->login()['status']);

        $log = $this->serverLog();
        self::assertStringContainsString('Leporello\\Users\\Accounts->logIn(', $log, 'The log still says where it failed.');
        self::assertStringNotContainsString(substr(self::PASSWORD, 0, 8), $log);
    }

    public function testEveryFileInTheStorageFolderIsDenied(): void
    {
        $this->login();
        $this->login('Roggen seit 1987');
        $files = array_map(fn (string $file): string => substr($file, strlen("$this->site/")), self::filesIn("$this->site/storage"));
        self::assertContains("storage/accounts/$this->accountId.json", $files);
        self::assertGreaterThanOrEqual(3, count($files), 'An account, a session and a throttle counter.');

        foreach ($files as $file) {
            foreach (["/$file", '/' . strtoupper($file), '/' . ucfirst($file), "/cache/../$file", '/' . dirname($file) . '/'] as $path) {
                $response = $this->get($path);
                self::assertContains($response['status'], [403, 404], $path);
                foreach (['passwordHash', 'csrf', 'account'] as $key) {
                    self::assertStringNotContainsString($key, $response['body'], $path);
                }
            }
        }
    }

    /** @return list<string> every file below $folder */
    private static function filesIn(string $folder): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $files[] = $file->getPathname();
        }

        return $files;
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function login(string $password = self::PASSWORD): array
    {
        $body = json_encode(['email' => self::EMAIL, 'password' => $password], JSON_THROW_ON_ERROR);

        return $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], $body);
    }
}
