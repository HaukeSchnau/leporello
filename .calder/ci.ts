import { Calder, Nix, On, Secret, Step, Task, cmd } from "@calder-ci/core";
import { flake } from "./flake.ts";

const { "phpunit-php86": newestPhp, ...others } = flake.checks;
const pullRequestChecks = Object.entries(others).map(([name, ref]) => Nix.build(ref, { name }));
/** PHPUnit on the newest PHP takes about an hour, so only main runs it. A failure there holds back the release. */
const checks = [...pullRequestChecks, Nix.build(newestPhp)];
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
  rules: [On.pullRequest(pullRequestChecks), On.push("main", [...checks, releaseTag])],
});
