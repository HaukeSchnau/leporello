import { Calder, Flake, Nix, On, Secret, Step, Task, cmd } from "@calder-ci/core";
import { flake } from "./flake.ts";

/** The suites that took 20 to 55 minutes each on srv-2, which serves other projects too. Tower takes 4 to 6. */
const slow = new Set(["panel-browser", "phpunit-apache", "phpunit-apache-suexec", "phpunit-php83", "phpunit-php86"]);
const checks = Object.entries(flake.checks).map(([name, ref]) =>
  slow.has(name) ? Nix.build(Flake.attr(`checks.x86_64-linux.${name}`), { name, prefer: "tower" }) : Nix.build(ref, { name }),
);
const panel = Nix.build(flake.packages.panel, { name: "panel" });

/**
 * Tags v<Cli::VERSION> with the prebuilt panel once every check passed on main, and waits until the
 * GitHub mirror has it (scripts/release-tag.sh). A push that doesn't raise the version is skipped. The
 * deploy key may push to the forge, so only main's runs get it.
 */
const releaseTag = Task.make("release", {
  shell: flake.devShells.release,
  run: cmd`scripts/release-tag.sh`,
  artifacts: { LEPORELLO_PANEL: panel },
  secrets: { LEPORELLO_RELEASE_KEY: Secret.file("release-deploy-key") },
  after: checks,
  lease: "release",
  skipCode: 75,
  reuse: "never",
}).pipe(Step.timeout("45 minutes"));

export default Calder.project({
  rules: [On.pullRequest(checks), On.push("main", [...checks, releaseTag])],
});
