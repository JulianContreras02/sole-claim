#!/usr/bin/env bash
# Checks that this commit can be released as <version> and leaves its notes in <file>. It publishes nothing.
# dev/release.sh <version> <file>, in a clone of the repository, with `gh` signed in and GITHUB_REPOSITORY in the environment.
set -euo pipefail
version="$1"
notes="$2"
commit=$(git rev-parse HEAD)
stop() { echo "Not released: $1" >&2; exit 1; }

[[ "$version" =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-(alpha|beta|rc)\.[1-9][0-9]*)?$ ]] || stop "\"$version\" is not a version such as 0.1.0 or 0.1.0-beta.1"
[ -z "$(git status --porcelain)" ] || stop "there are changes without a commit"
[ "$(git ls-remote origin refs/heads/main | cut -f1)" = "$commit" ] || stop "$commit is not the last commit of main"
[ -z "$(git ls-remote origin "refs/tags/v$version")" ] || stop "v$version already exists, and a published version does not change"

# The section of the changelog: "## 0.1.0 (2026-12-31)".
awk -v heading="## $version (" 'index($0, "## ") == 1 {inside = index($0, heading) == 1; next} inside' CHANGELOG.md | sed '/./,$!d' > "$notes"
grep -q '[^[:space:]]' "$notes" || stop "CHANGELOG.md says nothing under \"## $version (date)\""

# Started by hand, the CI runs everything, the mutation tests included.
passed=$(gh api "repos/$GITHUB_REPOSITORY/actions/workflows/ci.yml/runs?head_sha=$commit&event=workflow_dispatch&status=success" --jq .total_count)
[ "$passed" -gt 0 ] || stop "start the CI by hand on this commit and wait until it passes"

# What a project without a framework would receive.
project=$(mktemp -d)
trap 'rm -rf "$project"' EXIT
mkdir "$project/package"
git archive HEAD | tar -x -C "$project/package"
cd "$project"
echo '{"name": "empty/project"}' > composer.json
composer config minimum-stability dev
composer config repositories.sole-claim "{\"type\":\"path\",\"url\":\"./package\",\"options\":{\"symlink\":false,\"versions\":{\"sole-claim/sole-claim\":\"$version\"}}}"
composer require --quiet --no-interaction "sole-claim/sole-claim:$version"
[ -z "$(ls -d vendor/illuminate vendor/laravel 2>/dev/null)" ] || stop "the core installs a package of Laravel"
[ ! -e vendor/sole-claim/sole-claim/tests ] || stop "the package carries its tests"
php -r 'require "vendor/autoload.php"; new SoleClaim\Workload("w", 1, 1, 3); exit(class_exists(SoleClaim\SoleClaim::class) ? 0 : 1);' || stop "the installed package does not load"

echo "$version can be released from $commit"
