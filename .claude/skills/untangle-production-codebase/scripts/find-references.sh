#!/usr/bin/env bash
# Falsify an "unused" claim: list every way a symbol name is referenced in tracked files.
#
# Static call search misses the ways frameworks call code by name. This groups matches as
# definitions, direct calls, string references (hook callbacks such as array( $this, 'name' ),
# action and filter names, 'Class::method' callables, JSON or config keys) and mentions in docs or
# config, then looks for names assembled at runtime from a prefix ('render_step_' . $n).
# Any match outside the definition contradicts "unused" until it is accounted for.
#
# Usage: find-references.sh <symbol> [pathspec...]
#   symbol    a function, method, class, constant, hook or option name (letters, digits, _ and \)
#   pathspec  optional git pathspecs to narrow the search (default: whole repository)
set -euo pipefail

sym="${1:-}"
if [ -z "$sym" ] || ! printf '%s' "$sym" | grep -q -E '^[A-Za-z_][A-Za-z0-9_\\]*$'; then
	echo "usage: find-references.sh <symbol> [pathspec...]" >&2
	exit 2
fi
shift
git rev-parse --show-toplevel >/dev/null 2>&1 || { echo "find-references: not inside a git repository" >&2; exit 2; }
cd "$(git rev-parse --show-toplevel)"

# Short name for namespaced input (CLICUTCL\Foo\Bar -> Bar); both are searched.
short="${sym##*\\}"
paths=("$@")
[ ${#paths[@]} -eq 0 ] && paths=(.)

# Vendored, generated and lock files are not evidence of use. Extend with FIND_REFS_EXCLUDE
# (space-separated git pathspecs, for example ':(exclude,glob)fixtures/**').
skip=(':(exclude,glob)**/vendor/**' ':(exclude,glob)**/node_modules/**' ':(exclude)*.min.js' ':(exclude)*.lock'
	':(exclude)*-lock.json' ':(exclude)*.map' ':(exclude,glob).understand-anything/**')
# shellcheck disable=SC2206
[ -n "${FIND_REFS_EXCLUDE:-}" ] && skip+=(${FIND_REFS_EXCLUDE})
grep_code() { git grep -n -I -E "$1" -- "${paths[@]}" "${skip[@]}" ':(exclude)*.md' 2>/dev/null || true; }
grep_docs() { git grep -n -I -E "$1" -- "${paths[@]}" "${skip[@]}" 2>/dev/null | grep -E '^[^:]*\.(md|txt|json|ya?ml|neon|xml|dist)(:|$)' || true; }

esc="$(printf '%s' "$short" | sed 's/[][\.*^$+?(){}|/]/\\&/g')"

defs="$(grep_code "(function[[:space:]]+&?${esc}[[:space:]]*\(|(class|interface|trait|enum)[[:space:]]+${esc}\b|const[[:space:]]+${esc}\b|define\([[:space:]]*['\"]${esc}['\"]|(var|let|const)[[:space:]]+${esc}[[:space:]]*=|^[[:space:]]*${esc}[[:space:]]*[:=][[:space:]]*(function|\(|async))")"
calls="$(grep_code "(^|[^A-Za-z0-9_\$'\"])${esc}[[:space:]]*\(|(->|::|\.)${esc}\b|new[[:space:]]+\\\\?([A-Za-z0-9_]+\\\\)*${esc}\b|\b${esc}::|instanceof[[:space:]]+\\\\?([A-Za-z0-9_]+\\\\)*${esc}\b" | grep -v -E "function[[:space:]]+&?${esc}[[:space:]]*\(" || true)"
strings="$(grep_code "['\"]([A-Za-z0-9_\\\\]*::)?${esc}['\"]|['\"][A-Za-z0-9_\\\\]*\\\\${esc}['\"]")"
docs="$(grep_docs "\b${esc}\b")"
# Any other code line naming it as a word: trait `use`, extends, implements, type hints, catch,
# docblocks. Lines already listed above are left out.
other="$(grep_code "\b${esc}\b" | grep -v -F -x -f <(printf '%s\n%s\n%s\n' "$defs" "$calls" "$strings" | sed '/^$/d') || true)"

prefix_hits=''
IFS='_' read -r -a parts <<< "$short"
if [ ${#parts[@]} -gt 1 ]; then
	p="${parts[0]}"
	for ((i = 1; i < ${#parts[@]}; i++)); do
		pe="$(printf '%s' "${p}_" | sed 's/[][\.*^$+?(){}|/]/\\&/g')"
		hit="$(grep_code "['\"]${pe}['\"][[:space:]]*\.|['\"]${pe}%[sd]['\"]|['\"]${pe}\{?\\\$" )"
		[ -n "$hit" ] && prefix_hits="${prefix_hits}${hit}"$'\n'
		p="${p}_${parts[$i]}"
	done
fi

show() {
	local title="$1" body="$2" n=0
	[ -n "$body" ] && n="$(printf '%s\n' "$body" | grep -c . || true)"
	printf '\n## %s (%s)\n' "$title" "$n"
	[ -n "$body" ] && printf '%s\n' "$body" | head -40
	[ "$n" -gt 40 ] && echo "... $n in total"
	return 0
}

echo "# References to '${sym}'"
show "Definitions" "$defs"
show "Direct calls and class uses" "$calls"
show "String references (hook callbacks, callables, names in arrays or config)" "$strings"
show "Other code mentions (use, extends, implements, type hints, comments)" "$other"
show "Docs and config mentions" "$docs"
show "Names possibly built at runtime from a prefix" "$(printf '%s' "$prefix_hits" | sort -u | sed '/^$/d')"

others="$(printf '%s\n%s\n%s\n%s\n%s\n' "$calls" "$strings" "$other" "$docs" "$prefix_hits" | sed '/^$/d' | sort -u | wc -l | tr -d ' ')"
echo
if [ -z "$defs" ] && [ "$others" -eq 0 ]; then
	echo "Verdict: no definition and no reference found. Check the spelling and the pathspec before"
	echo "  concluding anything."
elif [ "$others" -eq 0 ]; then
	echo "Verdict: no reference outside the definition in tracked files. Still check what no search sees:"
	echo "  public API documented for third parties, names built from variables, other repositories, and"
	echo "  the framework entry points listed in the skill's references (WordPress: references/wordpress.md)."
else
	echo "Verdict: ${others} reference line(s) outside the definition. An 'unused' claim is contradicted"
	echo "  until each one is shown to be dead too."
fi
