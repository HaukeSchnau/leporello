#!/usr/bin/env bash
# scripts/release-tag.sh: tags the checked-out commit as release v<Cli::VERSION> with the prebuilt panel.
# main's release step runs it (.calder/ci.ts) once every check passed, with LEPORELLO_PANEL, the
# bundle Nix built, and LEPORELLO_RELEASE_KEY, the path of a deploy key that may push to the forge.
#
# The tag's commit is the source commit's tree plus panel/dist/ and release.json, the manifest, with the
# source commit as its parent. Only the tag holds it, so main never holds the bundle. Its dates are the
# source commit's, so the same source and bundle always make the same tag.
#
# Exits 75, which the step counts as skipped, while Cli::VERSION is 0.0.0 or once its tag exists. After
# the push it waits until the GitHub mirror, which Packagist reads, has the tag.
#
# LEPORELLO_RELEASE_REMOTE and LEPORELLO_RELEASE_MIRROR replace the forge's and the mirror's addresses,
# to try the script against local repositories.
set -euo pipefail

remote=${LEPORELLO_RELEASE_REMOTE:-ssh://git@git.schnau.dev/schnau/leporello.git}
mirror=${LEPORELLO_RELEASE_MIRROR:-https://github.com/HaukeSchnau/leporello.git}
# The forge pushes to the mirror every 15 minutes.
wait=${LEPORELLO_RELEASE_MIRROR_WAIT:-1800}
panel=${LEPORELLO_PANEL:?the built panel, from nix build .#panel}
cd "$(dirname "$0")/.."

source=$(git rev-parse HEAD)
version=$(git show "$source:src/Cli.php" | sed -n "s/^ *public const string VERSION = '\(.*\)';\$/\1/p")
tag=v$version
if [[ ! $version =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]]; then
  echo "Cli::VERSION '$version' is no MAJOR.MINOR.PATCH version" >&2
  exit 1
fi
if [ "$version" = 0.0.0 ]; then
  echo "Cli::VERSION is 0.0.0, which is never released"
  exit 75
fi
if [ ! -f "$panel/index.html" ]; then
  echo "$panel holds no panel bundle" >&2
  exit 1
fi

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

if [ -n "${LEPORELLO_RELEASE_KEY:-}" ]; then
  # The host key of the forge's built-in SSH server.
  echo "git.schnau.dev ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAACAQDZi6YZ4S144TkpvfWzWLAvw4kW6turVes7OSUX9hMJnd8u9nCrwsmX6OsZourc0v0jXuH2Ir3fVGg48VlOvxR+rh+uK8zvKRdplfFiLisa6J2FOtxsriO7vjFr0//7N75aK7hq3B0inn97MOIRPhuwg+5014qscob6dl/EMxTsSVLjl30Im8LJgtxBheYQx0ast7BZ9HDrWZ/ZEO6AbKY3WQpe6S8K80LrF6n9mgvigGKprj79xyiWDk/k+BcmtHjWW90D0tu2+UZmjXx3CilvjDMyXis9jT8/0ydWeoWp+8PpnnbYzv3QVMlh2oeQbKvIgW44zwWskWc4BgMr1Pu7f/CF/9XtisAReUCHIXCcGmjO3NtRCj9mRTELdSIaLMRiPFx0+ClePEt55WvvAdpTuz8l1CNk63MrqigVeU6I76OeeykjfIZtBK1C1SHpEaueh1YlURh2Zofbyd31rY62n3X6L5xnxqr45kWDcasFCdcNsRXoHi8igUo39LSG3qYWhOQiDpYHXU+0TeOUzX7hIkhJkjlVaFQvLgyPOOt2kd0c2nIjvcxqpBk6P/SKblIozMHUT7uFs3HBtwqH2GAGCU7vD7YxrVEVq/D5HZKTi0xWx7pvAebVENqhpUK13sbDrvLKyrdYk0XGqiRAFdenO/nff4tt2mNxvQJm6ldjyw==" >"$work/known_hosts"
  export GIT_SSH_COMMAND="ssh -i $LEPORELLO_RELEASE_KEY -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$work/known_hosts"
fi

# Without the git config Calder sets for a step, which sends reads of the forge to a copy that has no tags.
existing=$(GIT_CONFIG_COUNT=0 git ls-remote "$remote" "refs/tags/$tag" | cut -f1)
if [ -n "$existing" ]; then
  echo "$tag exists already, at ${existing:0:12}; a release raises Cli::VERSION"
  exit 75
fi

sha256() { sha256sum | cut -d' ' -f1; }

# The bundle's files by their path in the package, each with its SHA-256.
(cd "$panel" && find . -type f -printf '%P\n' | LC_ALL=C sort) | while read -r file; do
  printf 'panel/dist/%s\t%s\n' "$file" "$(sha256 <"$panel/$file")"
done >"$work/bundle"

jq -n \
  --arg version "$version" \
  --arg source "$source" \
  --arg composer "$(git show "$source:composer.lock" | sha256)" \
  --arg bun "$(git show "$source:panel/bun.lock" | sha256)" \
  --rawfile bundle "$work/bundle" \
  '{
    version: $version,
    source: $source,
    lockfiles: {"composer.lock": $composer, "panel/bun.lock": $bun},
    bundle: ($bundle | rtrimstr("\n") | split("\n") | map(split("\t") | {key: .[0], value: .[1]}) | from_entries)
  }' >"$work/release.json"

# The source tree with the bundle and the manifest added, built in a scratch index so the checkout stays as it is.
export GIT_INDEX_FILE="$work/index"
git read-tree "$source"
while IFS=$'\t' read -r path _; do
  git update-index --add --cacheinfo "100644,$(git hash-object -w "$panel/${path#panel/dist/}"),$path"
done <"$work/bundle"
git update-index --add --cacheinfo "100644,$(git hash-object -w "$work/release.json"),release.json"
tree=$(git write-tree)
unset GIT_INDEX_FILE

export GIT_AUTHOR_NAME="Leporello CI" GIT_AUTHOR_EMAIL="ci@leporello.invalid"
export GIT_COMMITTER_NAME=$GIT_AUTHOR_NAME GIT_COMMITTER_EMAIL=$GIT_AUTHOR_EMAIL
date=$(git log -1 --format=%cd --date=raw "$source")
export GIT_AUTHOR_DATE=$date GIT_COMMITTER_DATE=$date
commit=$(printf 'Release %s\n\nSource-Commit: %s\n' "$tag" "$source" | git commit-tree "$tree" -p "$source")
object=$(printf 'object %s\ntype commit\ntag %s\ntagger %s <%s> %s\n\nLeporello %s\n' \
  "$commit" "$tag" "$GIT_COMMITTER_NAME" "$GIT_COMMITTER_EMAIL" "$date" "$version" | git mktag)

# A tag that appeared since the check above refuses the push, so no run moves an existing tag.
git push -q "$remote" "$object:refs/tags/$tag"
echo "pushed $tag, ${commit:0:12}, of ${source:0:12}"

deadline=$((SECONDS + wait))
until [ "$(git ls-remote "$mirror" "refs/tags/$tag" | cut -f1)" = "$object" ]; do
  if ((SECONDS >= deadline)); then
    echo "$tag is on the forge, but $mirror didn't have it after $wait s; Packagist reads the mirror" >&2
    exit 1
  fi
  sleep 5
done
echo "released $tag, ${commit:0:12}, of ${source:0:12}; $mirror has it"
