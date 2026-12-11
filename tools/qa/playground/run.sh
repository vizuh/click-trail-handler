#!/usr/bin/env bash
# ClickTrail Playground compatibility lab runner. Spec: specs/047-playground-compatibility-lab/.
#
# Usage: tools/qa/playground/run.sh [--evidence <file>] [scenario-id ...]
#   Runs every supported case of the named scenario files (all files when none is named), one fresh
#   WordPress Playground site per case, and prints one line per case:
#     PASS <case>  |  FAIL <case> <first failed expectation>  |  UNSUPPORTED <case> <reason>
#     ENV <case> <what could not run>  (environment failure: download, boot, missing result)
#   Exit: 0 no case failed, 1 an expectation failed or storage did not come up (storage_not_ready),
#   2 the environment failed (2 wins over 1).
#
# Environment:
#   CT_LAB_OUT          output directory (default: a new temporary directory, printed). Never inside the repository.
#   CT_LAB_PLUGIN       plugin root to mount (default: this repository's root).
#   CT_LAB_CLI_VERSION  @wp-playground/cli version (default below; must be an exact x.y.z).
#
# Needs Node and network access (npm registry, wordpress.org). Nothing here runs in CI; CI runs only the
# offline gate, npm run test:playground. Result files are data: lab.js parses them; no value from a
# result file reaches this shell.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
REPO="$(cd "$HERE/../../.." && pwd)"
# Physical path too: a repository reached through a symbolic link is still the repository.
REPO_PHYSICAL="$(cd "$REPO" && pwd -P)"
LAB_JS="$HERE/lab.js"
CLI_VERSION="${CT_LAB_CLI_VERSION:-3.1.68}"
PLUGIN="${CT_LAB_PLUGIN:-$REPO}"
EVIDENCE=""
SCENARIOS=()

die() {
	printf 'ENV %s\n' "$1" >&2
	exit 2
}

while [ "$#" -gt 0 ]; do
	case "$1" in
		--evidence)
			[ "$#" -ge 2 ] || die "--evidence needs a file path"
			EVIDENCE="$2"
			shift 2
			;;
		-h | --help)
			sed -n '2,20p' "$0"
			exit 0
			;;
		*)
			[[ "$1" =~ ^[a-z0-9][a-z0-9-]{0,39}$ ]] || die "not a scenario id: $1"
			SCENARIOS+=("$1")
			shift
			;;
	esac
done

[[ "$CLI_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "CT_LAB_CLI_VERSION must be an exact version x.y.z"
command -v node >/dev/null 2>&1 || die "node not found"
command -v npx >/dev/null 2>&1 || die "npx not found"
[ -f "$PLUGIN/clicutcl.php" ] || die "CT_LAB_PLUGIN is not a ClickTrail plugin root: $PLUGIN"

inside_repo() {
	case "$1/" in
		"$REPO"/* | "$REPO_PHYSICAL"/*) return 0 ;;
	esac
	return 1
}
# Physical form of a path that may not exist yet: its deepest existing ancestor resolved with pwd -P,
# followed by the components that do not exist yet.
physical_path() {
	local dir="$1" rest=""
	while [ ! -d "$dir" ]; do
		rest="/$(basename "$dir")$rest"
		dir="$(dirname "$dir")"
	done
	printf '%s%s\n' "$(cd "$dir" && pwd -P)" "$rest"
}
if [ -n "${CT_LAB_OUT:-}" ]; then
	case "$CT_LAB_OUT" in
		/*) OUT="$CT_LAB_OUT" ;;
		*) OUT="$PWD/$CT_LAB_OUT" ;;
	esac
	# Checked before mkdir, so that a refused directory is not created inside the repository either.
	! inside_repo "$OUT" || die "CT_LAB_OUT must be outside the repository: $OUT"
	! inside_repo "$(physical_path "$OUT")" || die "CT_LAB_OUT must be outside the repository: $OUT"
	mkdir -p "$OUT"
	OUT="$(cd "$OUT" && pwd -P)"
	! inside_repo "$OUT" || die "CT_LAB_OUT must be outside the repository: $OUT"
else
	OUT="$(mktemp -d "${TMPDIR:-/tmp}/ct-lab.XXXXXX")"
fi
printf 'Output: %s\n' "$OUT"

node "$LAB_JS" validate >/dev/null || die "the lab does not validate; run: node tools/qa/playground/lab.js validate"
CASES="$(node "$LAB_JS" cases "${SCENARIOS[@]+"${SCENARIOS[@]}"}")" || die "could not list cases"

# The cases of this run, so that --evidence never reports a result file left by an earlier run.
RAN="$OUT/cases-run.txt"
: >"$RAN"

failed=0
env_failed=0
while IFS=$'\t' read -r id blueprint support; do
	[ -n "$id" ] || continue
	[[ "$id" =~ ^[a-z0-9][a-z0-9.-]{0,79}$ ]] || die "bad case id from lab.js"
	[[ "$blueprint" =~ ^[a-z0-9][a-z0-9-]{0,39}$ ]] || die "bad blueprint name from lab.js"

	if [ "$support" = "unsupported" ]; then
		printf 'UNSUPPORTED %s %s\n' "$id" "$(node "$LAB_JS" reason "$id" </dev/null)"
		continue
	fi
	[ "$support" = "supported" ] || die "bad support state from lab.js"

	case_dir="$OUT/$id"
	mkdir -p "$case_dir/out"
	rm -f "$case_dir/out/result.json"
	printf '%s\n' "$id" >>"$RAN"
	node "$LAB_JS" case "$id" </dev/null >"$case_dir/scenario.json"

	if ! npx --yes "@wp-playground/cli@${CLI_VERSION}" run-blueprint \
		--blueprint="$HERE/blueprints/$blueprint.json" \
		--mount="$PLUGIN:/wordpress/wp-content/plugins/click-trail-handler" \
		--mount="$HERE/mu:/wordpress/wp-content/mu-plugins" \
		--mount="$case_dir:/lab" \
		</dev/null >"$case_dir/playground.log" 2>&1; then
		printf 'ENV %s the Playground CLI failed (a download, the boot or a blueprint step); last lines of %s:\n' "$id" "$case_dir/playground.log"
		tail -n 5 "$case_dir/playground.log" | sed 's/^/    /'
		env_failed=1
		continue
	fi

	rc=0
	verdict="$(node "$LAB_JS" check "$id" "$case_dir/out/result.json" </dev/null)" || rc=$?
	case "$rc" in
		0) printf 'PASS %s\n' "$id" ;;
		1)
			printf 'FAIL %s %s\n' "$id" "${verdict#FAIL }"
			failed=1
			;;
		*)
			printf 'ENV %s %s\n' "$id" "${verdict#ENV }"
			env_failed=1
			;;
	esac
done <<<"$CASES" # every command in the loop reads /dev/null, so none can swallow the case list

if [ -n "$EVIDENCE" ]; then
	commit="$(git -C "$REPO" rev-parse HEAD 2>/dev/null || echo unknown)"
	dirty="$(git -C "$REPO" status --porcelain 2>/dev/null | wc -l | tr -d ' ')"
	node "$LAB_JS" evidence "$OUT" --ran "$RAN" --commit "$commit" --dirty "$dirty" --cli "$CLI_VERSION" --date "$(date -u +%Y-%m-%d)" >"$EVIDENCE"
	printf 'Evidence: %s\n' "$EVIDENCE"
fi

if [ "$env_failed" -ne 0 ]; then
	exit 2
fi
exit "$failed"
