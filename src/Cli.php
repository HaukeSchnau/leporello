<?php

declare(strict_types=1);

namespace Leporello;

use Leporello\Changes\Adopt;
use Leporello\Changes\Drift;
use Leporello\Changes\Publish;
use Leporello\Content\Ids;
use Leporello\Schema\SchemaError;
use Leporello\Schema\Site;

/** The `leporello` command. It works on the Site in the current directory and prints JSON. */
final class Cli
{
    public const string VERSION = '0.0.0';

    private const string USAGE = <<<'TXT'
        Usage: leporello <command>

          build          write the Schema dump to build/schema.json
          check          build, then report problems in the Site: invalid Content, hand edits the log does not know
          publish <id>   Publish the pending Change set <id>
          adopt          record hand edits to page.json as a Change set by sync
          --version      print the version

        TXT;

    /**
     * @param list<string> $arguments the command line without the program name
     * @param resource $stdout
     * @param resource $stderr
     */
    public static function run(array $arguments, $stdout, $stderr): int
    {
        $site = (string) getcwd();
        try {
            [$exitCode, $output] = match (true) {
                $arguments === ['--version'] => [0, null],
                $arguments === ['build'] => self::build($site, self::schema($site)),
                $arguments === ['check'] => self::check($site),
                $arguments === ['adopt'] => self::adopt($site),
                count($arguments) === 2 && $arguments[0] === 'publish' && Ids::isChangeSet($arguments[1]) => self::publish($site, $arguments[1]),
                count($arguments) === 2 && $arguments[0] === 'publish' => throw new UsageError("{$arguments[1]} is not a Change set ID."),
                default => throw new UsageError(),
            };
        } catch (UsageError $e) {
            fwrite($stderr, ($e->getMessage() === '' ? '' : $e->getMessage() . "\n") . self::USAGE);

            return 2;
        } catch (ContentError | SchemaError | \JsonException $e) {
            fwrite($stdout, Json::encode(['error' => $e->getMessage()]));

            return 1;
        }

        fwrite($stdout, $output === null ? 'leporello ' . self::VERSION . "\n" : Json::encode($output));

        return $exitCode;
    }

    /** @return array{int, array<string, string>} */
    private static function build(string $site, Site $schema): array
    {
        $dump = Json::encode($schema->toDump());
        if (!is_dir("$site/build") && !mkdir("$site/build") && !is_dir("$site/build")) {
            throw new \RuntimeException('Could not create build/.');
        }
        file_put_contents("$site/build/schema.json", $dump);

        return [0, ['schema' => 'build/schema.json']];
    }

    /**
     * Builds the dump, then lists each kind of problem under its own key. The command fails when
     * any list is non-empty, and a kind that could not be checked is left out.
     *
     * @return array{int, array<string, list<mixed>>}
     */
    private static function check(string $site): array
    {
        $schema = self::schema($site);
        self::build($site, $schema);
        $problems = ['content' => (new Check($site, $schema))()];
        try {
            $problems['drift'] = (new Drift("$site/content", $schema->sourceLanguage()))->find();
        } catch (ContentError $e) {
            // Drift reads every page.json strictly. A Page the content list already names as broken
            // must not hide that list behind a bare error.
            if ($problems['content'] === []) {
                throw $e;
            }
        }

        return [array_filter($problems) === [] ? 0 : 1, $problems];
    }

    /** @return array{int, array<string, mixed>} */
    private static function adopt(string $site): array
    {
        return [0, (new Adopt("$site/content", self::schema($site)->sourceLanguage()))()];
    }

    /** @return array{int, array<string, mixed>} */
    private static function publish(string $site, string $id): array
    {
        $answer = (new Publish("$site/content", self::schema($site)))($id);

        return [in_array($answer['result'], ['live', 'already'], true) ? 0 : 1, $answer];
    }

    private static function schema(string $site): Site
    {
        $file = "$site/site/schema.php";
        if (!is_file($file)) {
            throw new SchemaError('site/schema.php is missing. Run leporello in the Site\'s folder.');
        }
        $schema = (static fn () => require $file)();
        if (!$schema instanceof Site) {
            throw new SchemaError('site/schema.php must return a Leporello\Schema\Site.');
        }

        return $schema;
    }
}
