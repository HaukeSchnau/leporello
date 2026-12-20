<?php

declare(strict_types=1);

namespace Leporello;

use Leporello\Changes\Adopt;
use Leporello\Changes\Drift;
use Leporello\Changes\Publish;
use Leporello\Changes\SiteLock;
use Leporello\Content\Ids;
use Leporello\Render\ClockReads;
use Leporello\Schema\SchemaError;
use Leporello\Schema\Site;

/** The `leporello` command. It works on the Site in the current directory, a Site's repository or a webspace, and prints JSON. */
final class Cli
{
    public const string VERSION = '0.0.0';

    private const string USAGE = <<<'TXT'
        Usage: leporello <command>

          build          write the Schema dump to build/schema.json
          check          build, then report every problem in the Site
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
        try {
            $site = SiteFiles::at((string) getcwd());
            [$exitCode, $output] = match (true) {
                $arguments === ['--version'] => [0, null],
                $arguments === ['build'] => self::build($site, $site->schema()),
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
     * Builds the dump, then lists each kind of problem under its own key. The command fails when
     * any list is non-empty, and a kind that could not be checked is left out.
     *
     * @return array{int, array<string, list<mixed>>}
     */
    private static function check(SiteFiles $site): array
    {
        $schema = $site->schema();
        self::build($site, $schema);
        $problems = ['content' => (new Check($site->content, $schema))()];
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

        return [array_filter($problems) === [] ? 0 : 1, $problems];
    }

    /** @return array{int, array<string, mixed>} */
    private static function adopt(SiteFiles $site): array
    {
        $schema = $site->schema();

        return [0, (new Adopt($site->content, $schema->sourceLanguage(), self::publisher($site, $schema)))()];
    }

    /** @return array{int, array<string, mixed>} */
    private static function publish(SiteFiles $site, string $id): array
    {
        $answer = self::publisher($site, $site->schema())($id);

        return [in_array($answer['result'], ['live', 'already'], true) ? 0 : 1, $answer];
    }

    private static function publisher(SiteFiles $site, Site $schema): Publish
    {
        return new Publish($site->content, $schema, self::lock("$site->content/.changes"));
    }

    /**
     * `LEPORELLO_LOCK=mkdir` picks the `mkdir` lock where `flock` does not exclude, with the lease
     * in seconds from `LEPORELLO_LOCK_LEASE`. Until the doctor check picks it, this is the setting.
     */
    private static function lock(string $changes): SiteLock
    {
        $lease = getenv('LEPORELLO_LOCK_LEASE');
        if ($lease !== false && !ctype_digit($lease)) {
            throw new UsageError("LEPORELLO_LOCK_LEASE must be a whole number of seconds, not $lease.");
        }

        return match (getenv('LEPORELLO_LOCK') ?: 'flock') {
            'flock' => SiteLock::flock($changes),
            'mkdir' => SiteLock::mkdir($changes, $lease === false ? SiteLock::DEFAULT_LEASE : (int) $lease),
            default => throw new UsageError('LEPORELLO_LOCK must be flock or mkdir.'),
        };
    }
}
