<?php

declare(strict_types=1);

namespace Leporello;

use Leporello\Changes\Adopt;
use Leporello\Changes\Drift;
use Leporello\Changes\Publish;
use Leporello\Content\Ids;
use Leporello\Render\ClockReads;
use Leporello\Render\HtmlCache;
use Leporello\Schema\SchemaError;

/** The `leporello` command. It works on the Site in the current directory, a Site's repository or a webspace, and prints JSON. */
final class Cli
{
    public const string VERSION = '0.0.0';

    private const string USAGE = <<<'TXT'
        Usage: leporello <command>

          build          write the Schema dump to build/schema.json
          check          report problems in the Site, such as hand edits the log does not know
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
                $arguments === ['build'] => self::build($site),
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
    private static function build(SiteFiles $site): array
    {
        $dump = Json::encode($site->schema()->toDump());
        $build = "$site->code/build";
        if (!is_dir($build) && !mkdir($build) && !is_dir($build)) {
            throw new \RuntimeException('Could not create build/.');
        }
        file_put_contents("$build/schema.json", $dump);

        return [0, ['schema' => 'build/schema.json']];
    }

    /**
     * Each kind of problem under its own key. The command fails when any list is non-empty.
     *
     * @return array{int, array<string, list<mixed>>}
     */
    private static function check(SiteFiles $site): array
    {
        $problems = [
            'drift' => (new Drift($site->content, $site->schema()->sourceLanguage()))->find(),
            'clockReads' => ClockReads::in($site->code),
        ];

        return [array_filter($problems) === [] ? 0 : 1, $problems];
    }

    /** @return array{int, array<string, mixed>} */
    private static function adopt(SiteFiles $site): array
    {
        return [0, (new Adopt($site->content, $site->schema()->sourceLanguage()))()];
    }

    /** @return array{int, array<string, mixed>} */
    private static function publish(SiteFiles $site, string $id): array
    {
        $answer = (new Publish($site->content, $site->schema()->sourceLanguage(), HtmlCache::of($site)))($id);

        return [in_array($answer['result'], ['live', 'already'], true) ? 0 : 1, $answer];
    }
}
