#!/usr/bin/env bash
# =============================================================================
# WebMS-Intra — Test of pilot-draft.sh
#
# Path: tools/package/pilot-draft-selftest.sh
#
# Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
# Proprietary. Unauthorised copying, modification or distribution prohibited.
#
# PURPOSE
# -------
# pilot-draft.sh makes a release on GitHub, and a mistake in it could put an
# unreleased live build where the public can download it. This runs the real
# script in a throwaway repository with a throwaway "origin", with the gh
# program and build.sh each replaced by a stand-in that only writes down what
# it was asked. It proves each refusal, and that a release is only ever asked
# for with --draft.
#
# Usage:   bash tools/package/pilot-draft-selftest.sh
# Needs:   git, shasum. No network, no database, no gh account.
#
# WHAT THIS CANNOT SHOW: anything GitHub or the real gh does with what it is
# asked, and anything about the real build (package-selftest.sh is for that).
# =============================================================================
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
UNDER_TEST="${1:-$SCRIPT_DIR/pilot-draft.sh}"

for PROGRAM in git shasum; do
    command -v "$PROGRAM" > /dev/null || { echo "ERROR: this self-test needs '$PROGRAM'" >&2; exit 1; }
done

SCRATCH="$(mktemp -d -t pilot-draft-test.XXXXXX)" || exit 1
trap 'rm -rf "${SCRATCH:?}"' EXIT
# The script's own temporary folders go in here too, so a refused run's
# leftovers are removed with everything else.
mkdir "$SCRATCH/tmp"
export TMPDIR="$SCRATCH/tmp"
# Nothing of the machine's own git set-up takes part.
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_SYSTEM=/dev/null
export GIT_AUTHOR_NAME=selftest GIT_AUTHOR_EMAIL=selftest@example.invalid
export GIT_COMMITTER_NAME=selftest GIT_COMMITTER_EMAIL=selftest@example.invalid

TOTAL=0
BAD=0
ok() { TOTAL=$((TOTAL + 1)); echo "ok      $1"; }
not_ok() { TOTAL=$((TOTAL + 1)); BAD=$((BAD + 1)); echo "NOT-OK  $1"; [[ -n "${2:-}" ]] && echo "        $2"; }

ORIGIN="$SCRATCH/origin.git"
REPO="$SCRATCH/clone"
git init --quiet --bare "$ORIGIN"
git init --quiet "$REPO"
git -C "$REPO" remote add origin "$ORIGIN"
mkdir -p "$REPO/tools/package"
cp "$UNDER_TEST" "$REPO/tools/package/pilot-draft.sh"

# The stand-in for build.sh: writes down its arguments and, unless told to
# misbehave, leaves a zip and a true checksum where it was asked to.
cat > "$REPO/tools/package/build.sh" << 'EOF'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$STUB/build.calls"
[[ -e "$3" ]] && { echo "the output folder already exists" >&2; exit 1; }
mkdir -p "$3"
case "${BUILD_MODE:-good}" in
    fails) exit 1 ;;
    no-zip) exit 0 ;;
    marked) name="webms-intra-1.0.0-NOT-FOR-RELEASE.zip" ;;
    *) name="webms-intra-1.0.0.zip" ;;
esac
echo "a package" > "$3/$name"
[[ "${BUILD_MODE:-good}" == no-checksum ]] && exit 0
(cd "$3" && shasum -a 256 "$name" > "$name.sha256")
[[ "${BUILD_MODE:-good}" == bad-checksum ]] && echo "changed afterwards" >> "$3/$name"
if [[ "${BUILD_MODE:-good}" == appears ]]; then
    printf '%s\ttrue\n' "$RACE_TAG" >> "$STUB/releases"
fi
exit 0
EOF

git -C "$REPO" add tools
git -C "$REPO" commit --quiet -m "on alpha"
ON_ALPHA="$(git -C "$REPO" rev-parse HEAD)"
git -C "$REPO" push --quiet origin HEAD:refs/heads/alpha
echo "not merged" > "$REPO/elsewhere.txt"
git -C "$REPO" add elsewhere.txt
git -C "$REPO" commit --quiet -m "not on alpha"
NOT_ON_ALPHA="$(git -C "$REPO" rev-parse HEAD)"
TAG="pilot-live-${ON_ALPHA:0:8}"

# The stand-in for gh: every call is written down, one per line, its arguments
# separated by a bar. "release list" answers from a file.
export STUB="$SCRATCH/stub"
mkdir -p "$STUB/bin"
cat > "$STUB/bin/gh" << 'EOF'
#!/usr/bin/env bash
line=""
for a in "$@"; do line+="${a//$'\n'/ }|"; done
printf '%s\n' "$line" >> "$STUB/gh.calls"
case "$1 $2" in
    "release list")
        [[ "${GH_MODE:-good}" == list-fails ]] && exit 1
        cat "$STUB/releases" ;;
    "release create")
        [[ "${GH_MODE:-good}" == create-fails ]] && exit 1
        echo "https://example.invalid/releases/draft" ;;
    *) echo "unexpected gh command: $*" >&2; exit 9 ;;
esac
EOF
chmod +x "$STUB/bin/gh"
export PATH="$STUB/bin:$PATH"
[[ "$(command -v gh)" == "$STUB/bin/gh" ]] || { echo "ERROR: the stand-in for gh is not the gh that would run" >&2; exit 1; }
: > "$STUB/every.gh.calls"

OUTPUT=""
CODE=0
run() {
    : > "$STUB/gh.calls"
    : > "$STUB/build.calls"
    OUTPUT="$(bash "$REPO/tools/package/pilot-draft.sh" "$@" 2>&1)"
    CODE=$?
    cat "$STUB/gh.calls" >> "$STUB/every.gh.calls"
}
created() { grep -c '^release|create|' "$STUB/gh.calls" || true; }
built() { [[ -s "$STUB/build.calls" ]]; }
# refused <name> <words the message must hold> <built: yes|no>
refused() {
    local name="$1" words="$2" should="$3" was=no
    built && was=yes
    if [[ "$CODE" -ne 0 && "$OUTPUT" == *"$words"* && "$OUTPUT" == *"PILOT DRAFT NOT MADE"* && "$was" == "$should" ]]; then
        ok "$name"
    else
        not_ok "$name" "exit $CODE, built: $was, said: $OUTPUT"
    fi
}
no_release() {
    if [[ "$(created)" == 0 ]]; then ok "$1"; else not_ok "$1" "$(cat "$STUB/gh.calls")"; fi
}

printf 'v1.4.1\tfalse\n' > "$STUB/releases"

run
refused "no commit given" "usage:" no
run --draft=false
refused "an option in place of a commit" "usage:" no
run no-such-commit
refused "a name that is not a commit" "is not a commit" no
run "$NOT_ON_ALPHA"
refused "a commit that is not on origin/alpha" "is not on origin/alpha" no
no_release "  and no release was asked for"

git -C "$REPO" remote set-url origin "$SCRATCH/nowhere.git"
run "$ON_ALPHA"
refused "origin cannot be reached" "could not fetch alpha" no
git -C "$REPO" remote set-url origin "$ORIGIN"

GH_MODE=list-fails run "$ON_ALPHA"
refused "the releases cannot be listed" "could not list" no

printf '%s\ttrue\n' "$TAG" > "$STUB/releases"
run "$ON_ALPHA"
refused "the draft already exists" "already exists" no
no_release "  and no second one was asked for"
printf '%s\tfalse\n' "$TAG" > "$STUB/releases"
run "$ON_ALPHA"
refused "a published release of that name exists" "already exists" no
printf 'v1.4.1\tfalse\n' > "$STUB/releases"

git -C "$ORIGIN" tag "$TAG" "$ON_ALPHA"
run "$ON_ALPHA"
refused "the tag already exists on origin" "already exists on origin" no
git -C "$ORIGIN" tag -d "$TAG" > /dev/null

BUILD_MODE=fails run "$ON_ALPHA"
refused "the build fails" "the build failed" yes
no_release "  and no release was asked for"
BUILD_MODE=no-zip run "$ON_ALPHA"
refused "the build leaves no zip" "exactly one zip" yes
no_release "  and no release was asked for"
BUILD_MODE=no-checksum run "$ON_ALPHA"
refused "the build leaves no checksum file" "no checksum file" yes
no_release "  and no release was asked for"
BUILD_MODE=bad-checksum run "$ON_ALPHA"
refused "the zip does not match its checksum" "does not match" yes
no_release "  and no release was asked for"
BUILD_MODE=marked run "$ON_ALPHA"
refused "the zip is marked NOT-FOR-RELEASE" "NOT-FOR-RELEASE" yes
no_release "  and no release was asked for"

RACE_TAG="$TAG" BUILD_MODE=appears run "$ON_ALPHA"
refused "the release appeared while the build ran" "already exists" yes
no_release "  and no second one was asked for"
printf 'v1.4.1\tfalse\n' > "$STUB/releases"

GH_MODE=create-fails run "$ON_ALPHA"
refused "GitHub refuses the draft" "did not make the draft" yes

# ---- And the run that works ------------------------------------------------
printf 'v1.4.1\tfalse\npilot-live-00000001\ttrue\npilot-alpha-a0ab6b67\ttrue\npilot-published-once\tfalse\n' > "$STUB/releases"
run "${ON_ALPHA:0:10}"
if [[ "$CODE" -eq 0 ]]; then ok "a commit on alpha, named by its short form, makes a draft"; else not_ok "a commit on alpha makes a draft" "exit $CODE: $OUTPUT"; fi
CALL="$(grep '^release|create|' "$STUB/gh.calls" || true)"
has() { if [[ "$CALL" == *"$2"* ]]; then ok "$1"; else not_ok "$1" "asked: $CALL"; fi; }
has "  tagged pilot-live-<8 characters of the commit>" "release|create|$TAG|"
has "  as a draft" "|--draft|"
has "  aimed at the full commit" "|--target|$ON_ALPHA|"
has "  named the same as its tag" "|--title|$TAG|"
has "  with the zip" "/webms-intra-1.0.0.zip|"
has "  and its checksum" "/webms-intra-1.0.0.zip.sha256|"
if [[ "$(created)" == 1 ]]; then ok "  exactly once"; else not_ok "  exactly once" "$(cat "$STUB/gh.calls")"; fi
BUILD_CALL="$(cat "$STUB/build.calls")"
if [[ "$BUILD_CALL" == "$ON_ALPHA live "* && "$BUILD_CALL" != *--tag* && "$BUILD_CALL" != *--allow* ]]; then
    ok "  built from the full commit, as live, with no --tag and no allow switch"
else
    not_ok "  built from the full commit, as live, with no --tag and no allow switch" "$BUILD_CALL"
fi
if [[ "$OUTPUT" == *"pilot-live-00000001"* && "$OUTPUT" == *"pilot-alpha-a0ab6b67"* ]]; then ok "  the older pilot drafts are printed"; else not_ok "  the older pilot drafts are printed" "$OUTPUT"; fi
if [[ "$OUTPUT" != *"pilot-published-once"* && "$OUTPUT" != *"v1.4.1"* ]]; then ok "  and nothing that is not a pilot draft"; else not_ok "  and nothing that is not a pilot draft" "$OUTPUT"; fi

# ---- Over every run above, the ones that failed included ---------------------
if [[ -z "$(grep '^release|create|' "$STUB/every.gh.calls" | grep -v '|--draft|' || true)" ]] \
    && grep -q '^release|create|' "$STUB/every.gh.calls"; then
    ok "every release asked for, in every run, was asked for with --draft"
else
    not_ok "every release asked for, in every run, was asked for with --draft" "$(cat "$STUB/every.gh.calls")"
fi
if [[ -z "$(grep -v -e '^release|create|' -e '^release|list|' "$STUB/every.gh.calls" || true)" ]] \
    && ! grep -q -e '--draft=false' "$STUB/every.gh.calls"; then
    ok "nothing else was ever asked of GitHub: no publishing, editing or deleting"
else
    not_ok "nothing else was ever asked of GitHub: no publishing, editing or deleting" "$(cat "$STUB/every.gh.calls")"
fi

echo
if [[ "$BAD" -eq 0 ]]; then
    echo "PASS — all $TOTAL checks passed. The run reached its end."
else
    echo "FAIL — $BAD of $TOTAL checks failed."
    exit 1
fi
