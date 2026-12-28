# Leporello

Leporello is a flat-file PHP CMS for small-business websites. It keeps the schema in code, serves static HTML from a cache in front of PHP, and treats every edit, from a person, an AI assistant or a schedule, as a change set that can be previewed, published, scheduled and reverted. It runs on plain shared PHP webspace: no Node, no database, and no SSH or cron on the host.

## Status

An early release. Every phase of the [v1 spec](docs/spec.md) is built, and the starter Site in `starter/` ran on a real shared host, but no client Site is live yet. Until 1.0.0, a minor release may break what a Site relies on.

- [v1 spec](docs/spec.md): what v1 builds, phase by phase, and every decision behind it.
- [Glossary](docs/GLOSSARY.md): the domain terms the code and docs use.

## Starting a Site

You need PHP 8.3 or newer and Composer. Leporello isn't on Packagist yet, so the first command names the repository on GitHub:

```sh
composer create-project leporello/cms leporello --no-dev --repository='{"type":"vcs","url":"https://github.com/HaukeSchnau/leporello"}'
leporello/bin/leporello new my-site
cd my-site
composer install
vendor/bin/leporello serve
```

The last command prints the address of the Site and a link that opens its panel. `new` writes the smallest Site that works: one Template, one Section type and a home Page. The `leporello/` folder has done its job then, and you can delete it.

- **Building the design:** [starter/AGENTS.md](starter/AGENTS.md) is the guide, for people and for agents. Each Site has it as `vendor/leporello/cms/starter/AGENTS.md`. The Site around it, [starter/](starter), has ten Section types to copy from.
- **Moving an existing website here:** start with the same commands, then follow "Moving a website to Leporello" in that guide.

## Development

Leporello needs PHP 8.3 or newer and Composer. [Nix](https://nixos.org) gives you both:

```sh
nix develop          # PHP 8.3 and Composer
composer install
bin/leporello --version
vendor/bin/phpunit
vendor/bin/phpstan analyse
nix flake check      # everything CI runs
nix run .#generate-stemmers   # after a Snowball update: regenerate the stemmers in src/ and js/
```

The panel is React and Effect in `panel/`. Vite builds it into `panel/dist/`, which the Site serves at `/panel/`; a host never runs Node.

```sh
cd panel
bun install
bun run build        # the bundle in panel/dist/
bun run test         # unit tests
nix build .#checks.$(nix eval --impure --raw --expr builtins.currentSystem).panel-browser   # the panel in Chromium against a fixture Site
```

## Deploying a Site

A client Site is its own repository that requires `leporello/cms`. Its CI deploys every push to `main`, after its checks (`leporello check` among them) passed:

```sh
composer install --no-dev --classmap-authoritative --no-interaction
vendor/bin/leporello deploy sftp://user@host/~/html
```

`leporello deploy` refuses a `vendor/` with dev packages, builds the Site, renders every Page, and uploads over SFTP into `releases/<UTC time>-<commit>.part`, then renames it. It switches by writing a higher pointer file, checks that the Site answers from the new release (`X-Leporello-Release`), points back to the release before if it doesn't, and keeps the newest 3 releases. Before it switches, the new release checks on the host whether it can take over (preflight), and when it ships a content format step, it takes a snapshot of the Content first. On a Site that is already installed, a deploy leaves `media/`, accounts and submissions alone. It writes `content/` only through such a step, and in `storage/` only the deploy secret, the snapshot, and the first admin or SMTP password when the Site has none. The first deploy into an empty docroot installs the Site: the shim, the repository's Content and media, the first admin and the SMTP password, then runs the doctor check as that admin.

The host needs an SFTP account and nothing else. CI needs PHP, Composer, git and OpenSSH's `sftp`, and hands every credential over as a file, as Calder's `Secret.file` does. Nothing secret goes on the command line, and nothing is printed.

| Variable | Holds |
|---|---|
| `LEPORELLO_SFTP_KNOWN_HOSTS_FILE` | the SFTP server's host key, as a `known_hosts` line; required |
| `LEPORELLO_SFTP_KEY_FILE` | the SFTP private key, or else |
| `LEPORELLO_SFTP_PASSWORD_FILE` | the SFTP password |
| `LEPORELLO_DEPLOY_SECRET_FILE` | a random secret of at least 32 characters, the same for every deploy of the Site; it signs the preflight, snapshot and migration requests; required |
| `LEPORELLO_ADMIN_EMAIL` | the first admin's address, for the first deploy |
| `LEPORELLO_ADMIN_PASSWORD_FILE` | the first admin's password, for the first deploy |
| `LEPORELLO_SMTP_PASSWORD_FILE` | the password of the mailbox `site/config.php` names, for the first deploy |

### A server without SFTP

Some servers let nobody in over SFTP, only through a web console such as Webmin's. There a Deploy is one file and one command:

```sh
composer install --no-dev --classmap-authoritative --no-interaction
LEPORELLO_ADMIN_EMAIL=anna@example.org vendor/bin/leporello deploy --archive site.tar.gz /var/www/site --first
```

Upload `site.tar.gz` to the server and run the printed `command` in the folder it is in, as root or as the user the docroot belongs to. It installs the Site as a Deploy over SFTP does and prints a link, by which the first admin chooses their password. The docroot must exist and belong to the user PHP runs as, such as `www-data`. For every later Deploy, leave out `--first` and the address: the archive then holds the code alone, a few megabytes. Running a command twice does no harm, and the printed `rollback` goes back to the release before.

## Backing up a Site

A nightly job on another machine runs `leporello backup` in a checkout of the Site. It brings home over HTTPS whatever is new, accounts and form submissions included, and keeps it in a [restic](https://restic.net) repository. Set it up once:

```sh
vendor/bin/leporello backup:key ~/site-backup-key      # keep this file in your password manager, not on the job's machine
php releases/<id>/vendor/bin/leporello backup-token:create nightly <public key>     # on the server, in the docroot, as its owner
```

| Variable | Holds |
|---|---|
| `LEPORELLO_BACKUP_TOKEN_FILE` | the token the second command printed |
| `RESTIC_REPOSITORY_FILE`, `RESTIC_PASSWORD_FILE` | the restic repository and its password |
| `LEPORELLO_BACKUP_KEY_FILE` | the private key, for `leporello restore` alone |

Keep `storage/backup/` in that checkout from night to night, or everything travels again. The job exits with 1 when something is wrong, and the panel warns when no backup came for 3 days. Accounts and submissions open only with the private key, so try a restore before you need one. The spec's "Backups" describes it step by step.

## Versions and support

Leporello follows strict [SemVer](https://semver.org):

- **Patch releases** only fix bugs.
- **Minor releases** add features. They may ship content migrations, but only automatic and reversible ones.
- **Major releases** are the only ones that raise the PHP floor or ship a migration that can't be reversed.
- **Deprecations** are announced in a minor release, with a notice in the panel and in `leporello check`, and removed in the next major.

The newest minor release of the current major gets every fix. The previous major gets security fixes for 12 months after the next major ships.

A release is a commit to `main` that raises `Cli::VERSION` in `src/Cli.php`. Once every check passed, CI builds the panel and pushes the tag `v<version>`, whose commit adds `panel/dist/` and `release.json` to the source commit. `release.json` names the source commit and holds the SHA-256 of the lockfiles and of each bundle file. Only the tag holds that commit, so `main` never holds the bundle. The forge mirrors the tag to GitHub, where Composer finds it. The package Composer installs leaves out the sources, tests and build config (`.gitattributes`).

## Licence

[FSL-1.1-ALv2](LICENSE), the Functional Source License with Apache 2.0 as the future licence. You may use, change and redistribute Leporello for any purpose other than a competing product or service. Each release becomes available under the Apache License 2.0 two years after it is published.
