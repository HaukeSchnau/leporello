<?php

declare(strict_types=1);

namespace Leporello;

use Leporello\Changes\Publish;
use Leporello\Changes\SiteLock;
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
          publish <id>   Publish the pending Change set <id>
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
                $arguments === ['build'] => self::build($site),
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
    private static function build(string $site): array
    {
        $dump = Json::encode(self::schema($site)->toDump());
        if (!is_dir("$site/build") && !mkdir("$site/build") && !is_dir("$site/build")) {
            throw new \RuntimeException('Could not create build/.');
        }
        file_put_contents("$site/build/schema.json", $dump);

        return [0, ['schema' => 'build/schema.json']];
    }

    /** @return array{int, array<string, mixed>} */
    private static function publish(string $site, string $id): array
    {
        $answer = (new Publish("$site/content", self::schema($site)->sourceLanguage(), self::lock("$site/content/.changes")))($id);

        return [in_array($answer['result'], ['live', 'already'], true) ? 0 : 1, $answer];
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
