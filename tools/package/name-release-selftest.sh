#!/usr/bin/env bash
# =============================================================================
# WebMS-Intra — Test of how a release is named and described (#1166, D-225)
#
# Path: tools/package/name-release-selftest.sh
#
# Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
# Proprietary. Unauthorised copying, modification or distribution prohibited.
#
# PURPOSE
# -------
# .github/workflows/package.yml names every release and writes its notes, and
# nothing in that file can be tried on GitHub without publishing something.
# This lifts the real code out of the file and runs it against a made-up git
# repository:
#
#   1. the naming rule (name_the_release), which stands in the file TWICE and
#      must be the same both times;
#   2. the whole "Write the release notes" step, its shell and its Python.
#
# Nothing here is a copy of the rule: change the workflow and this tests the
# changed words.
#
# Usage:   bash tools/package/name-release-selftest.sh
# Needs:   git, python3, unzip, zip. No network, no database.
#
# WHAT THIS CANNOT SHOW: anything GitHub does. Whether its token may push the
# tags, how "pre-release" and "Latest" behave, the queueing of runs, and the
# two "decide" steps' surrounding shell are not run here.
# =============================================================================
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
WORKFLOW="${1:-$REPO_ROOT/.github/workflows/package.yml}"

for PROGRAM in git python3 unzip zip; do
    command -v "$PROGRAM" > /dev/null || { echo "ERROR: this self-test needs '$PROGRAM'" >&2; exit 1; }
done

SCRATCH="$(mktemp -d -t name-release.XXXXXX)" || exit 1
trap 'rm -rf "${SCRATCH:?}"' EXIT

TOTAL=0
BAD=0
ok() { TOTAL=$((TOTAL + 1)); echo "ok      $1"; }
not_ok() { TOTAL=$((TOTAL + 1)); BAD=$((BAD + 1)); echo "NOT-OK  $1"; [[ -n "${2:-}" ]] && echo "        $2"; }
same() { if [[ "$2" == "$3" ]]; then ok "$1"; else not_ok "$1" "wanted '$3', got '$2'"; fi; }
holds() { if grep -qF -- "$3" "$2"; then ok "$1"; else not_ok "$1" "'$3' is not in the output"; fi; }
lacks() { if grep -qF -- "$3" "$2"; then not_ok "$1" "'$3' is in the output"; else ok "$1"; fi; }

# ---- Lift the code out of the workflow ------------------------------------
if ! python3 -I - "$WORKFLOW" "$SCRATCH" << 'PYEOF'
import re
import sys
import textwrap

text, out = open(sys.argv[1], encoding="utf-8").read(), sys.argv[2]
rules = re.findall(r"^ *# ---- THE ONE RULE FOR THE NAME OF A RELEASE -+\n.*?^ *# ---- END OF THE ONE RULE -+\n", text, re.S | re.M)
if len(rules) != 2:
    sys.exit(f"the naming rule must stand in the workflow exactly twice; found {len(rules)}")
if rules[0] != rules[1]:
    sys.exit("the two copies of the naming rule are not the same, word for word")
open(f"{out}/rule.sh", "w", encoding="utf-8").write(textwrap.dedent(rules[0]))

lines = text.split("\n")
starts = [i for i, line in enumerate(lines) if line.strip() == "- name: Write the release notes"]
if len(starts) != 1:
    sys.exit("could not find the one step called 'Write the release notes'")
i = starts[0]
while lines[i].strip() != "run: |":
    i += 1
indent = len(lines[i]) - len(lines[i].lstrip())
body = []
for line in lines[i + 1:]:
    if line.strip() and len(line) - len(line.lstrip()) <= indent:
        break
    body.append(line)
script = textwrap.dedent("\n".join(body)) + "\n"
if "${{" in script:
    sys.exit("the release notes step puts a ${{ }} expression inside its script")
open(f"{out}/notes.sh", "w", encoding="utf-8").write(script)
PYEOF
then
    echo "SELF-TEST FAILED — the code could not be lifted out of the workflow; reached the end."
    exit 1
fi
ok "the naming rule stands twice in the workflow, word for word the same"

# ---- A made-up repository ---------------------------------------------------
R="$SCRATCH/repo"
git -c init.defaultBranch=main init -q "$R"
cd "$R" || exit 1
git config user.name selftest
git config user.email selftest@invalid
git config commit.gpgsign false
git config tag.gpgsign false

put() { mkdir -p "$(dirname "$1")"; printf '%b' "$2" > "$1"; }
save() { git add -A && git commit -qm "$1" && git rev-parse HEAD; }
number() { put web/_core/version.php "<?php\nreturn '$1';\n"; }

number 1.4.1
put web/index.php "<?php // one\n"
put docs/INSTALL.md "guide\n"
put RELEASE-NOTES.md "# Release notes\n\n## Unreleased\n\n- First thing.\n"
put web/_sql/full_schema.sql "-- layout\n"
put web/_sql/001_first.sql "-- one\n"
FIRST="$(save first)"
git tag v0.12.0 "$FIRST"

# name <kind> <commit>: prints "STATE TAG PREVIOUS"
name() {
    bash -c 'set -euo pipefail; source "$0"; name_the_release "$1" "$2" > /dev/null || exit 1; echo "$STATE $TAG ${PREVIOUS:--}"' "$SCRATCH/rule.sh" "$1" "$2" 2> /dev/null || echo "REFUSED"
}

same "alpha, no tag yet: alpha.1" "$(name alpha "$FIRST")" "new v1.4.1-alpha.1 -"
git tag v1.4.1-alpha.1 "$FIRST"
same "the same commit again: the same name, no new number" "$(name alpha "$FIRST")" "same-commit v1.4.1-alpha.1 -"

put tools/thing.sh "echo\n"
TOOLS="$(save tools-only)"
same "a change outside the package: nothing new to release" "$(name alpha "$TOOLS")" "same-content v1.4.1-alpha.2 v1.4.1-alpha.1"

put web/index.php "<?php // two\n"
WEB="$(save web)"
same "a change under web/: alpha.2" "$(name alpha "$WEB")" "new v1.4.1-alpha.2 v1.4.1-alpha.1"
git tag v1.4.1-alpha.2 "$WEB"

put docs/INSTALL.md "guide, better\n"
GUIDE="$(save guide)"
same "a change to the installation guide alone: a new release" "$(name alpha "$GUIDE")" "new v1.4.1-alpha.3 v1.4.1-alpha.2"
git reset -q --hard "$WEB"
put RELEASE-NOTES.md "# Release notes\n\n## Unreleased\n\n- First thing.\n- Second thing.\n"
NOTES="$(save notes)"
same "a change to the release notes alone: a new release" "$(name alpha "$NOTES")" "new v1.4.1-alpha.3 v1.4.1-alpha.2"

git tag v1.4.1-alpha.9 "$FIRST"
git tag v1.4.1-alpha.10 "$WEB"
git tag v1.4.1-alpha.012 "$WEB"
same "a gap is never filled, .10 comes after .9, and .012 is ignored" "$(name alpha "$NOTES")" "new v1.4.1-alpha.11 v1.4.1-alpha.10"

same "beta counts on its own" "$(name beta "$NOTES")" "new v1.4.1-beta.1 -"
same "a release candidate counts on its own" "$(name rc "$NOTES")" "new v1.4.1-rc.1 -"

number 1.5.0
RAISED="$(save raised)"
same "a raised number starts again at .1, after the last of the old number" "$(name alpha "$RAISED")" "new v1.5.0-alpha.1 v1.4.1-alpha.10"

same "main: new, after the last live release" "$(name main "$RAISED")" "new v1.5.0 v0.12.0"
git tag v1.5.0 "$RAISED"
same "main: the same commit again" "$(name main "$RAISED")" "same-commit v1.5.0 v0.12.0"
put tools/thing.sh "echo two\n"
LATER="$(save later)"
same "main: web/ unchanged since the tag: nothing new" "$(name main "$LATER")" "same-web v1.5.0 v0.12.0"
put web/index.php "<?php // three\n"
UNRAISED="$(save unraised)"
same "main: web/ changed and the number not raised: stops" "$(name main "$UNRAISED")" "not-raised v1.5.0 v0.12.0"

same "an unknown kind is refused" "$(name gamma "$UNRAISED")" "REFUSED"
put web/_core/version.php "<?php\nreturn '1.5';\n"
BROKEN="$(save broken-number)"
same "a version number that is not three numbers is refused" "$(name alpha "$BROKEN")" "REFUSED"

# ---- The release notes ------------------------------------------------------
cd "$R" || exit 1
git checkout -q "$NOTES"
put web/_sql/002_second.sql "-- two\n"
put web/_sql/notes.sql "-- not a numbered step\n"
put RELEASE-NOTES.md "# Release notes\n\n<!-- - a bullet in a comment -->\n\n## Unreleased\n\n- First thing.\n- Second thing.\n- Third thing,\n  carried on.\n"
UPGRADE="$(save upgrade)"
git tag base-for-notes "$UPGRADE"

# notes <name> <kind> <tag> <previous tag or empty> <commit> [live exists]
notes() {
    local run="$SCRATCH/run/$1"
    mkdir -p "$run/package"
    git -C "$R" show "$5:RELEASE-NOTES.md" > "$run/package/RELEASE-NOTES.md"
    (cd "$run/package" && zip -q p.zip RELEASE-NOTES.md)
    git clone -q --bare "$R" "$run/record.git"
    RUNNER_TEMP="$run" GITHUB_SERVER_URL="https://example.invalid" GITHUB_REPOSITORY="o/r" GITHUB_STEP_SUMMARY="$run/summary.md" \
        TAG="$3" ZIP="p.zip" KIND="$2" NUMBER="$(sed -n 's/^v\([0-9.]*[0-9]\).*/\1/p' <<< "$3")" PREVIOUS="$4" LIVE_EXISTS="${6:-no}" SHA="$5" SHA256="abc123" \
        bash "$SCRATCH/notes.sh" > "$run/log" 2>&1
    echo "$?" > "$run/rc"
    OUT="$run/notes/notes.md"
    LOG="$run/log"
    RC="$(cat "$run/rc")"
}

notes alpha alpha v1.4.1-alpha.3 v1.4.1-alpha.2 "$UPGRADE"
same "alpha notes are written" "$RC" "0"
holds "… saying it is a pre-release" "$OUT" "Alpha test build 3 of WebMS Intra 1.4.1. This is a pre-release"
holds "… listing what is new" "$OUT" "- Second thing."
holds "… with a bullet's second line" "$OUT" "  carried on."
lacks "… and not what the release before already said" "$OUT" "- First thing."
lacks "… nor a bullet hidden in a comment" "$OUT" "a bullet in a comment"
holds "… counting only numbered database steps" "$OUT" "**Yes.** Since v1.4.1-alpha.2 there is 1 new database upgrade step"
holds "… warning that a test build does not close the portal" "$OUT" "will not close itself"
holds "… saying one download does both" "$OUT" "One download does both: \`p.zip\`"
holds "… giving the checksum" "$OUT" "abc123"
holds "… linking the developer changelog at the tag" "$OUT" "https://example.invalid/o/r/blob/v1.4.1-alpha.3/CHANGELOG.md"

git -C "$R" tag same-notes "$UPGRADE"
notes nothing beta v1.4.1-beta.2 same-notes "$UPGRADE" yes
holds "nothing new written: the notes say so honestly" "$OUT" "No user-visible change was described for this build."
holds "… no database change: says No" "$OUT" "No. Nothing about the database changed since same-notes."
holds "… and says the number is already live" "$OUT" "has already been released as a finished version"

cd "$R" || exit 1
put web/_sql/full_schema.sql "-- layout, changed\n"
LAYOUT="$(save layout)"
notes layout rc v1.4.1-rc.2 same-notes "$LAYOUT"
holds "the layout changed with no upgrade step: said plainly" "$OUT" "A portal upgraded from an earlier package does not receive that change."

notes first alpha v1.4.1-alpha.1 "" "$LAYOUT"
holds "the first release of its kind: lists what is written" "$OUT" "- First thing."
holds "… and says there is nothing to compare with" "$OUT" "This is the first release of its kind"

notes mainless main v1.4.1 v0.12.0 "$LAYOUT"
same "main with no section for the number: refused" "$RC" "1"
holds "… saying why" "$LOG" "RELEASE-NOTES.md has no section \"## 1.4.1\""

put RELEASE-NOTES.md "# Release notes\n\n## Unreleased\n\n## 1.4.1 — 2026-12-04\n\n- The finished thing.\n\n## 1.4.0 — 2026-07-22\n\n- An old thing.\n"
RELEASED="$(save released)"
notes mainrel main v1.4.1 v0.12.0 "$RELEASED"
same "main with its section: written" "$RC" "0"
holds "… showing that section" "$OUT" "- The finished thing."
lacks "… and no other" "$OUT" "An old thing"
lacks "… not called a pre-release" "$OUT" "pre-release"
put RELEASE-NOTES.md "# Release notes\n\n## 1.4.10 — x\n\n- Another number.\n"
OTHER="$(save other)"
notes mainother main v1.4.1 v0.12.0 "$OTHER"
same "a section for 1.4.10 is not a section for 1.4.1" "$RC" "1"

echo
if [[ "$BAD" -gt 0 ]]; then
    echo "SELF-TEST FAILED — $BAD of $TOTAL checks were not ok; reached the end."
    exit 1
fi
echo "SELF-TEST PASSED — $TOTAL of $TOTAL checks ok; reached the end."
