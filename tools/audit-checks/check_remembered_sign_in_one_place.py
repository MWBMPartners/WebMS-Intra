#!/usr/bin/env python3
"""
"Stay signed in" has ONE place (D-286, D-289) — hard gate.

Path: tools/audit-checks/check_remembered_sign_in_one_place.py

    python3 -I tools/audit-checks/check_remembered_sign_in_one_place.py              run the check
    python3 -I tools/audit-checks/check_remembered_sign_in_one_place.py --self-test  run its planted faults

WHAT IT GUARDS
--------------
A remembered browser is a second way into an account that asks for no password,
so everything about it lives in `Portal\\Core\\RememberedSignIn`: the cookie, the
table, the secret, the restore and the alarm. This check stops a second place
growing, which is how a rule (the sign-in number, the replay alarm, the secret
being stored only as a hash) quietly stops applying somewhere.

THE RULES (presence only, D-065: it reads code, it cannot run it. The BEHAVIOUR is
driven by tools/stay-signed-in-selftest.php over real HTTP and by
tools/remembered-sign-in-selftest.php)
------------------------------------------------------------------------------
  R1  A statement that WRITES `tblRememberedSignIn` (INSERT, UPDATE, DELETE,
      REPLACE, TRUNCATE) fails anywhere but web/_core/RememberedSignIn.php.
  R2  A statement that READS it fails anywhere but the files in READS_ON_PURPOSE
      (the member's own data copy). The list fails BOTH ways.
  R3  The cookie names `portal_ss` and `portal_sr` fail as code string pieces
      anywhere but the class, except the files in COOKIE_NAMED_ON_PURPOSE (empty:
      the privacy page names the cookies in HTML, not code). Both ways.
  R4  `RememberedSignIn::atStartOfRequest(` is called exactly once under web/,
      in web/public_html/index.php, and AFTER `Auth::ensureSession()` there.
  R5  `RememberedSignIn::issue(` is called only in web/_core/Auth.php, once
      (`Auth::staySignedInIfAsked()`, which every sign-in path and the code step
      go through), and never from a page.
  R6  The class itself never records a sign-in proof (`recordProof(` in its
      code): a restored session is NOT a sign-in (D-289).

It asks PHP's own tokeniser for each file with comments removed, because every
one of these files quotes the rules in comments and a text search would find the
comment. Without `php` it REFUSES loudly and never passes.

WHAT IT CANNOT SEE, said plainly
--------------------------------
  - a table or cookie name built by concatenation, or passed in a variable;
  - the erasure, merge and backup code, which name the table in LISTS and never
    write it with SQL of their own (read, not checked: they are not statements
    and R1 does not match them);
  - whether the class's own SQL is correct, which the tests above drive;
  - a write from outside web/.
"""

from __future__ import annotations

import json
import os
import re
import shutil
import subprocess
import sys
import tempfile

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
CLASS = 'web/_core/RememberedSignIn.php'
INDEX = 'web/public_html/index.php'
AUTH = 'web/_core/Auth.php'

# file -> why it may read the table. Fails both ways.
READS_ON_PURPOSE = {
    'web/_apps/auth/account/data-export.php': 'the member\'s own data copy lists their browsers (label and dates only, never a selector or hash)',
}
# file -> why it may name a cookie. Fails both ways.
# (Empty on purpose: the privacy page names the cookies in its HTML, which this reader leaves out, not in code.)
COOKIE_NAMED_ON_PURPOSE: dict[str, str] = {}

STRIP = r"""<?php
$out = [];
foreach (array_slice($argv, 1) as $file) {
    $src = (string) file_get_contents($file);
    if (@token_get_all($src) === []) { continue; }
    $code = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) {
            if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT || $t[0] === T_INLINE_HTML) { $code .= str_repeat("\n", substr_count($t[1], "\n")); continue; }
            $code .= $t[1];
        } else { $code .= $t; }
    }
    $out[$file] = $code;
}
echo json_encode($out);
"""

WRITE = re.compile(r'\b(INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|DELETE\s+FROM|UPDATE(?:\s+IGNORE)?|TRUNCATE(?:\s+TABLE)?)\s+`?tblRememberedSignIn`?(?![A-Za-z0-9_])', re.I)
READ = re.compile(r'\bFROM\s+`?tblRememberedSignIn`?(?![A-Za-z0-9_])|\bJOIN\s+`?tblRememberedSignIn`?(?![A-Za-z0-9_])', re.I)
COOKIE = re.compile(r'[\'"]portal_s[sr][\'"]')


def code_of(root: str) -> dict[str, str]:
    php = shutil.which('php')
    if php is None:
        raise SystemExit('check_remembered_sign_in_one_place: `php` is not on the PATH, so code cannot be read without its comments. REFUSING rather than passing')
    files: list[str] = []
    for base, _dirs, names in os.walk(os.path.join(root, 'web')):
        for n in names:
            if n.endswith('.php'):
                files.append(os.path.join(base, n))
    result: dict[str, str] = {}
    for i in range(0, len(files), 200):
        out = subprocess.run([php, '-r', STRIP.replace('<?php', '', 1), '--', *files[i:i + 200]], capture_output=True, text=True)
        if out.returncode != 0:
            raise SystemExit(f'check_remembered_sign_in_one_place: the reader failed: {out.stderr.strip()[:300]}. Refusing to pass')
        for p, v in json.loads(out.stdout).items():
            result[os.path.relpath(p, root).replace(os.sep, '/')] = v
    return result


def check(root: str) -> list[str]:
    code = code_of(root)
    found: list[str] = []
    if CLASS not in code:
        return [f'[R0] {CLASS} is missing']
    reads_seen: set[str] = set()
    cookie_seen: set[str] = set()
    starts: list[str] = []
    issues: list[str] = []
    for rel, text in sorted(code.items()):
        if rel != CLASS:
            if WRITE.search(text):
                found.append(f'[R1] {rel}: writes tblRememberedSignIn — only {CLASS} may')
            if READ.search(WRITE.sub('', text)):
                reads_seen.add(rel)
                if rel not in READS_ON_PURPOSE:
                    found.append(f'[R2] {rel}: reads tblRememberedSignIn — only {CLASS} may (or add it to READS_ON_PURPOSE with a reason)')
            if COOKIE.search(text):
                cookie_seen.add(rel)
                if rel not in COOKIE_NAMED_ON_PURPOSE:
                    found.append(f'[R3] {rel}: names the remembered-browser cookie — only {CLASS} may')
        n = len(re.findall(r'RememberedSignIn::atStartOfRequest\s*\(', text))
        if n:
            starts += [rel] * n
        m = len(re.findall(r'RememberedSignIn::issue\s*\(', text))
        if m:
            issues += [rel] * m
    for rel in READS_ON_PURPOSE:
        if rel not in reads_seen:
            found.append(f'[R2] {rel} is listed in READS_ON_PURPOSE but no longer reads the table — remove it')
    for rel in COOKIE_NAMED_ON_PURPOSE:
        if rel not in cookie_seen:
            found.append(f'[R3] {rel} is listed in COOKIE_NAMED_ON_PURPOSE but no longer names the cookie — remove it')
    if starts != [INDEX]:
        found.append(f'[R4] atStartOfRequest( must be called exactly once, in {INDEX}; found {starts or "none"}')
    else:
        idx = code[INDEX]
        a = idx.find('Auth::ensureSession(')
        b = idx.find('RememberedSignIn::atStartOfRequest(')
        if a < 0 or b < a:
            found.append(f'[R4] in {INDEX}, atStartOfRequest( must come AFTER Auth::ensureSession(')
    if issues != [AUTH]:
        found.append(f'[R5] RememberedSignIn::issue( must be called exactly once, in {AUTH}; found {issues or "none"}')
    if re.search(r'\brecordProof\s*\(', code[CLASS]):
        found.append(f'[R6] {CLASS} records a sign-in proof — a restored session is not a sign-in (D-289)')
    return found


GOOD = {
    CLASS: "<?php\n// recordProof( is only mentioned here\n$q = 'INSERT INTO tblRememberedSignIn (a) VALUES (1)'; setcookie('portal_ss', 'x');\n",
    INDEX: "<?php\nAuth::ensureSession();\n\\Portal\\Core\\RememberedSignIn::atStartOfRequest($mysqli);\n",
    AUTH: "<?php\n$s = RememberedSignIn::issue($db, 1, 'password', true);\n",
    'web/_apps/auth/account/data-export.php': "<?php\n$q = 'SELECT a FROM `tblRememberedSignIn` WHERE userID = ?';\n",
    'web/_apps/other/page.php': "<?php\n// RememberedSignIn::issue( and DELETE FROM tblRememberedSignIn and 'portal_ss' in a comment only\n",
}

PLANTS = [
    ('a page deletes rows itself', 'web/_apps/other/page.php', "<?php\n$q = \"DELETE FROM tblRememberedSignIn WHERE userID = 1\";\n", 'R1'),
    ('a page updates rows in lower case', 'web/_apps/other/page.php', "<?php\n$q = 'update `tblRememberedSignIn` set a = 1';\n", 'R1'),
    ('a page reads the table', 'web/_apps/other/page.php', "<?php\n$q = 'SELECT * FROM tblRememberedSignIn';\n", 'R2'),
    ('the data copy stops reading it (listed but unused)', 'web/_apps/auth/account/data-export.php', "<?php\n", 'R2'),
    ('a page names the cookie', 'web/_apps/other/page.php', "<?php\nsetcookie('portal_ss', '', 1);\n", 'R3'),
    ('the start of request is called twice', 'web/_apps/other/page.php', "<?php\nRememberedSignIn::atStartOfRequest($mysqli);\n", 'R4'),
    ('the start of request comes before the session', INDEX, "<?php\n\\Portal\\Core\\RememberedSignIn::atStartOfRequest($mysqli);\nAuth::ensureSession();\n", 'R4'),
    ('the start of request is never called', INDEX, "<?php\nAuth::ensureSession();\n", 'R4'),
    ('a page issues a cookie itself', 'web/_apps/other/page.php', "<?php\nRememberedSignIn::issue($db, 1, 'password', true);\n", 'R5'),
    ('the one issue call is gone', AUTH, "<?php\n", 'R5'),
    ('the class records a sign-in proof', CLASS, "<?php\nSelfServicePassword::recordProof($u, 'password');\n$q = 'INSERT INTO tblRememberedSignIn (a) VALUES (1)'; setcookie('portal_ss', 'x');\n", 'R6'),
]


def build(root: str, changes: dict[str, str]) -> None:
    files = dict(GOOD)
    files.update(changes)
    for rel, text in files.items():
        path = os.path.join(root, rel)
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, 'w') as fh:
            fh.write(text)


def self_test() -> int:
    bad = 0
    with tempfile.TemporaryDirectory() as tmp:
        build(tmp, {})
        clean = check(tmp)
        if clean:
            bad += 1
            print('SELF-TEST FAIL: correct code was reported:', *clean, sep='\n  ')
        for name, rel, text, rule in PLANTS:
            with tempfile.TemporaryDirectory() as t2:
                build(t2, {rel: text})
                got = check(t2)
            hit = any(f'[{rule}]' in g for g in got)
            others = [g for g in got if f'[{rule}]' not in g]
            if not hit or others:
                bad += 1
                print(f'SELF-TEST FAIL: plant "{name}" expected only {rule}; got {got or "nothing"}')
    print('self-test: ' + ('FAILED' if bad else f'ok ({len(PLANTS)} planted faults caught, correct code clean)'))
    return 1 if bad else 0


def main() -> int:
    if '--self-test' in sys.argv:
        return self_test()
    problems = check(ROOT)
    for p in problems:
        print(p)
    if problems:
        print(f'check_remembered_sign_in_one_place: {len(problems)} problem(s)')
        return 1
    print('check_remembered_sign_in_one_place: ok — one place for the remembered-browser table, cookie, start and issue')
    return 0


if __name__ == '__main__':
    sys.exit(main())
