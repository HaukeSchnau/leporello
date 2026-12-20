<?php

declare(strict_types=1);

namespace Leporello;

use Leporello\Changes\Adopt;
use Leporello\Changes\Drift;
use Leporello\Changes\Migrate;
use Leporello\Changes\Migrations;
use Leporello\Changes\Publish;
use Leporello\Content\Ids;
use Leporello\Render\ClockReads;
use Leporello\Schema\SchemaError;
use Leporello\Schema\Site;
use Leporello\Users\AccountError;
use Leporello\Users\Accounts;

/** The `leporello` command. It works on the Site in the current directory, a Site's repository or a webspace, and prints JSON. */
final class Cli
{
    public const string VERSION = '0.0.0';

    private const string USAGE = <<<'TXT'
        Usage: leporello <command>

          build          write the Schema dump to build/schema.json
          check          build, then report every problem in the Site
          publish <id>   Publish the pending Change set <id>
          due            Publish every scheduled Change set whose time has come
          adopt          record hand edits to page.json as a Change set by sync
          migrate [<format>]
                         bring Content to the format this release needs, or up or down to <format>
          setup:secret   mint the one-time secret that creates the first admin
          user:create --admin <email>
                         create the first admin; reads LEPORELLO_SETUP_SECRET and LEPORELLO_PASSWORD
          --version      print the version

        TXT;

    /**
     * @param list<string> $arguments the command line without the program name
     * @param resource $stdout
     * @param resource $stderr
     */
    public static function run(array $arguments, $stdout, $stderr): int
    {
        try {
            $site = SiteFiles::at((string) getcwd());
            [$exitCode, $output] = match (true) {
                $arguments === ['--version'] => [0, null],
                $arguments === ['build'] => self::build($site, $site->schema()),
                $arguments === ['check'] => self::check($site),
                $arguments === ['adopt'] => self::adopt($site),
                $arguments === ['due'] => self::due($site),
                $arguments === ['migrate'] => self::migrate($site, null),
                count($arguments) === 2 && $arguments[0] === 'migrate' && ctype_digit($arguments[1]) => self::migrate($site, (int) $arguments[1]),
                $arguments === ['setup:secret'] => [0, ['setupSecret' => Accounts::of($site)->mintSetupSecret()]],
                count($arguments) === 3 && array_slice($arguments, 0, 2) === ['user:create', '--admin'] => self::createFirstAdmin($site, $arguments[2]),
                count($arguments) === 2 && $arguments[0] === 'publish' && Ids::isChangeSet($arguments[1]) => self::publish($site, $arguments[1]),
                count($arguments) === 2 && $arguments[0] === 'publish' => throw new UsageError("{$arguments[1]} is not a Change set ID."),
                default => throw new UsageError(),
            };
        } catch (UsageError $e) {
            fwrite($stderr, ($e->getMessage() === '' ? '' : $e->getMessage() . "\n") . self::USAGE);

            return 2;
        } catch (ContentError | SchemaError | AccountError | \JsonException $e) {
            fwrite($stdout, Json::encode(['error' => $e->getMessage()]));

            return 1;
        }

        fwrite($stdout, $output === null ? 'leporello ' . self::VERSION . "\n" : Json::encode($output));

        return $exitCode;
    }

    /** @return array{int, array<string, string>} */
    private static function build(SiteFiles $site, Site $schema): array
    {
        $dump = Json::encode($schema->toDump());
        $build = "$site->code/build";
        if (!is_dir($build) && !mkdir($build) && !is_dir($build)) {
            throw new \RuntimeException('Could not create build/.');
        }
        file_put_contents("$build/schema.json", $dump);

        return [0, ['schema' => 'build/schema.json']];
    }

    /**
     * Builds the dump, then lists each kind of problem under its own key, and the Stale translations
     * last. The command fails when any list of problems is non-empty, and a kind that could not be
     * checked is left out.
     *
     * @return array{int, array<string, list<mixed>>}
     */
    private static function check(SiteFiles $site): array
    {
        $schema = $site->schema();
        self::build($site, $schema);
        [$content, $stale] = (new Check($site->content, $schema))();
        $problems = ['content' => $content];
        try {
            $problems['drift'] = (new Drift($site->content, $schema->sourceLanguage()))->find();
        } catch (ContentError $e) {
            // Drift reads every page.json strictly. A Page the content list already names as broken
            // must not hide that list behind a bare error.
            if ($problems['content'] === []) {
                throw $e;
            }
        }
        $problems['clockReads'] = ClockReads::in($site->code);
        $exitCode = array_filter($problems) === [] ? 0 : 1;

        // A Stale translation is work to do, not a problem, so it leaves the exit code alone.
        return [$exitCode, $problems + ['stale' => $stale]];
    }

    /** @return array{int, array<string, mixed>} */
    private static function adopt(SiteFiles $site): array
    {
        $schema = $site->schema();

        return [0, (new Adopt($site->content, $schema->sourceLanguage(), Publish::of($site, $schema)))()];
    }

    /**
     * The secret and the password come from the environment, since other users on a shared host
     * can read a process's arguments.
     *
     * @return array{int, array<string, mixed>}
     */
    private static function createFirstAdmin(SiteFiles $site, string $email): array
    {
        $password = getenv('LEPORELLO_PASSWORD');
        if ($password === false || $password === '') {
            throw new AccountError('Set LEPORELLO_PASSWORD to the new admin\'s password.');
        }
        $account = Accounts::of($site)->createFirstAdmin((string) getenv('LEPORELLO_SETUP_SECRET'), $email, $password);

        return [0, ['account' => $account->toJson()]];
    }

    /** @return array{int, array<string, mixed>} */
    private static function publish(SiteFiles $site, string $id): array
    {
        $answer = Publish::of($site, $site->schema())($id);

        return [in_array($answer['result'], ['live', 'already'], true) ? 0 : 1, $answer];
    }

    /** @return array{int, array<string, mixed>} */
    private static function migrate(SiteFiles $site, ?int $target): array
    {
        $schema = $site->schema();

        return [0, (new Migrate($site->content, Publish::of($site, $schema), Migrations::shipped()))($target)];
    }

    /** @return array{int, array<string, mixed>} */
    private static function due(SiteFiles $site): array
    {
        $due = Publish::of($site, $site->schema())->due();
        $failed = array_filter($due['applied'], static fn (array $answer) => !in_array($answer['result'], ['live', 'already'], true));

        return [$failed === [] ? 0 : 1, $due];
    }
}
