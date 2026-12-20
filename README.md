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

## Licence

[FSL-1.1-ALv2](LICENSE), the Functional Source License with Apache 2.0 as the future licence. You may use, change and redistribute Leporello for any purpose other than a competing product or service. Each release becomes available under the Apache License 2.0 two years after it is published.
