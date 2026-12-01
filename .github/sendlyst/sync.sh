#!/usr/bin/env bash
#
# Builds the Sendlyst copy of one ref of this repo and pushes it to the Sendlyst repo.
#
#   .github/sendlyst/sync.sh <ref> <target-git-url> <main|tag>
#
#   main  commit onto the Sendlyst main branch and push it (and the tag, if <ref> is one).
#   tag   tag the build without moving main: main's tip if the files match, else a
#         commit off main. Push only the tag.
#
# Run by hand after a release, from a clone with push access to the Sendlyst repo:
#
#   .github/sendlyst/sync.sh main git@github.com:mhmohon/sendlyst-laravel.git main
#   .github/sendlyst/sync.sh v0.8.0 git@github.com:mhmohon/sendlyst-laravel.git main
#
# One way only: the Sendlyst repo is rebuilt from here every time, so edit this repo,
# never that one.

set -euo pipefail

ref=$1
target_url=$2
mode=$3

here=$(cd "$(dirname "$0")" && pwd)
src=$(git -C "$here" rev-parse --show-toplevel)
sha=$(git -C "$src" rev-parse "$ref^{commit}")
tag=""
if git -C "$src" rev-parse -q --verify "refs/tags/$ref" >/dev/null; then
  tag=$ref
fi

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir "$work/build" "$work/target"

# The files at <ref>, minus this tooling, renamed.
git -C "$src" archive "$sha" | tar -x -C "$work/build"
rm -rf "$work/build/.github"
php "$here/rebrand.php" "$work/build" >/dev/null

git clone -q "$target_url" "$work/target"
cd "$work/target"

if git rev-parse -q --verify refs/remotes/origin/main >/dev/null; then
  git checkout -q -B main origin/main
else
  git checkout -q --orphan main
fi
[ "$mode" = tag ] && git checkout -q --detach 2>/dev/null || true

find . -mindepth 1 -maxdepth 1 ! -name .git -exec rm -rf {} +
cp -R "$work/build/." .
git add -A

if ! git rev-parse -q --verify HEAD >/dev/null || ! git diff --cached --quiet; then
  message=$(git -C "$src" log -1 --format=%B "$sha" | php -r '
    $t = stream_get_contents(STDIN);
    echo strtr($t, ["an EngageHub" => "a Sendlyst", "EngageHub" => "Sendlyst", "engagehub" => "sendlyst", "ENGAGEHUB" => "SENDLYST"]);')
  GIT_AUTHOR_NAME=$(git -C "$src" log -1 --format=%an "$sha") \
  GIT_AUTHOR_EMAIL=$(git -C "$src" log -1 --format=%ae "$sha") \
  GIT_AUTHOR_DATE=$(git -C "$src" log -1 --format=%aI "$sha") \
    git commit -q -m "$message" -m "Source: $sha"
fi

if [ -n "$tag" ]; then
  if git ls-remote --exit-code --tags origin "refs/tags/$tag" >/dev/null; then
    echo "Tag $tag is already on the Sendlyst repo; left as it is."
    tag=""
  else
    git tag "$tag"
  fi
fi

if [ "$mode" = main ]; then
  git push -q origin main
  echo "main -> $(git rev-parse --short HEAD) (from $ref)"
fi
if [ -n "$tag" ]; then
  git push -q origin "refs/tags/$tag"
  echo "tag $tag -> $(git rev-parse --short HEAD)"
fi
