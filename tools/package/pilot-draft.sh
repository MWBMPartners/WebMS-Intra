#!/usr/bin/env bash
# =============================================================================
# WebMS-Intra — Put a pilot package in a DRAFT GitHub release
#
# Path: tools/package/pilot-draft.sh
#
# Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
# Proprietary. Unauthorised copying, modification or distribution prohibited.
#
# PURPOSE
# -------
# For the owner's own pilot installs, run by hand on a Mac. It builds the
# installation zip from a commit that is already on `alpha`, as the LIVE
# channel, and attaches the zip and its checksum to a DRAFT release, which
# only people with write access to the repository can see or download.
#
# WHY IT EXISTS. When something is merged into `alpha`, GitHub builds the
# package as the alpha channel, and an alpha portal lets only staff in: no
# good for a pilot with real members. A pilot needs the live channel (D-222),
# and a live build of unreleased code must not be downloadable by the public
# (D-224). So it is built here and kept as a draft.
#
# Usage:   bash tools/package/pilot-draft.sh <commit>
# Needs:   git, gh (signed in, with write access), and what build.sh needs.
#
# WHAT IT NEVER DOES: publish a release, edit or delete one, create or push a
# git tag, or pass --tag to the build. Publishing a pilot draft, and deleting
# an old one, are for the owner to do by hand.
#
# Its test is pilot-draft-selftest.sh, beside it.
# =============================================================================
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"

stop() {
    echo "ERROR: $*" >&2
    echo "PILOT DRAFT NOT MADE." >&2
    exit 1
}

[[ $# -eq 1 && "$1" != -* ]] || stop "usage: pilot-draft.sh <commit>"
for PROGRAM in git gh shasum; do
    command -v "$PROGRAM" > /dev/null || stop "this needs '$PROGRAM', which is not installed"
done

# gh works out which repository it is talking to from the folder it is run in.
cd "$REPO_ROOT"

COMMIT="$(git rev-parse --verify --quiet "$1^{commit}")" || stop "'$1' is not a commit in this repository"

# Asked of GitHub now, not of what this clone last saw: a stale origin/alpha
# could still hold a commit that has since been taken off the branch.
git fetch --quiet origin '+refs/heads/alpha:refs/remotes/origin/alpha' || stop "could not fetch alpha from origin, so it cannot be told whether this commit is on it"
git merge-base --is-ancestor "$COMMIT" refs/remotes/origin/alpha || stop "commit $COMMIT is not on origin/alpha. A pilot is built only from what has been merged into alpha"

TAG="pilot-live-${COMMIT:0:8}"

# Every release the repository has, drafts included, as "tag<TAB>true|false"
# (the second word says whether it is a draft). A failure to ask is a refusal:
# "I could not look" must never be read as "there is none", because gh will
# happily make a second draft with the same name.
RELEASES=""
list_releases() {
    RELEASES="$(gh release list --limit 1000 --json tagName,isDraft --jq '.[] | [.tagName, (.isDraft | tostring)] | @tsv')" \
        || stop "could not list this repository's releases, so it cannot be told whether $TAG already exists"
}
refuse_if_there() {
    list_releases
    local name draft
    while IFS=$'\t' read -r name draft; do
        if [[ "$name" == "$TAG" ]]; then
            stop "a release called $TAG already exists (draft: $draft). This script never replaces or deletes one"
        fi
    done <<< "$RELEASES"
}

refuse_if_there
TAG_THERE="$(git ls-remote --tags origin "refs/tags/$TAG")" || stop "could not ask origin whether the tag $TAG exists"
[[ -z "$TAG_THERE" ]] || stop "the tag $TAG already exists on origin"

# A new folder of our own. build.sh wants an output folder that does not exist
# yet, so it is given one inside it.
WORK="$(mktemp -d -t pilot-draft.XXXXXX)"
OUT="$WORK/out"
echo "Building $COMMIT as the live channel, into $OUT"
bash "$SCRIPT_DIR/build.sh" "$COMMIT" live "$OUT" || stop "the build failed; no release was made. What it left is in $OUT"

ZIPS=()
for FILE in "$OUT"/*.zip; do
    [[ -f "$FILE" ]] && ZIPS+=("$FILE")
done
[[ "${#ZIPS[@]}" -eq 1 ]] || stop "the build should have left exactly one zip in $OUT, and left ${#ZIPS[@]}"
ZIP="${ZIPS[0]}"
[[ -f "$ZIP.sha256" ]] || stop "the build left no checksum file beside $ZIP"
(cd "$OUT" && shasum -a 256 -c "$(basename "$ZIP").sha256" > /dev/null) || stop "$ZIP does not match its checksum file"
case "$(basename "$ZIP")" in
    *NOT-FOR-RELEASE*) stop "the zip is marked NOT-FOR-RELEASE, so it is not uploaded" ;;
esac

# Asked again: the build takes minutes, and somebody may have made it since.
refuse_if_there

NOTES="A pilot installation package, built as the live channel from commit $COMMIT on alpha.

For the owner's own pilot installs. It is a DRAFT on purpose: do not publish it (decisions D-222 and D-224)."

# --draft is what keeps this private. It is never left out and never made optional.
URL="$(gh release create "$TAG" --draft --latest=false --target "$COMMIT" --title "$TAG" --notes "$NOTES" "$ZIP" "$ZIP.sha256")" \
    || stop "GitHub did not make the draft release, or did not take both files. Look under Releases for a part-made draft called $TAG. The build is kept in $OUT"

echo
echo "Draft release made (not published): $TAG"
echo "  $URL"
echo "  zip:      $(basename "$ZIP")"
echo "  checksum: $(cut -d' ' -f1 "$ZIP.sha256")"

OLDER=""
while IFS=$'\t' read -r NAME DRAFT; do
    if [[ "$NAME" == pilot-* && "$NAME" != "$TAG" && "$DRAFT" == "true" ]]; then
        OLDER+="  $NAME"$'\n'
    fi
done <<< "$RELEASES"
if [[ -n "$OLDER" ]]; then
    echo
    echo "Older pilot drafts that are still there (this script deletes nothing):"
    printf '%s' "$OLDER"
fi

# Only the folder mktemp made above, and only after everything worked.
rm -rf "${WORK:?}"
