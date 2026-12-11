#!/usr/bin/env bash
# Historical coupling: pairs of files that changed in the same commits.
#
# Co-change is evidence, not proof. A pair that keeps changing together without a static link
# between the files is a hidden-coupling candidate: ask which rule they share before deciding to
# colocate them, extract a single source of truth, or pin them together with a contract test.
#
# Usage: co-change.sh [--since <git date>] [--min <pairs>] [--max-files <n>] [--top <n>]
#                     [--include <ERE>] [--exclude <ERE>]
#   --since      history window, default "18 months ago"
#   --min        minimum shared commits for a pair, default 3
#   --max-files  skip commits touching more files than this (bulk renames, formatting), default 25
#   --top        rows to print, default 40
#   --include    only count paths matching this extended regex (for example '^includes/|^assets/js/')
#   --exclude    also drop paths matching this extended regex
#
# Output columns: pairs, support, scope, file_a, file_b
#   support = pairs / min(commits touching a, commits touching b); 1.00 means the less frequently
#             changed file never changed without the other in the window.
#   scope   = same-dir or cross-dir (cross-dir pairs are the more interesting ones).
set -euo pipefail

since="18 months ago"
min=3
max_files=25
top=40
include=''
exclude=''
default_exclude='(^|/)(changelog\.txt|CHANGELOG[^/]*|readme\.txt|composer\.lock|package-lock\.json|yarn\.lock|pnpm-lock\.yaml|\.phpunit\.result\.cache)$'

while [ $# -gt 0 ]; do
	case "$1" in
		--since) since="$2"; shift 2 ;;
		--min) min="$2"; shift 2 ;;
		--max-files) max_files="$2"; shift 2 ;;
		--top) top="$2"; shift 2 ;;
		--include) include="$2"; shift 2 ;;
		--exclude) exclude="$2"; shift 2 ;;
		-h | --help) sed -n '2,24p' "$0"; exit 0 ;;
		*) echo "co-change: unknown argument $1" >&2; exit 2 ;;
	esac
done

git rev-parse --show-toplevel >/dev/null 2>&1 || { echo "co-change: not inside a git repository" >&2; exit 2; }
cd "$(git rev-parse --show-toplevel)"

if [ "$(git rev-parse --is-shallow-repository 2>/dev/null)" = "true" ]; then
	echo "# WARNING: shallow clone; history starts $(git log --reverse --format=%ad --date=short | head -1). Pairs older than that are missing." >&2
fi

git log --no-merges --since="$since" --name-only --format='tformat:@@commit' -- . \
	| awk -v min="$min" -v maxf="$max_files" -v inc="$include" -v exc="$exclude" -v dexc="$default_exclude" '
	function flush(   i, j, a, b) {
		if (n > 1 && n <= maxf) {
			for (i = 1; i <= n; i++) seen[files[i]]++
			for (i = 1; i <= n; i++) for (j = i + 1; j <= n; j++) {
				a = files[i]; b = files[j]
				if (a > b) { t = a; a = b; b = t }
				pair[a SUBSEP b]++
			}
		} else if (n == 1) {
			seen[files[1]]++
		}
		n = 0
		delete inset
	}
	/^@@commit$/ { flush(); commits++; next }
	/^$/ { next }
	{
		f = $0
		if (f ~ dexc) next
		if (inc != "" && f !~ inc) next
		if (exc != "" && f ~ exc) next
		if (f in inset) next
		inset[f] = 1
		files[++n] = f
	}
	END {
		flush()
		for (k in pair) {
			if (pair[k] < min) continue
			split(k, p, SUBSEP)
			lo = seen[p[1]] < seen[p[2]] ? seen[p[1]] : seen[p[2]]
			da = p[1]; sub(/\/[^\/]*$/, "", da); if (da == p[1]) da = "."
			db = p[2]; sub(/\/[^\/]*$/, "", db); if (db == p[2]) db = "."
			printf "%d\t%.2f\t%s\t%s\t%s\n", pair[k], (lo ? pair[k] / lo : 0), (da == db ? "same-dir" : "cross-dir"), p[1], p[2]
		}
		printf "# %d commits read\n", commits > "/dev/stderr"
	}' \
	| sort -t "$(printf '\t')" -k1,1nr -k2,2nr \
	| awk -v t="$top" 'NR <= t' \
	| { printf 'pairs\tsupport\tscope\tfile_a\tfile_b\n'; cat; }
