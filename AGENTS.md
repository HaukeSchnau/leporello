# Agent instructions

Leporello is a flat-file PHP CMS for small-business websites. It is built in phases, and each phase ends in a proof.

## The spec decides

- `docs/spec.md` is the source of every decision: what a phase builds, its proof, file layouts, formats and limits. Read the phase you work on and the sections it names before you write code.
- When the work needs a decision the spec doesn't make, ask Hauke. Write his answer into the spec in the same change as the code that follows it.
- `docs/GLOSSARY.md` is the domain language. Use its terms in code, tests, docs and commit messages (a `ChangeSet` class, not a `Revision`). Each entry's _Avoid_ list names the words to replace.

## Tests drive a seam

A test drives one of three public seams and asserts what a user, an agent or a client observes there. Tests never reach into a PHP class. Two kinds of test may call code directly, because no seam shows their many cases: the stemmers' conformance to Snowball's word lists (`tests/StemmerTest.php`) and the panel's pure functions (`panel/src/*.test.ts`). The spec's "Testing Decisions" lists what each seam covers.

1. **The `leporello` CLI against a fixture Site:** run a command as a process, then assert the files on disk and the output. `tests/CliTest.php` is the pattern. To kill the process at a crash point or fix its clock, set the `LEPORELLO_TEST_*` variables that `src/TestHooks.php` lists. `tests/CrashTest.php` and `tests/LockTest.php` are the patterns.
2. **A real Site over HTTP:** PHP's built-in server for most tests, Apache for anything that depends on `.htaccess`, and nginx for what must work without it. Assert responses, headers and the access log.
3. **The prebuilt panel in a real browser,** at 390 and 1440 px, against a Site from seam 2.

## Checks

- `nix flake check` runs what CI runs. Calder makes each flake check a step (`.calder/ci.ts`). After adding or renaming a check, run `calder gen` to rewrite `.calder/flake.ts`.
- The PHP floor is 8.3. The checks run PHPUnit on 8.3 and on the newest PHP nixpkgs ships. `config.platform.php` in `composer.json` keeps the lock installable on 8.3.
- PHPStan runs at level max. Fix the code rather than baselining or ignoring an error.
- Dev dependencies are pinned to exact versions. A change to `composer.json` or `composer.lock` changes the vendor directory's hash: set `vendorHash` in `flake.nix` to the hash the failed build prints.
- The panel's npm dependencies are pinned the same way, and Bun installs them. A change to `panel/package.json` or `panel/bun.lock` changes `bunDeps.hash` in `nix/panel.nix`: set it to the hash the failed build prints. The hash is the same on every system, and a nixpkgs update that moves Bun changes it too. The MCP clients in `tests/mcp-clients/` work the same way, with their hash in `nix/mcp-clients.nix`. `@playwright/test` stays at the version of nixpkgs' `playwright-driver`, whose Chromium the browser check runs.
- `panel/package.json` and `tests/mcp-clients/package.json` list in `trustedDependencies` the packages whose install scripts may run. Both lists are empty, because no dependency needs one.

## A public repository

Everything here is public, commit messages included. The forge's name is fine. Hostnames, private networks, accounts and secrets stay out; describe them by role ("the deploy host", "the backup repository").
