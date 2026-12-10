#!/usr/bin/env bash
# Advisory: run the PHPUnit test files a change adds against the base commit's plugin code.
#
# A new test that already passes on the base commit does not show that the change did anything: it
# may test behaviour that already existed, or assert too little. This is reported, not enforced,
# because a pure refactor or an added regression test for existing behaviour legitimately passes on
# base. Bug-fix PRs are expected to show at least one new test that fails here (AGENTS.md).
#
# Usage: tools/qa/new-tests-on-base.sh <base ref>
# Needs composer dependencies installed in the current checkout. Always exits 0 unless misused.
set -euo pipefail

base="${1:-}"
if [ -z "$base" ]; then
	echo "usage: $0 <base ref>" >&2
	exit 2
fi
root="$(git rev-parse --show-toplevel)"
cd "$root"
git rev-parse --verify --quiet "${base}^{commit}" >/dev/null || { echo "unknown base: $base" >&2; exit 2; }

mapfile -t added < <(git diff --name-only --diff-filter=A "$base" HEAD -- 'tests/unit/*Test.php')
summary="${GITHUB_STEP_SUMMARY:-/dev/null}"
if [ "${#added[@]}" -eq 0 ]; then
	echo "No PHPUnit test files added since ${base}." | tee -a "$summary"
	exit 0
fi

work="$(mktemp -d)"
trap 'git worktree remove --force "$work/base" >/dev/null 2>&1 || true; rm -rf "$work"' EXIT
git worktree add --quiet --detach "$work/base" "$base"

# New helper and fixture files the added tests may need; existing ones stay at their base version.
while IFS= read -r file; do
	mkdir -p "$work/base/$(dirname "$file")"
	cp "$file" "$work/base/$file"
done < <(git diff --name-only --diff-filter=A "$base" HEAD -- tests)

cp -R vendor "$work/base/vendor"
(cd "$work/base" && composer dump-autoload --quiet >/dev/null 2>&1) || true

{
	echo "### New tests against the base commit (${base:0:12})"
	echo
	echo "| Test file | On base | Reading |"
	echo "|---|---|---|"
} | tee -a "$summary"

passing=0
for test in "${added[@]}"; do
	if (cd "$work/base" && php vendor/bin/phpunit "$test" >/dev/null 2>&1); then
		passing=$((passing + 1))
		echo "| \`$test\` | passes | does not fail without this change: check it asserts the new behaviour |" | tee -a "$summary"
	else
		echo "| \`$test\` | fails | distinguishes the change |" | tee -a "$summary"
	fi
done

echo | tee -a "$summary"
echo "${passing} of ${#added[@]} new test file(s) pass on the base commit (advisory)." | tee -a "$summary"
exit 0
