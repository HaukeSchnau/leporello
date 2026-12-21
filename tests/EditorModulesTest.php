<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: a Site ships an editor module for a custom Field type as `site/editors/<type>.js`, and the
 * panel finds it with `GET /panel/api/editors` and loads it from the URL it names. The fixture's
 * custom type is `zeitraum`.
 */
final class EditorModulesTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use PanelClient;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string MODULE = "export default class extends HTMLElement {}\n";

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testASiteWithoutEditorModulesListsNone(): void
    {
        $response = $this->api('GET', 'editors');

        self::assertSame(200, $response['status'], $response['body']);
        self::assertSame('{"editors":{}}', $response['body']);
    }

    public function testAnEditorModuleIsListedAndServedToPeopleLoggedIn(): void
    {
        $this->ship('zeitraum.js', self::MODULE);

        $url = $this->listed()['zeitraum'] ?? null;

        self::assertSame('/panel/editors/zeitraum.' . substr(hash('sha256', self::MODULE), 0, 16) . '.js', $url);
        $module = $this->get($url, ['Cookie' => $this->anna['cookie']]);
        self::assertSame(200, $module['status']);
        self::assertSame(self::MODULE, $module['body']);
        self::assertSame('text/javascript; charset=utf-8', $module['headers']['content-type']);
        self::assertSame('nosniff', $module['headers']['x-content-type-options']);
        self::assertSame('private, max-age=31536000, immutable', $module['headers']['cache-control']);

        $anonymous = $this->get($url);
        self::assertSame(401, $anonymous['status']);
        self::assertSame('', $anonymous['body']);
    }

    public function testAChangedModuleGetsANewUrlAndTheOldOneIsGone(): void
    {
        $this->ship('zeitraum.js', self::MODULE);
        $old = $this->listed()['zeitraum'];
        $this->ship('zeitraum.js', "export default class extends HTMLElement { static version = 2 }\n");

        $new = $this->listed()['zeitraum'];

        self::assertNotSame($old, $new);
        self::assertSame(404, $this->get($old, ['Cookie' => $this->anna['cookie']])['status']);
        self::assertSame(200, $this->get($new, ['Cookie' => $this->anna['cookie']])['status']);
    }

    /** @return iterable<string, array{string}> */
    public static function pathsBesideTheModules(): iterable
    {
        $hash = static fn (string $bytes): string => substr(hash('sha256', $bytes), 0, 16);
        yield 'a module of a type the Schema does not declare' => ['/panel/editors/geheim.' . $hash(self::MODULE) . '.js'];
        yield 'the Schema itself' => ['/panel/editors/schema.' . $hash('') . '.js'];
        yield 'a parent folder' => ['/panel/editors/../schema.' . $hash('') . '.js'];
        yield 'an encoded slash' => ['/panel/editors/..%2Fschema.' . $hash('') . '.js'];
        yield 'no hash' => ['/panel/editors/zeitraum.js'];
        yield 'a hash of other bytes' => ['/panel/editors/zeitraum.' . $hash('other') . '.js'];
        yield 'another file type' => ['/panel/editors/zeitraum.' . $hash(self::MODULE) . '.php'];
    }

    #[DataProvider('pathsBesideTheModules')]
    public function testNothingButTheModuleOfADeclaredTypeIsServed(string $path): void
    {
        $this->ship('zeitraum.js', self::MODULE);
        $this->ship('geheim.js', self::MODULE);

        $response = $this->get($path, ['Cookie' => $this->anna['cookie']]);

        self::assertSame(404, $response['status']);
        self::assertSame(['zeitraum'], array_keys($this->listed()));
    }

    public function testAModuleThatLinksOutOfItsFolderIsNeitherListedNorServed(): void
    {
        mkdir($this->release() . '/site/editors');
        symlink('../schema.php', $this->release() . '/site/editors/zeitraum.js');
        $schema = (string) file_get_contents($this->release() . '/site/schema.php');

        $response = $this->get('/panel/editors/zeitraum.' . substr(hash('sha256', $schema), 0, 16) . '.js', ['Cookie' => $this->anna['cookie']]);

        self::assertSame(404, $response['status']);
        self::assertSame([], $this->listed());
    }

    private function ship(string $name, string $bytes): void
    {
        is_dir($this->release() . '/site/editors') || mkdir($this->release() . '/site/editors');
        file_put_contents($this->release() . "/site/editors/$name", $bytes);
    }

    /** @return array<string, string> */
    private function listed(): array
    {
        $response = $this->api('GET', 'editors');
        self::assertSame(200, $response['status'], $response['body']);
        $editors = self::decode($response['body'])['editors'];
        self::assertIsArray($editors);

        /** @var array<string, string> $editors */
        return $editors;
    }
}
