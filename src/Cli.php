<?php

declare(strict_types=1);

namespace Leporello;

use Leporello\Backup\BackupKey;
use Leporello\Backup\NightlyBackup;
use Leporello\Backup\Pull;
use Leporello\Backup\Restic;
use Leporello\Backup\Restore;
use Leporello\Changes\Adopt;
use Leporello\Changes\Drift;
use Leporello\Changes\DueRun;
use Leporello\Changes\FieldChange;
use Leporello\Changes\Migrate;
use Leporello\Changes\Migration;
use Leporello\Changes\Migrations;
use Leporello\Changes\Prune;
use Leporello\Changes\Publish;
use Leporello\Changes\Redact;
use Leporello\Changes\Schedule;
use Leporello\Content\Ids;
use Leporello\Content\Unreadable;
use Leporello\Deploy\Archive;
use Leporello\Deploy\Deploy;
use Leporello\Deploy\DeployError;
use Leporello\Deploy\LocalDocroot;
use Leporello\Deploy\Preflight;
use Leporello\Deploy\Sftp;
use Leporello\Design\Design;
use Leporello\Mail\MailError;
use Leporello\Mail\Mailer;
use Leporello\Mcp\Markdown;
use Leporello\Media\Import;
use Leporello\Media\Library;
use Leporello\Media\MediaFile;
use Leporello\Media\PdfText;
use Leporello\Media\Resize;
use Leporello\Media\Upload;
use Leporello\Media\Uses;
use Leporello\Render\ClockReads;
use Leporello\Render\TemplateAnalysis;
use Leporello\Render\TemplateClasses;
use Leporello\Render\UrlState;
use Leporello\Schema\SchemaError;
use Leporello\Schema\Site;
use Leporello\Search\Query;
use Leporello\Search\SearchClient;
use Leporello\Search\SearchIndex;
use Leporello\Users\AccountError;
use Leporello\Users\Accounts;
use Leporello\Users\NotYours;
use Leporello\Users\SnapshotTokens;

/**
 * The `leporello` command. It works on the Site in the current directory, a Site's repository or a webspace, and prints JSON.
 *
 * @phpstan-import-type Version from Upload
 */
final class Cli
{
    public const string VERSION = '0.1.0';

    /** Who a media command's Change set is by. The panel's upload names the person. */
    private const string AUTHOR = 'system:cli';

    private const string USAGE = <<<'TXT'
        Usage: leporello <command>

          build          write the Schema dump, the typed template classes, the PHPStan config and the
                         Site's CSS to build/, after checking the design
          check          build, then report every problem in the Site and render every Page
          serve [<port>]
                         show the Site in this repository at http://localhost:8000 or <port>, with a
                         link that opens the panel; builds again when site/ or assets/ changes
          schema:diff    what changing the Schema since the last build does to Content; writes nothing
          publish <id>   Publish the pending Change set <id>
          due            Publish every scheduled Change set whose time has come
          export         write the Site for static hosts to public/, with the next wake-up in its manifest
          search [--lang <lang>] [--prefix] <words>
                         search the index the last Publish wrote, as the browser does; --prefix reads
                         the last word as half typed
          new <folder>   start a Site in <folder>: the smallest one that builds, passes check and opens in
                         the panel
          adopt [--all]  record hand edits to page.json as a Change set by sync; --all also records every
                         Page and media file the Change log doesn't know, as after an import from another CMS
          translations:stamp
                         give each Translation an import wrote as {value} alone its source, the hash of
                         the text beside it; names each one that translates nothing and exits with 1 then
          migrate [<format>]
                         bring Content to the format this release needs, or up or down to <format>
          prune <seq>    delete the Change log's oldest whole buckets up to <seq>, never the newest,
                         and the media bytes that only they name
          redact <id> <field> <reason>
                         erase every old value of a Page's or media file's Field from the Change log,
                         or with $file a media file's old bytes, with every copy on the webspace, and
                         record that it ran; deletes the snapshots a rollback may need, and names the
                         copies out of its reach, such as the backups
          media:import <path>...
                         add files, and every file in a folder, to the media library in one
                         Change set; names each file it refuses and exits with 1 then
          media:replace <md_id> <file>
                         make a file the media file's new version; the old bytes stay
          media:delete <md_id>
                         take a file out of the media library, once nothing uses it
          media:resize   give every image in the library the widths this release writes, and delete the
                         ones it no longer needs; the masters stay
          media:uses [--rebuild]
                         where each media file is used, read again from every Page with --rebuild
          richtext:from-markdown <file>
                         the rich text document a Markdown file holds, as get_page writes it
          snapshot-token:create <name>
                         mint a token for the snapshot endpoint, shown once
          snapshot-token:list
                         every snapshot token, with when it was last used
          snapshot-token:revoke <sn_id>
                         revoke a snapshot token for good
          deploy <sftp-url>
                         build, render every Page, upload the release to the webspace at
                         sftp://user@host/path and switch to it; reads the credentials from the files
                         LEPORELLO_SFTP_KEY_FILE or LEPORELLO_SFTP_PASSWORD_FILE and
                         LEPORELLO_SFTP_KNOWN_HOSTS_FILE name, the deploy secret from
                         LEPORELLO_DEPLOY_SECRET_FILE, and on the first Deploy
                         LEPORELLO_ADMIN_EMAIL and LEPORELLO_ADMIN_PASSWORD_FILE
          deploy --archive <file> <docroot> [--first]
                         the same for a server without SFTP: write the release to <file>, a .tar.gz to
                         upload there, and print the command to run there as root or as the owner of
                         <docroot>; --first also takes the repository's Content and media for an empty
                         <docroot>, and makes LEPORELLO_ADMIN_EMAIL the first admin
          deploy         on a webspace, as that command runs it
          rollback <sftp-url> [--to <release>]
                         point the webspace at sftp://user@host/path back at the last release before
                         the live one that was live and passed its health check, or at <release>; when
                         that release reads an older content format, the live release first migrates
                         the Content down, or restores the snapshot taken before a step that cannot be
                         reversed; reads the credentials as deploy does
          rollback [--to <release>]
                         the same on the webspace, for a server without SFTP
          preflight      on a webspace, as php releases/<ID>/vendor/bin/leporello preflight: check
                         that release <ID> can take over, as a Deploy does before its switch
          pull <url>     replace this repository's Content and media records with the Site's at <url>;
                         reads LEPORELLO_SNAPSHOT_TOKEN
          backup:key <file>
                         make the key pair of a backup: the private key goes to <file>, to be kept where
                         neither the server nor the nightly job is, and the public key is printed
          backup-token:create <name> <public key>
                         on a webspace, mint the token for a backup over HTTPS, shown once; accounts and
                         submissions are sealed so that only the private key opens them
          backup-token:list
                         every backup token, with when it was last used
          backup-token:revoke <bk_id>
                         revoke a backup token for good
          backup         the nightly backup: fetch what is new on the Site over HTTPS, with accounts and
                         submissions, store everything as one restic snapshot, then keep 30 daily and
                         12 monthly ones; fails after that when a media file is damaged on the webspace,
                         and names it; reads the backup token from the file LEPORELLO_BACKUP_TOKEN_FILE
                         names, and the backup repository from RESTIC_REPOSITORY_FILE and
                         RESTIC_PASSWORD_FILE; keep storage/backup/ here from night to night
          backup <sftp-url>
                         the same without accounts and submissions, with all of media/ copied each night
                         from sftp://user@host/path; reads the snapshot token from the file
                         LEPORELLO_SNAPSHOT_TOKEN_FILE names, and the SFTP credentials as deploy does
          restore [<snapshot>]
                         bring the latest restic snapshot of the Site, or <snapshot>, back into this
                         repository, run recovery, then check; reads the backup repository as
                         backup does; with the private key in the file LEPORELLO_BACKUP_KEY_FILE names,
                         also writes accounts and submissions to an archive for the webspace
          setup:secret   mint the one-time secret that creates the first admin
          user:create --admin <email>
                         create the first admin; reads LEPORELLO_SETUP_SECRET and LEPORELLO_PASSWORD
          user:create --editor|--areas <email>
                         invite someone who may change the whole Site, or only the Pages of its Areas, such
                         as its news; prints a link that sets their password, once and for 3 days
          smtp:password  store the password of the mailbox the config names; reads LEPORELLO_SMTP_PASSWORD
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
                ($arguments[0] ?? null) === 'serve' && count($arguments) <= 2 && ctype_digit($arguments[1] ?? '8000') => self::serve($site, (int) ($arguments[1] ?? 8000), $stdout),
                $arguments === ['schema:diff'] => self::schemaDiff($site),
                count($arguments) === 2 && $arguments[0] === 'new' => [0, NewSite::in($arguments[1])],
                in_array($arguments, [['adopt'], ['adopt', '--all']], true) => self::adopt($site, isset($arguments[1])),
                $arguments === ['translations:stamp'] => self::stampTranslations($site),
                $arguments === ['due'] => self::due($site),
                $arguments === ['export'] => self::export($site),
                ($arguments[0] ?? null) === 'search' => self::search($site, array_slice($arguments, 1)),
                $arguments === ['migrate'] => self::migrate($site, null),
                count($arguments) === 2 && $arguments[0] === 'migrate' && ctype_digit($arguments[1]) => self::migrate($site, (int) $arguments[1]),
                $arguments === ['smtp:password'] => self::storeSmtpPassword($site),
                count($arguments) === 4 && $arguments[0] === 'redact' => self::redact($site, ...array_slice($arguments, 1)),
                count($arguments) === 2 && $arguments[0] === 'prune' && ctype_digit($arguments[1]) => [0, (new Prune($site, Publish::of($site, $site->schema())))((int) $arguments[1])],
                count($arguments) === 2 && $arguments[0] === 'snapshot-token:create' => self::createSnapshotToken($site, $arguments[1]),
                $arguments === ['snapshot-token:list'] => [0, ['tokens' => SnapshotTokens::of($site)->list()]],
                count($arguments) === 2 && $arguments[0] === 'snapshot-token:revoke' => self::revokeToken(SnapshotTokens::of($site), Ids::isSnapshotToken($arguments[1]), 'snapshot token', $arguments[1]),
                $arguments === ['deploy'] => self::onServer('deploy', static fn (Deploy $deploy, string $id): array => $deploy($id)),
                in_array(count($arguments), [4, 5], true) && array_slice($arguments, 0, 2) === ['deploy', '--archive'] && ($arguments[4] ?? '--first') === '--first' => self::archive($site, $arguments[2], $arguments[3], isset($arguments[4])),
                count($arguments) === 2 && $arguments[0] === 'deploy' => self::deploy($site, $arguments[1]),
                $arguments === ['rollback'] => self::onServer('rollback', static fn (Deploy $deploy): array => $deploy->rollback()),
                count($arguments) === 3 && array_slice($arguments, 0, 2) === ['rollback', '--to'] => self::onServer('rollback', static fn (Deploy $deploy): array => $deploy->rollback($arguments[2])),
                count($arguments) === 2 && $arguments[0] === 'rollback' => self::rollback($site, $arguments[1], null),
                count($arguments) === 4 && $arguments[0] === 'rollback' && $arguments[2] === '--to' => self::rollback($site, $arguments[1], $arguments[3]),
                $arguments === ['preflight'] => self::preflight($site),
                count($arguments) === 2 && $arguments[0] === 'backup:key' => [0, self::makeBackupKey($arguments[1])],
                count($arguments) === 3 && $arguments[0] === 'backup-token:create' => self::createBackupToken($site, $arguments[1], $arguments[2]),
                $arguments === ['backup-token:list'] => [0, ['tokens' => SnapshotTokens::forBackups($site)->list()]],
                count($arguments) === 2 && $arguments[0] === 'backup-token:revoke' => self::revokeToken(SnapshotTokens::forBackups($site), Ids::isBackupToken($arguments[1]), 'backup token', $arguments[1]),
                $arguments === ['backup'] => self::backup($site, null),
                count($arguments) === 2 && $arguments[0] === 'backup' => self::backup($site, $arguments[1]),
                in_array(count($arguments), [1, 2], true) && $arguments[0] === 'restore' => self::restore($site, $arguments[1] ?? 'latest'),
                count($arguments) === 2 && $arguments[0] === 'pull' => [0, (Pull::of($site, $arguments[1], (string) getenv('LEPORELLO_SNAPSHOT_TOKEN')))()],
                $arguments === ['setup:secret'] => [0, ['setupSecret' => Accounts::of($site)->mintSetupSecret()]],
                count($arguments) === 3 && array_slice($arguments, 0, 2) === ['user:create', '--admin'] => self::createFirstAdmin($site, $arguments[2]),
                count($arguments) === 3 && array_slice($arguments, 0, 2) === ['user:create', '--editor'] => self::invite($site, $arguments[2], 'editor'),
                count($arguments) === 3 && array_slice($arguments, 0, 2) === ['user:create', '--areas'] => self::invite($site, $arguments[2], 'areas'),
                count($arguments) === 2 && $arguments[0] === 'publish' && Ids::isChangeSet($arguments[1]) => self::publish($site, $arguments[1]),
                count($arguments) === 2 && $arguments[0] === 'publish' => throw new UsageError("{$arguments[1]} is not a Change set ID."),
                count($arguments) >= 2 && $arguments[0] === 'media:import' => self::importMedia($site, array_slice($arguments, 1)),
                count($arguments) === 3 && $arguments[0] === 'media:replace' => self::replaceMedia($site, self::mediaId($arguments[1]), $arguments[2]),
                count($arguments) === 2 && $arguments[0] === 'media:delete' => self::deleteMedia($site, self::mediaId($arguments[1])),
                $arguments === ['media:resize'] => self::resizeMedia($site),
                count($arguments) === 2 && $arguments[0] === 'richtext:from-markdown' => self::fromMarkdown($arguments[1]),
                in_array($arguments, [['media:uses'], ['media:uses', '--rebuild']], true) => self::mediaUses($site, $arguments === ['media:uses', '--rebuild']),
                default => throw new UsageError(),
            };
        } catch (UsageError $e) {
            fwrite($stderr, ($e->getMessage() === '' ? '' : $e->getMessage() . "\n") . self::USAGE);

            return 2;
        } catch (ContentError | Unreadable | SchemaError | ConfigError | AccountError | NotYours | MailError | DeployError | \JsonException $e) {
            fwrite($stdout, Json::encode(['error' => $e->getMessage()] + ($e instanceof DeployError ? $e->details : [])));

            return 1;
        }

        fwrite($stdout, $output === null ? 'leporello ' . self::VERSION . "\n" : Json::encode($output));

        return $exitCode;
    }

    /**
     * Writes the dump, everything built from it and the Site's CSS, or nothing when the Schema or
     * the design has problems.
     *
     * @return array{int, array<string, mixed>}
     */
    private static function build(SiteFiles $site): array
    {
        $schema = $site->schema();
        $problems = $schema->problems();
        if ($problems !== []) {
            $count = count($problems) === 1 ? '1 problem. leporello check lists it.' : count($problems) . ' problems. leporello check lists them.';

            return [1, ['error' => "The Schema has $count", 'problems' => $problems]];
        }
        [$files, $design] = self::built($site, $schema);
        if ($design->problems !== []) {
            $count = count($design->problems) === 1 ? '1 problem' : count($design->problems) . ' problems';

            return [1, ['error' => "The design has $count.", 'problems' => $design->problems]];
        }
        self::write($site, $files + $design->files, $design->copies);

        return [0, [
            'schema' => 'build/schema.json',
            'classes' => 'build/classes.php',
            'phpstan' => 'build/phpstan.neon',
            'assets' => 'build/assets.php',
            'tokens' => 'build/tokens.css',
            'css' => "build/$design->bundle",
            'stylesheet' => 'build/stylesheet.html',
            'search' => 'build/search.html',
        ]];
    }

    /**
     * @param resource $stdout
     * @return array{int, array<string, mixed>} what the build says when it fails; the server never returns
     */
    private static function serve(SiteFiles $site, int $port, $stdout): array
    {
        if ($site->webspace !== null) {
            throw new UsageError('serve runs in a Site\'s repository. A webspace has a web server.');
        }
        [$exitCode, $output] = self::build($site);

        if ($exitCode === 0) {
            Serve::run($site->code, $port, $stdout);
        }

        return [$exitCode, $output];
    }

    /**
     * What `build` writes from a Schema without problems: the files the templates need, the search
     * client, and the design.
     *
     * @return array{array<string, string>, Design}
     */
    private static function built(SiteFiles $site, Site $schema): array
    {
        $dump = Json::encode($schema->toDump());
        $decoded = (array) json_decode($dump, true);
        $design = Design::of($site->code, $schema, $decoded);

        return [
            [
                'schema.json' => $dump,
                'classes.php' => TemplateClasses::php($decoded),
                'phpstan.neon' => TemplateAnalysis::CONFIG,
                'assets.php' => $design->names,
            ] + SearchClient::files(),
            $design,
        ];
    }

    /**
     * Writes each file under `build/`, and removes what an earlier build left in `build/assets/`,
     * so it holds exactly the files the bundle names.
     *
     * @param array<string, string> $files bytes by path under `build/`
     * @param array<string, string> $copies the path of a file to copy, by path under `build/`
     */
    private static function write(SiteFiles $site, array $files, array $copies): void
    {
        $build = "$site->code/build";
        foreach ([$build, "$build/assets"] as $folder) {
            if (!is_dir($folder) && !mkdir($folder) && !is_dir($folder)) {
                throw new \RuntimeException("Could not create $folder/.");
            }
        }
        foreach ($files as $path => $bytes) {
            file_put_contents("$build/$path", $bytes);
        }
        foreach ($copies as $path => $from) {
            if (!copy($from, "$build/$path")) {
                throw new \RuntimeException("Could not copy $from to build/$path.");
            }
        }
        foreach (array_diff(scandir("$build/assets") ?: [], ['.', '..']) as $old) {
            if (!isset($files["assets/$old"]) && !isset($copies["assets/$old"])) {
                unlink("$build/assets/$old");
            }
        }
    }

    /**
     * Builds the dump, then lists each kind of problem under its own key, and the Stale translations
     * last. The command fails when any list of problems is non-empty, and a kind that could not be
     * checked is left out: every other check needs a config and a Schema without problems.
     *
     * @return array{int, array<string, list<mixed>>}
     */
    private static function check(SiteFiles $site): array
    {
        $schema = $site->schema();
        $problems = ['config' => $site->configProblems(), 'schema' => $schema->problems()];
        if ($problems['config'] !== [] || $problems['schema'] !== []) {
            return [1, $problems];
        }
        try {
            UrlState::of($site->content, $schema);
        } catch (Unreadable $e) {
            // Every other check needs all Pages.
            return [1, $problems + ['content' => [['file' => 'content' . substr($e->path, strlen($site->content)), 'message' => 'cannot be read']]]];
        }
        // The templates' classes even when the design has problems, which only `build` reports.
        [$files, $design] = self::built($site, $schema);
        $design->problems === [] ? self::write($site, $files + $design->files, $design->copies) : self::write($site, $files, []);
        [$content, $stale] = (new Check($site->content, $schema, Library::of($site)))();
        [$media, $mediaStale] = Library::of($site)->check($schema);
        $problems += [
            'phpstan' => TestHooks::skipsPhpstan() ? [] : TemplateAnalysis::run($site->code),
            'content' => [...$content, ...Check::samples($site, $schema), ...$media],
        ];
        $stale = [...$stale, ...$mediaStale];
        try {
            $problems['drift'] = (new Drift($site->content, $schema->sourceLanguage()))->find();
        } catch (ContentError $e) {
            // Drift reads every page.json strictly. A Page the content list already names as broken
            // must not hide that list behind a bare error.
            if ($problems['content'] === []) {
                throw $e;
            }
        }
        $problems['render'] = Check::render($site);
        $problems['clockReads'] = ClockReads::in($site->code);
        $problems['pending'] = array_map(
            static fn (array $problem): array => ['file' => "content/.changes/pending/{$problem['file']}"] + $problem,
            (new Schedule("$site->content/.changes/pending", $schema->sourceLanguage()))->problems(),
        );
        // Publish makes the folders it works in, which a check must not.
        foreach (is_dir("$site->content/.changes/pending") ? Publish::of($site, $schema)->overdue() : [] as $set) {
            $problems['pending'][] = ['file' => "content/.changes/{$set['file']}", 'code' => 'overdue', 'message' => $set['message']];
        }
        if (is_file("$site->code/site/redirects.php")) {
            $problems['redirects'] = Check::oldAddresses($site);
        }
        $exitCode = array_filter($problems) === [] ? 0 : 1;

        // A Stale translation is work to do, not a problem, so it leaves the exit code alone.
        return [$exitCode, $problems + ['stale' => $stale]];
    }

    /**
     * Compares the Schema with the dump of the last build, which is the Schema Content was written
     * against, and reads Content without writing anything, the build included.
     *
     * @return array{int, array<string, mixed>}
     */
    private static function schemaDiff(SiteFiles $site): array
    {
        $schema = $site->schema();
        $problems = $schema->problems();
        if ($problems !== []) {
            return [1, ['schema' => $problems]];
        }
        $built = @file_get_contents("$site->code/build/schema.json");
        if ($built === false) {
            throw new SchemaError('build/schema.json is missing. schema:diff compares the Schema with the one of the last leporello build: build before you change the Schema.');
        }
        $old = json_decode($built, true, flags: JSON_THROW_ON_ERROR);
        $new = json_decode(Json::encode($schema->toDump()), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($old) || !is_array($new)) {
            throw new SchemaError('build/schema.json is not a Schema dump. Build it again from the Schema Content was written against.');
        }

        return [0, SchemaDiff::of($old, $new, $site->content, dirname($site->content) . '/media') + ['pending' => self::lostInPending($site, $schema)]];
    }

    /**
     * The drafts, Proposals and scheduled sets that hold something the changed Schema has no Field for. Their
     * authors are told once it is live: a draft goes on without it, and the others wait for a person.
     *
     * @return list<array{file: string, status: string, page: string, field: string, lang?: string}>
     */
    private static function lostInPending(SiteFiles $site, Site $schema): array
    {
        $lost = [];
        $publish = Publish::reading($site, $schema);
        foreach (Migration::sets("$site->content/.changes/pending") as $set) {
            foreach ($set->status === 'rejected' ? [] : $publish->lost($set->changes) as $at) {
                unset($at['name']);
                $lost[] = ['file' => "content/.changes/pending/$set->id.json", 'status' => $set->status] + $at;
            }
        }

        return $lost;
    }

    /** @return array{int, array<string, mixed>} */
    private static function adopt(SiteFiles $site, bool $all): array
    {
        $schema = $site->schema();

        return [0, (new Adopt($site->content, $schema->sourceLanguage(), Publish::of($site, $schema)))($all)];
    }

    /** @return array{int, array<string, mixed>} */
    private static function stampTranslations(SiteFiles $site): array
    {
        $answer = Publish::of($site, $site->schema())->stampTranslations();

        return [$answer['left'] === [] ? 0 : 1, ['stamped' => (object) $answer['stamped'], 'left' => $answer['left']]];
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

    /**
     * @param 'editor'|'areas' $role
     * @return array{int, array<string, mixed>}
     */
    private static function invite(SiteFiles $site, string $email, string $role): array
    {
        if ($role === 'areas' && $site->schema()->areas() === []) {
            throw new AccountError('The Site has no Areas. Give a Template area() in site/schema.php, or invite an editor.');
        }
        // A console keeps what it printed where others may read it, so the link doesn't last as long as one from the panel.
        [$entry, $link] = Accounts::of($site)->invite($email, $role, seconds: Accounts::CONSOLE_SECONDS);

        return [0, ['account' => $entry->toJson(), 'link' => $site->config()->origin() . "/panel/#/willkommen/$link->token"]];
    }

    /**
     * From the environment, like the admin's password, and kept in `storage/`, never in the Site's repository.
     *
     * @return array{int, array<string, mixed>}
     */
    private static function storeSmtpPassword(SiteFiles $site): array
    {
        $password = getenv('LEPORELLO_SMTP_PASSWORD');
        if ($password === false || $password === '') {
            throw new MailError('Set LEPORELLO_SMTP_PASSWORD to the mailbox\'s password.');
        }

        return [0, ['stored' => Mailer::storePassword($site, $password)]];
    }

    /**
     * Whoever runs the CLI on a Site's files is its agency, so the CLI mints snapshot tokens without an account.
     *
     * @return array{int, array<string, mixed>}
     */
    private static function createSnapshotToken(SiteFiles $site, string $name): array
    {
        [$secret, $token] = SnapshotTokens::of($site)->create(self::tokenName($name));

        return [0, ['token' => $token->toJson(null), 'secret' => $secret]];
    }

    /**
     * The private key goes to a file, never to the output, which a console or a CI log keeps.
     *
     * @return array{privateKey: string, publicKey: string}
     */
    private static function makeBackupKey(string $file): array
    {
        [$private, $public] = BackupKey::pair();
        $handle = @fopen($file, 'x');
        if ($handle === false || !chmod($file, 0600) || fwrite($handle, "$private\n") === false || !fclose($handle)) {
            throw new ContentError("Could not create $file. A key that is there already is never replaced, since older backups need it.");
        }

        return ['privateKey' => $file, 'publicKey' => $public];
    }

    /** @return array{int, array<string, mixed>} */
    private static function createBackupToken(SiteFiles $site, string $name, string $publicKey): array
    {
        BackupKey::requirePublic($publicKey);
        [$secret, $token] = SnapshotTokens::forBackups($site)->create(self::tokenName($name), $publicKey);

        return [0, ['token' => $token->toJson(null), 'secret' => $secret]];
    }

    private static function tokenName(string $name): string
    {
        return trim($name) === '' || mb_strlen($name) > 80 ? throw new UsageError('A token needs a name of up to 80 characters.') : trim($name);
    }

    /** @return array{int, array<string, mixed>} */
    private static function revokeToken(SnapshotTokens $tokens, bool $isId, string $kind, string $id): array
    {
        if (!$isId) {
            throw new UsageError("$id is not a $kind ID.");
        }
        $token = $tokens->revoke($id);

        return $token === null ? [1, ['error' => "No $kind has the ID $id."]] : [0, ['token' => $token]];
    }

    /** @return array{int, array<string, mixed>} */
    private static function fromMarkdown(string $file): array
    {
        $markdown = is_file($file) ? file_get_contents($file) : false;
        if ($markdown === false) {
            throw new UsageError("Could not read $file.");
        }

        return [0, ['doc' => Markdown::toDocument($markdown)]];
    }

    /**
     * Builds the release from the repository as CI checked it out and installed it, renders every
     * Page, and deploys it over SFTP. Nothing reaches the webspace unless the build and the render pass.
     *
     * @return array{int, array<string, mixed>}
     */
    private static function deploy(SiteFiles $site, string $url): array
    {
        return self::release($site, static fn (string $id, string $scratch): array => (new Deploy($site, Sftp::open($url, $scratch), dirname(__DIR__), $scratch))($id));
    }

    /** @return array{int, array<string, mixed>} */
    private static function archive(SiteFiles $site, string $file, string $docroot, bool $first): array
    {
        $admin = $first ? (string) getenv('LEPORELLO_ADMIN_EMAIL') : null;
        if ($admin === '') {
            throw new DeployError('A first Deploy makes the first admin. Set LEPORELLO_ADMIN_EMAIL to their address.');
        }

        return self::release($site, static fn (string $id, string $scratch): array => Archive::write($site, $id, dirname(__DIR__), $scratch, $file, rtrim($docroot, '/'), $admin));
    }

    /**
     * Builds the release, renders every Page, and hands it over once both pass.
     *
     * @param \Closure(string, string): array<string, mixed> $deliver gets the release's ID and a private folder
     * @return array{int, array<string, mixed>}
     */
    private static function release(SiteFiles $site, \Closure $deliver): array
    {
        if ($site->webspace !== null) {
            throw new DeployError('This deploy runs in the Site\'s repository, not on a webspace.');
        }
        self::requireReleaseVendor($site->code);
        [$exitCode, $built] = self::build($site);
        if ($exitCode !== 0) {
            return [$exitCode, $built];
        }
        $render = Check::render($site);
        if ($render !== []) {
            return [1, ['error' => count($render) === 1 ? 'A Page does not render.' : count($render) . ' Pages do not render.', 'render' => $render]];
        }
        $id = gmdate('Ymd-His') . '-' . self::commit($site->code);

        $scratch = sys_get_temp_dir() . '/leporello-deploy-' . bin2hex(random_bytes(8));
        mkdir($scratch, 0700);
        try {
            return [0, $deliver($id, $scratch)];
        } finally {
            self::removeTree($scratch);
        }
    }

    /**
     * Runs a Deploy or a rollback on the server, in the release this command belongs to.
     *
     * @param \Closure(Deploy, string): array<string, mixed> $run gets the release's ID too
     * @return array{int, array<string, mixed>}
     */
    private static function onServer(string $command, \Closure $run): array
    {
        [$docroot, $release] = [(string) getcwd(), self::ownRelease()];
        if (dirname($release) !== realpath("$docroot/releases")) {
            throw new DeployError("$command without a target runs on the server, from the docroot, as php releases/<ID>/vendor/bin/leporello $command. In the Site's repository, name the target.");
        }
        $owner = fileowner($docroot);
        if (function_exists('posix_geteuid') && ($owner === 0 || posix_geteuid() !== $owner)) {
            throw new DeployError($owner === 0
                ? "The docroot belongs to root, but the web server's PHP must write into it. Give it to that user with everything in it, as chown -R www-data: $docroot does on Ubuntu, then run the command again."
                : 'This runs as the user the docroot belongs to, so that the web server\'s PHP can change what it writes. The command deploy --archive prints does that.');
        }
        $scratch = sys_get_temp_dir() . "/leporello-$command-" . bin2hex(random_bytes(8));
        mkdir($scratch, 0700);
        try {
            return [0, $run(new Deploy(SiteFiles::release($docroot, $release), new LocalDocroot($docroot), dirname(__DIR__), $scratch), basename($release))];
        } finally {
            self::removeTree($scratch);
        }
    }

    /** The release this package sits in, as `<release>/vendor/leporello/cms/`. */
    private static function ownRelease(): string
    {
        return dirname(__DIR__, 4);
    }

    /**
     * Points the webspace back at the last healthy release before the live one, or at $to, from the
     * Site's repository with the credentials of a Deploy.
     *
     * @return array{int, array<string, mixed>}
     */
    private static function rollback(SiteFiles $site, string $url, ?string $to): array
    {
        if ($site->webspace !== null) {
            throw new DeployError('rollback runs in the Site\'s repository, as deploy does, not on a webspace.');
        }
        $scratch = sys_get_temp_dir() . '/leporello-rollback-' . bin2hex(random_bytes(8));
        mkdir($scratch, 0700);
        try {
            return [0, (new Deploy($site, Sftp::open($url, $scratch), dirname(__DIR__), $scratch))->rollback($to)];
        } finally {
            self::removeTree($scratch);
        }
    }

    /** @return array{int, array<string, mixed>} */
    private static function backup(SiteFiles $site, ?string $url): array
    {
        $scratch = sys_get_temp_dir() . '/leporello-backup-' . bin2hex(random_bytes(8));
        mkdir($scratch, 0700);
        try {
            $answer = NightlyBackup::run($site, $url, $scratch);

            return [$answer['damaged'] === [] ? 0 : 1, $answer];
        } finally {
            self::removeTree($scratch);
        }
    }

    /**
     * Restores a restic snapshot into the Site's repository, where a first Deploy uploads it to an
     * empty webspace, then runs recovery and check. Its exit code is check's, or 1 when a media file
     * was damaged in the backup.
     *
     * @return array{int, array<string, mixed>}
     */
    private static function restore(SiteFiles $site, string $snapshot): array
    {
        if ($site->webspace !== null) {
            throw new ContentError('restore runs in the Site\'s repository, as pull does, not on a webspace.');
        }
        $restic = Restic::of($site);
        $keyFile = (string) getenv('LEPORELLO_BACKUP_KEY_FILE');
        $privateKey = $keyFile === '' ? null : trim((string) @file_get_contents($keyFile));
        if ($privateKey === '') {
            throw new ContentError('LEPORELLO_BACKUP_KEY_FILE names a file that cannot be read or is empty.');
        }
        $publish = Publish::of($site, $site->schema());
        $scratch = sys_get_temp_dir() . '/leporello-restore-' . bin2hex(random_bytes(8));
        mkdir($scratch, 0700);
        try {
            $answer = Restore::fromBackup($site, $publish, $restic, $snapshot, $privateKey, $scratch);
        } finally {
            self::removeTree($scratch);
        }
        // Recovery: taking the Site lock finishes a head entry the restored log left half-applied.
        $publish->hold(static fn (): null => null);
        [$exitCode, $check] = self::check($site);

        return [$answer['damaged'] === [] ? $exitCode : 1, $answer + ['check' => $check]];
    }

    /**
     * The preflight of the release this command belongs to, run on the webspace from its docroot as
     * `php releases/<ID>/vendor/bin/leporello preflight`. The command line's PHP may differ from the
     * web's, which is why a Deploy runs the same checks over HTTPS.
     *
     * @return array{int, array<string, mixed>}
     */
    private static function preflight(SiteFiles $site): array
    {
        $release = self::ownRelease();
        if ($site->webspace === null || dirname($release) !== realpath("$site->webspace/releases")) {
            throw new DeployError('preflight runs on the webspace, from its docroot, as php releases/<ID>/vendor/bin/leporello preflight for the release it checks.');
        }
        $report = Preflight::run(SiteFiles::release($site->webspace, $release));

        return [$report['ok'] ? 0 : 1, $report];
    }

    /** Refuses a `vendor/` that is not what `composer install --no-dev --classmap-authoritative` leaves. */
    private static function requireReleaseVendor(string $code): void
    {
        $installed = @include "$code/vendor/composer/installed.php";
        $root = is_array($installed) ? $installed['root'] ?? null : null;
        $versions = is_array($installed) ? $installed['versions'] ?? null : null;
        $real = @file_get_contents("$code/vendor/composer/autoload_real.php");
        if (!is_array($root) || ($root['dev'] ?? true) !== false || !is_array($versions) || !isset($versions['leporello/cms'])
            || !is_string($real) || !str_contains($real, 'setClassMapAuthoritative(true)')) {
            throw new DeployError('A release ships vendor/ as composer install --no-dev --classmap-authoritative leaves it, with leporello/cms in it. Run that first.');
        }
    }

    /** The short commit the repository has checked out, which names the release with the time. */
    private static function commit(string $code): string
    {
        $process = proc_open(['git', 'rev-parse', '--verify', 'HEAD'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $code);
        $commit = is_resource($process) ? trim((string) stream_get_contents($pipes[1])) : '';
        if (!is_resource($process) || proc_close($process) !== 0 || preg_match('/\A[0-9a-f]{40,64}\z/', $commit) !== 1) {
            throw new DeployError('deploy names the release by the commit, so it runs in the Site\'s git repository with a commit checked out.');
        }

        return substr($commit, 0, 7);
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);

            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            self::removeTree("$path/$entry");
        }
        rmdir($path);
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
    private static function redact(SiteFiles $site, string $record, string $field, string $reason): array
    {
        $schema = $site->schema();

        return [0, (new Redact($site, $schema->sourceLanguage(), Publish::of($site, $schema), $record, $field))($reason)];
    }

    /** @return array{int, array<string, mixed>} */
    private static function due(SiteFiles $site): array
    {
        $due = (DueRun::of($site))();
        $failed = array_filter($due['applied'], static fn (array $answer) => !in_array($answer['result'], ['live', 'already'], true));

        return [$failed === [] ? 0 : 1, $due];
    }

    /** @return array{int, array<string, mixed>} */
    private static function export(SiteFiles $site): array
    {
        $answer = (new Export($site))();

        return [isset($answer['error']) ? 1 : 0, $answer];
    }

    /**
     * @param list<string> $arguments the options, then the words
     * @return array{int, array<string, mixed>}
     */
    private static function search(SiteFiles $site, array $arguments): array
    {
        $schema = $site->schema();
        $lang = $schema->sourceLanguage();
        $typing = false;
        while (in_array($arguments[0] ?? null, ['--lang', '--prefix'], true)) {
            $option = array_shift($arguments);
            if ($option === '--prefix') {
                $typing = true;
            } else {
                $lang = array_shift($arguments) ?? throw new UsageError('--lang needs a language.');
            }
        }
        if (!in_array($lang, [$schema->sourceLanguage(), ...$schema->translationLanguages()], true)) {
            throw new UsageError("The Site has no language $lang.");
        }
        if ($arguments === []) {
            throw new UsageError('search needs the words to search for.');
        }
        $query = implode(' ', $arguments);
        $folder = dirname($site->content) . '/' . SearchIndex::FOLDER . "/$lang";

        return [0, ['query' => $query, 'lang' => $lang] + (new Query($folder, $lang))($query, $typing)];
    }

    /**
     * One file answers as the other media commands do, a file the library had before as `known`. Several
     * paths, or a folder, answer with a list of what came of each file.
     *
     * @param list<string> $paths files, and folders that stand for every file in them
     * @return array{int, array<string, mixed>}
     */
    private static function importMedia(SiteFiles $site, array $paths): array
    {
        $isOne = count($paths) === 1 && !is_dir($paths[0]);
        [$files, $refused, $answer] = (new Import($site, self::AUTHOR))->files(array_merge(...array_map(self::filesAt(...), $paths)));
        if ($isOne) {
            foreach ($refused as [, $e]) {
                throw $e;
            }
            [[, $file]] = $files;

            return $answer === null
                ? [0, ['result' => 'known', 'media' => $file->id]]
                : self::withText($site, $file->id, $file->file(), self::published($answer, $file->id));
        }
        if ($answer !== null && $answer['result'] !== 'live') {
            return [1, $answer];
        }
        $answer = [
            ...$answer ?? ['result' => $files === [] ? 'refused' : 'known'],
            'files' => array_map(static fn (array $file): array => ['file' => mb_scrub($file[0], 'UTF-8'), 'media' => $file[1]->id, 'new' => $file[2]], $files),
            'refused' => array_map(static fn (array $file): array => ['file' => mb_scrub($file[0], 'UTF-8'), 'error' => $file[1]->getMessage()], $refused),
        ];

        return self::withTexts($site, $answer, array_filter($files, static fn (array $file): bool => $file[2] && $file[1]->file()['type'] === 'application/pdf'));
    }

    /**
     * Reads the text of each new PDF, the largest last, since one that runs PHP out of memory ends the
     * command. Every PDF in the answer says whether its text was read.
     *
     * @param array{files: list<array{file: string, media: string, new: bool, text?: bool}>, refused: list<mixed>, ...} $answer
     * @param array<int, array{string, MediaFile, bool}> $pdfs by their place in `files`
     * @return array{int, array<string, mixed>}
     */
    private static function withTexts(SiteFiles $site, array $answer, array $pdfs): array
    {
        $exitCode = $answer['refused'] === [] ? 0 : 1;
        uasort($pdfs, static fn (array $a, array $b): int => $a[1]->file()['size'] <=> $b[1]->file()['size']);
        foreach (array_keys($pdfs) as $i) {
            $answer['files'][$i]['text'] = false;
        }
        foreach ($pdfs as $i => [, $file]) {
            $answer['files'][$i]['text'] = PdfText::store(Library::of($site), $file->id, $file->file(), static function () use (&$answer, $exitCode): never {
                fwrite(STDOUT, Json::encode($answer));
                exit($exitCode);
            });
        }
        if ($pdfs !== []) {
            // A Page may use one by now, and its Publish indexed it without the text.
            Publish::of($site, $site->schema())->hold(static fn () => null);
        }

        return [$exitCode, $answer];
    }

    /** @return list<string> the file at $path, or every file in the folder and its subfolders, sorted, without hidden ones */
    private static function filesAt(string $path): array
    {
        if (!is_dir($path)) {
            return [$path];
        }
        $files = [];
        foreach (array_filter(scandir($path) ?: [], static fn (string $entry): bool => $entry[0] !== '.') as $entry) {
            array_push($files, ...self::filesAt(rtrim($path, '/') . "/$entry"));
        }

        return $files;
    }

    /** @return array{int, array<string, mixed>} */
    private static function replaceMedia(SiteFiles $site, string $id, string $file): array
    {
        $library = Library::of($site);
        $current = $library->get($id)?->file() ?? throw new ContentError("No media file has the ID $id.");
        $path = self::upload($site, $file);
        try {
            $upload = Upload::check($path, basename($file));
            // Refused before anything is decoded or stored, as Publish would refuse the change.
            $problem = MediaFile::replacementProblem($current, $upload);
            if ($problem !== null) {
                throw new ContentError(basename($file) . " $problem.");
            }
            $version = $library->add($id, $path, $upload, basename($file));
        } finally {
            @unlink($path);
        }
        if ($current['name'] === $version['name']) {
            throw new ContentError(basename($file) . " is already the current version of $id.");
        }
        $change = new FieldChange($id, '$file', null, (object) $current, (object) $version);

        return self::withText($site, $id, $version, self::published(Publish::of($site, $site->schema())->now([$change], self::AUTHOR), $id));
    }

    /**
     * Reads a PDF's text once its version is live, so a PDF whose text can't be read, even one that
     * runs PHP out of memory, is still in the library and found by its title and caption. The search
     * index then takes the text in. The answer says whether the text was read.
     *
     * @param Version $version
     * @param array{int, array<string, mixed>} $published
     * @return array{int, array<string, mixed>}
     */
    private static function withText(SiteFiles $site, string $id, array $version, array $published): array
    {
        [$exitCode, $answer] = $published;
        if ($exitCode !== 0 || $version['type'] !== 'application/pdf') {
            return $published;
        }
        $text = PdfText::store(Library::of($site), $id, $version, static function () use ($answer): never {
            fwrite(STDOUT, Json::encode($answer + ['text' => false]));
            exit(0);
        });
        if ($text) {
            Publish::of($site, $site->schema())->hold(static fn () => null);
        }

        return [0, $answer + ['text' => $text]];
    }

    /** @return array{int, array<string, mixed>} */
    private static function deleteMedia(SiteFiles $site, string $id): array
    {
        $record = Library::of($site)->get($id)?->decoded() ?? throw new ContentError("No media file has the ID $id.");
        $change = new FieldChange($id, '$media', null, $record, null);

        return self::published(Publish::of($site, $site->schema())->now([$change], self::AUTHOR), $id);
    }

    /** @return array{int, array<string, mixed>} */
    private static function mediaUses(SiteFiles $site, bool $rebuild): array
    {
        $uses = new Uses($site->content, new AtomicFiles("$site->content/.changes/tmp"));
        $index = Publish::of($site, $site->schema())->hold(static fn () => $rebuild ? $uses->rebuild() : $uses->refresh());

        return [0, ['seq' => $index['seq'], 'uses' => (object) $index['uses']]];
    }

    /** @return array{int, array<string, mixed>} */
    private static function resizeMedia(SiteFiles $site): array
    {
        $answer = (new Resize($site))();

        return [$answer['refused'] === [] ? 0 : 1, $answer];
    }

    /**
     * @param array<string, mixed> $answer what Publish answered
     * @return array{int, array<string, mixed>}
     */
    private static function published(array $answer, string $id): array
    {
        return [$answer['result'] === 'live' ? 0 : 1, $answer + ['media' => $id]];
    }

    /** A copy of the file to import, which the library may change and move. Whoever asks for it deletes it. */
    private static function upload(SiteFiles $site, string $file): string
    {
        $from = is_file($file) ? fopen($file, 'r') : false;

        return $from === false ? throw new ContentError(basename($file) . ' cannot be read.') : (string) Library::of($site)->receive($from);
    }

    private static function mediaId(string $id): string
    {
        return Ids::isMedia($id) ? $id : throw new UsageError("$id is not a media ID.");
    }

}
