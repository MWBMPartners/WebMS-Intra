#!/usr/bin/env python3
"""
The plain-English release notes are well formed, and a change under web/ adds
to them.

Path: tools/audit-checks/check_release_notes.py

WHY THIS EXISTS (#1166, D-225)
------------------------------
Every GitHub release carries user-friendly notes of what changed, written from
RELEASE-NOTES.md. Nothing generates that text, so without a check the file
would be forgotten and releases would say nothing, or describe an old build.

WHAT IT CHECKS
--------------
  Shape (always):
    - RELEASE-NOTES.md exists; its first "## " section is "## Unreleased", and
      there is only one of those;
    - every other section is "## <number> — <date>", each number once;
    - a section holds only lines starting "- ", their indented continuation
      lines, blank lines and HTML comments;
    - no line in a section holds developer words: ".php", a table name
      (tbl...), "::" or a backtick.
  A change under web/ (when a range of commits is known):
    - what changed is judged from where the head left the base (base...head);
    - at least one line in the file is new compared with that point, unless
      EVERY commit that changes web/ and is not already on the base carries
      the line "Release-note: none" in its message. A merge counts as such a
      commit when somebody changed web/ by hand while making it (a conflict
      settled, or an edit slipped in). If web/ changed and no such commit can
      be found, every merge in the range must carry the line.
    - web/_core/version.php alone does not count: raising the number is not a
      change anybody reads about.

WHICH RANGE
-----------
  --base <commit> [--head <commit>]   used by the pull-request check
  no arguments                        what is committed but not yet pushed
                                      (@{upstream}..HEAD), as the pre-push
                                      hook runs it; with no upstream, only the
                                      shape is checked, and it says so.

WHAT IT CANNOT DO
-----------------
It cannot tell whether a line is TRUE, whether it describes THIS change, or
whether a reader would understand it. One new line satisfies a range of many
changes. A merge of more than two branches at once is not examined for hand
edits. A push straight to a branch with no pull request is only checked on
the machine that pushes, and only if the hook is installed.

Run:  python3 tools/audit-checks/check_release_notes.py [--self-test]
"""

import os
import re
import subprocess
import sys
import tempfile

NOTES = "RELEASE-NOTES.md"
NOT_A_CHANGE = {"web/_core/version.php"}
TRAILER = re.compile(r"^Release-note:[ \t]*none[ \t]*$", re.M | re.I)
RELEASED = re.compile(r"^(\d+\.\d+\.\d+) — \S.*$")
DEVELOPER_WORDS = (
    (re.compile(r"\.php\b", re.I), '".php"'),
    (re.compile(r"\btbl[A-Z]\w*"), "a table name"),
    (re.compile(r"::"), '"::"'),
    (re.compile(r"`"), "a backtick"),
)


def parse(text):
    """Returns ({heading: [bullet, ...]}, [headings in order], [problems])."""
    # Comments are blanked line for line, so that line numbers stay right.
    text = re.sub(r"<!--.*?-->", lambda found: "\n" * found[0].count("\n"), text, flags=re.S)
    sections, order, problems = {}, [], []
    heading, inside = None, False
    for number, line in enumerate(text.split("\n"), 1):
        if line.startswith("## "):
            heading, inside = line[3:].strip(), False
            order.append(heading)
            sections.setdefault(heading, [])
        elif heading is None:
            continue
        elif line.strip() == "":
            inside = False
        elif line.startswith("- ") and line[2:].strip() != "":
            sections[heading].append(line.rstrip())
            inside = True
        elif inside and line.startswith(" "):
            sections[heading][-1] += "\n" + line.rstrip()
        else:
            problems.append(f'line {number}: a section holds only lines starting "- " and their indented continuations')
            continue
        if not line.startswith("## ") and line.strip() != "":
            for pattern, words in DEVELOPER_WORDS:
                if pattern.search(line):
                    problems.append(f"line {number}: holds {words}; write what a person using the portal will notice")
    return sections, order, problems


def shape(text):
    _sections, order, problems = parse(text)
    if not order or order[0] != "Unreleased":
        problems.append('the first section must be "## Unreleased"')
    if order.count("Unreleased") > 1:
        problems.append('there is more than one "## Unreleased"')
    seen = set()
    for heading in order:
        if heading == "Unreleased":
            continue
        found = RELEASED.match(heading)
        if found is None:
            problems.append(f'"## {heading}": a section is "## Unreleased" or "## <number> — <date>"')
        elif found[1] in seen:
            problems.append(f"{found[1]} has two sections")
        else:
            seen.add(found[1])
    return problems


def git(root, *args, check=True):
    done = subprocess.run(["git", "-C", root, *args], capture_output=True, text=True)
    if check and done.returncode != 0:
        raise RuntimeError(f"git {' '.join(args)}: {done.stderr.strip()}")
    return done.stdout if done.returncode == 0 else None


def changes_web(names):
    return [name for name in names if name.startswith("web/") and name not in NOT_A_CHANGE]


def bullets(text):
    return {bullet for lines in parse(text or "")[0].values() for bullet in lines}


def range_problems(root, base, head):
    start = git(root, "merge-base", base, head).strip()
    touched = changes_web(git(root, "diff", "--no-renames", "--name-only", start, head).splitlines())
    if not touched:
        return [], "nothing under web/ changed in the range"
    before = git(root, "show", f"{start}:{NOTES}", check=False)
    after = git(root, "show", f"{head}:{NOTES}", check=False)
    if bullets(after) - bullets(before):
        return [], f"{len(touched)} file(s) under web/ changed, and the notes gained a line"
    # "base..head", not "start..head": what is already on the base is somebody
    # else's, whichever way it reached the head.
    own = []
    for commit in git(root, "rev-list", "--no-merges", f"{base}..{head}").split():
        names = git(root, "diff-tree", "--root", "--no-commit-id", "--name-only", "--no-renames", "-r", commit).splitlines()
        if changes_web(names):
            own.append(commit)
    merges = git(root, "rev-list", "--merges", f"{base}..{head}").split()
    for commit in merges:
        # --remerge-diff shows only where the merge differs from what git would
        # have made by itself: a conflict settled, or an edit slipped in.
        names = git(root, "log", "-1", "--remerge-diff", "--name-only", "--no-renames", "--format=", commit).splitlines()
        if changes_web(names):
            own.append(commit)
    if not own:
        own = merges
    silent = [git(root, "log", "-1", "--format=%h %s", commit).strip() for commit in own
              if not TRAILER.search(git(root, "log", "-1", "--format=%B", commit))]
    if own and not silent:
        return [], 'every commit that changes web/ says "Release-note: none"'
    if not own:
        silent = ["(no commit of the range accounts for the change)"]
    return [
        f'{len(touched)} file(s) under web/ changed but {NOTES} gained no line. Add one under "## Unreleased", or put '
        '"Release-note: none" in the message of every commit nobody could notice. Commits without it: ' + "; ".join(silent[:10])
    ], ""


def run(root, base, head):
    path = os.path.join(root, NOTES)
    if not os.path.isfile(path):
        print(f"FAIL: {NOTES} is missing (D-225)")
        return 1
    with open(path, encoding="utf-8") as handle:
        problems = shape(handle.read())
    said = "no range of commits to compare (no upstream branch), so only the shape was checked"
    if base is None and git(root, "rev-parse", "--verify", "--quiet", "@{upstream}", check=False):
        base = "@{upstream}"
    if base is not None:
        found, said = range_problems(root, base, head)
        problems += found
    if problems:
        print(f"FAIL: the release notes ({len(problems)} problem(s)):")
        for problem in problems:
            print(f"  - {problem}")
        return 1
    print(f"OK: {NOTES} is well formed; {said}.")
    return 0


def self_test():
    good = "# Release notes\n\n## Unreleased\n\n- A thing,\n  carried on.\n\n## 1.4.1 — 2026-12-04\n\n- Old.\n"
    failures, total = [], 0

    def expect(label, condition):
        nonlocal total
        total += 1
        if not condition:
            failures.append(label)

    expect("good file passes", shape(good) == [])
    expect("an empty Unreleased passes", shape("## Unreleased\n") == [])
    expect("a comment is ignored", shape("## Unreleased\n<!--\nsee a.php\n-->\n- Fine.\n") == [])
    for label, text in (
        ("no Unreleased", "## 1.4.1 — x\n- a\n"),
        ("Unreleased not first", "## 1.4.1 — x\n- a\n## Unreleased\n"),
        ("two Unreleased", "## Unreleased\n## Unreleased\n"),
        ("odd heading", "## Unreleased\n## Soon\n"),
        ("number twice", "## Unreleased\n## 1.4.1 — a\n## 1.4.1 — b\n"),
        ("prose in a section", "## Unreleased\nSome prose.\n"),
        ("subheading", "## Unreleased\n### Fixed\n"),
        (".php", "## Unreleased\n- Fixed save.php now.\n"),
        ("table name", "## Unreleased\n- Fixed tblUsers.\n"),
        ("double colon", "## Unreleased\n- Fixed App::can.\n"),
        ("backtick on a continuation", "## Unreleased\n- Fixed\n  the `thing`.\n"),
    ):
        expect(label + " fails", shape(text) != [])

    with tempfile.TemporaryDirectory() as root:
        def do(*args):
            subprocess.run(["git", "-C", root, "-c", "user.name=t", "-c", "user.email=t@invalid", "-c", "commit.gpgsign=false", *args],
                           check=True, capture_output=True)

        def commit(message, **files):
            for name, text in files.items():
                path = os.path.join(root, name.replace("__", "/"))
                os.makedirs(os.path.dirname(path), exist_ok=True)
                with open(path, "w", encoding="utf-8") as handle:
                    handle.write(text)
            do("add", "-A")
            do("commit", "-q", "--allow-empty", "-m", message)
            return git(root, "rev-parse", "HEAD").strip()

        do("init", "-q")
        with open(os.path.join(root, NOTES), "w", encoding="utf-8") as handle:
            handle.write("## Unreleased\n- One.\n")
        start = commit("start", web__a="1", web___core__version="1")
        silent = commit("change", web__a="2")
        expect("a web change with no note fails", range_problems(root, start, silent)[0] != [])
        noted = commit("note", **{NOTES: "## Unreleased\n- One.\n- Two.\n"})
        expect("a new line in the range passes", range_problems(root, start, noted)[0] == [])
        marked = commit("tidy\n\nRelease-note: none", web__a="3")
        expect("a marked commit alone passes", range_problems(root, noted, marked)[0] == [])
        mixed = commit("another", web__a="4")
        expect("one unmarked commit among marked ones fails", range_problems(root, noted, mixed)[0] != [])
        removed = commit("drop", web__a="5", **{NOTES: "## Unreleased\n- One.\n"})
        expect("removing a line is not adding one", range_problems(root, mixed, removed)[0] != [])
        number = commit("number", **{"web___core__version": "2"})
        os.makedirs(os.path.join(root, "web", "_core"), exist_ok=True)
        with open(os.path.join(root, "web", "_core", "version.php"), "w", encoding="utf-8") as handle:
            handle.write("x")
        raised = commit("raise")
        expect("raising the version alone needs no note", range_problems(root, number, raised)[0] == [])
        docs = commit("docs", docs__x="1")
        expect("a change outside web/ needs no note", range_problems(root, raised, docs)[0] == [])

        # A web change that exists only in a merge commit.
        do("checkout", "-q", "-b", "side", docs)
        commit("side", docs__y="1")
        do("checkout", "-q", "-b", "trunk", docs)
        commit("trunk", docs__z="1")
        do("merge", "-q", "--no-ff", "--no-commit", "side")
        slipped = commit("merge side", web__a="slipped in")
        expect("a web change made inside a merge needs a note", range_problems(root, docs, slipped)[0] != [])
        do("commit", "-q", "--amend", "-m", "merge side\n\nRelease-note: none")
        amended = git(root, "rev-parse", "HEAD").strip()
        expect("... and that merge may carry the line", range_problems(root, docs, amended)[0] == [])

        # The base moves on with somebody else's unnoted web change.
        do("checkout", "-q", "-b", "mine", docs)
        mine = commit("mine\n\nRelease-note: none", web__mine="1")
        do("checkout", "-q", "-b", "theirs", docs)
        theirs = commit("theirs, no note", web__theirs="1")
        expect("somebody else's change on a base that moved asks nothing of me", range_problems(root, theirs, mine)[0] == [])
        do("checkout", "-q", "mine")
        do("merge", "-q", "--no-ff", "-m", "bring the base in", "theirs")
        merged = git(root, "rev-parse", "HEAD").strip()
        expect("nor when I have merged the base in", range_problems(root, theirs, merged)[0] == [])
        quiet = commit("mine again, no note", web__mine="2")
        expect("my own unnoted change still asks", range_problems(root, theirs, quiet)[0] != [])

    if failures:
        print(f"SELF-TEST FAILED: {len(failures)} of {total}: " + "; ".join(failures))
        return 1
    print(f"SELF-TEST PASSED: {total} of {total}.")
    return 0


def main(argv):
    if "--self-test" in argv:
        return self_test()
    base, head = None, "HEAD"
    rest = list(argv)
    while rest:
        name = rest.pop(0)
        if name == "--base" and rest:
            base = rest.pop(0)
        elif name == "--head" and rest:
            head = rest.pop(0)
        else:
            print(f"FAIL: unknown argument {name}")
            return 1
    root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
    try:
        return run(root, base, head)
    except RuntimeError as fault:
        print(f"FAIL: the range could not be read, so nothing is claimed: {fault}")
        return 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
