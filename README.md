# Leporello

Leporello is a flat-file PHP CMS for small-business websites. It keeps the schema in code, serves static HTML from a cache in front of PHP, and treats every edit, from a person, an AI assistant or a schedule, as a change set that can be previewed, published, scheduled and reverted. It runs on plain shared PHP webspace: no Node, no database, and no SSH or cron on the host.

## Status

Pre-alpha. Phase 0 of the [v1 spec](docs/spec.md) is in place: the Composer package `leporello/cms`, its checks and CI. Phase 1 has begun: `leporello build` writes the Schema dump, and `leporello publish <id>` publishes a pending Change set into the Change log. Nothing is released on Packagist. The name may still change before the first release.

- [v1 spec](docs/spec.md): what v1 builds, phase by phase, and every decision behind it.
- [Glossary](docs/GLOSSARY.md): the domain terms the code and docs use.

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
pnpm install
pnpm run build       # the bundle in panel/dist/
pnpm run test        # unit tests
nix build .#checks.$(nix eval --impure --raw --expr builtins.currentSystem).panel-browser   # the panel in Chromium against a fixture Site
```

## Deploying a Site

A client Site is its own repository that requires `leporello/cms`. Its CI deploys every push to `main`, after its checks (`leporello check` among them) passed:

```sh
composer install --no-dev --classmap-authoritative --no-interaction
vendor/bin/leporello deploy sftp://user@host/~/html
```

`leporello deploy` refuses a `vendor/` with dev packages, builds the Site, renders every Page, and uploads over SFTP into `releases/<UTC time>-<commit>.part`, then renames it. It switches by writing a higher pointer file, checks that the Site answers from the new release (`X-Leporello-Release`), points back to the release before if it doesn't, and keeps the newest 3 releases. It never writes `content/`, `media/` or `storage/` on a Site that is already installed. The first deploy into an empty docroot installs the Site: the shim, the repository's Content and media, the first admin and the SMTP password, then runs the doctor check as that admin.

The host needs an SFTP account and nothing else. CI needs PHP, Composer, git and OpenSSH's `sftp`, and hands every credential over as a file, as Calder's `Secret.file` does. Nothing secret goes on the command line, and nothing is printed.

| Variable | Holds |
|---|---|
| `LEPORELLO_SFTP_KNOWN_HOSTS_FILE` | the SFTP server's host key, as a `known_hosts` line; required |
| `LEPORELLO_SFTP_KEY_FILE` | the SFTP private key, or else |
| `LEPORELLO_SFTP_PASSWORD_FILE` | the SFTP password |
| `LEPORELLO_ADMIN_EMAIL` | the first admin's address, for the first deploy |
| `LEPORELLO_ADMIN_PASSWORD_FILE` | the first admin's password, for the first deploy |
| `LEPORELLO_SMTP_PASSWORD_FILE` | the password of the mailbox `site/config.php` names, for the first deploy |

## Licence

[FSL-1.1-ALv2](LICENSE), the Functional Source License with Apache 2.0 as the future licence. You may use, change and redistribute Leporello for any purpose other than a competing product or service. Each release becomes available under the Apache License 2.0 two years after it is published.
